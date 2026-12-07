<?php

namespace Tests\Feature;

use App\Filament\Pages\Settings;
use App\Models\Client;
use App\Models\Invoice;
use App\Models\ReminderLog;
use App\Models\Setting;
use App\Models\User;
use App\Notifications\ExpiryReminderNotification;
use App\Notifications\InvoiceIssuedNotification;
use App\Services\BillingRunner;
use App\Support\BillingSettings;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Recordatorios: cuándo salen lo decide Configuración, cada uno sale una
 * sola vez y llegan también a quien no tiene acceso al portal.
 */
class RemindersTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected Client $client;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-07 08:00:00');
        $this->seed(RolePermissionSeeder::class);

        $this->user = User::factory()->create(['email' => 'rosa@ejemplo.com']);
        $this->user->assignRole('Cliente');

        $this->client = Client::create([
            'user_id' => $this->user->id, 'type' => 'natural', 'name' => 'Rosa Quispe',
            'document_type' => 'dni', 'document_number' => '45678912',
            'email' => 'rosa@ejemplo.com', 'country' => 'Perú', 'status' => 'activo',
        ]);
    }

    protected function service(string $endsAt, array $attributes = [])
    {
        return $this->client->services()->create(array_merge([
            'name' => 'Hosting Emprende', 'price' => 180, 'billing_cycle' => 'anual',
            'status' => 'activo', 'ends_at' => $endsAt,
        ], $attributes));
    }

    public function test_reminders_go_out_on_the_default_days(): void
    {
        Notification::fake();

        $this->service('2026-12-17', ['name' => 'En diez días']);
        $this->service('2026-12-10', ['name' => 'En tres días']);
        $this->service('2026-12-07', ['name' => 'Hoy']);
        $this->service('2026-12-12', ['name' => 'En cinco días']); // no toca

        $this->artisan('app:process-billing-reminders')->assertSuccessful();

        Notification::assertSentToTimes($this->user, ExpiryReminderNotification::class, 3);
        $this->assertSame(3, ReminderLog::count());
        $this->assertEqualsCanonicalizing([10, 3, 0], ReminderLog::pluck('offset_days')->all());
    }

    public function test_the_days_are_configurable(): void
    {
        Notification::fake();
        Setting::set('reminders_days_before', '30, 5', 'avisos');
        Setting::set('reminders_days_after', '', 'avisos');

        $this->service('2027-01-06', ['name' => 'En treinta días']);
        $this->service('2026-12-12', ['name' => 'En cinco días']);
        $this->service('2026-12-17', ['name' => 'En diez días']); // ya no es un día de aviso

        $this->artisan('app:process-billing-reminders');

        $this->assertSame([30, 5], BillingSettings::daysBefore());
        $this->assertSame([], BillingSettings::daysAfter());
        Notification::assertSentToTimes($this->user, ExpiryReminderNotification::class, 2);
    }

    public function test_running_twice_the_same_day_does_not_repeat_a_reminder(): void
    {
        Notification::fake();
        $this->service('2026-12-10');

        $this->artisan('app:process-billing-reminders');
        $this->artisan('app:process-billing-reminders');

        Notification::assertSentToTimes($this->user, ExpiryReminderNotification::class, 1);
        $this->assertSame(1, ReminderLog::count());
    }

    public function test_cancelled_and_pending_services_are_not_reminded(): void
    {
        Notification::fake();
        $this->service('2026-12-10', ['status' => 'cancelado']);
        $this->service('2026-12-10', ['status' => 'pendiente']);

        $this->artisan('app:process-billing-reminders');

        Notification::assertNothingSent();
    }

    public function test_an_unpaid_invoice_is_chased_after_it_falls_due_but_a_paid_one_is_not(): void
    {
        Notification::fake();

        $unpaid = Invoice::create([
            'client_id' => $this->client->id, 'code' => 'INV-2026-00001',
            'due_at' => '2026-12-04', 'total' => 100, 'status' => 'pendiente',
        ]);
        Invoice::create([
            'client_id' => $this->client->id, 'code' => 'INV-2026-00002',
            'due_at' => '2026-12-04', 'total' => 100, 'status' => 'pagado',
        ]);

        $this->artisan('app:process-billing-reminders');

        // Tres días después del vencimiento, solo por la que sigue debiendo.
        Notification::assertSentToTimes($this->user, ExpiryReminderNotification::class, 1);
        $this->assertSame(-3, ReminderLog::first()->offset_days);
        $this->assertSame('3 días después', ReminderLog::first()->momentLabel());
        $this->assertSame('vencido', $unpaid->fresh()->status);
    }

    public function test_a_client_without_portal_access_is_still_emailed(): void
    {
        Notification::fake();

        $offline = Client::create([
            'type' => 'natural', 'name' => 'Sin Portal', 'document_type' => 'dni',
            'document_number' => '11223344', 'email' => 'sinportal@ejemplo.com',
            'country' => 'Perú', 'status' => 'activo',
        ]);
        $offline->services()->create([
            'name' => 'Correo', 'price' => 120, 'billing_cycle' => 'anual',
            'status' => 'activo', 'ends_at' => '2026-12-10',
        ]);

        $this->artisan('app:process-billing-reminders');

        Notification::assertSentTo(
            new AnonymousNotifiable,
            ExpiryReminderNotification::class,
            fn ($notification, array $channels, AnonymousNotifiable $notifiable) => $notifiable->routes['mail'] === 'sinportal@ejemplo.com'
                // Sin cuenta no hay campana donde guardarlo.
                && ! in_array('database', $channels, true),
        );
        $this->assertSame('sinportal@ejemplo.com', ReminderLog::first()->recipient);
    }

    public function test_reminders_can_be_switched_off_while_statuses_keep_updating(): void
    {
        Notification::fake();
        Setting::set('reminders_enabled', '0', 'avisos');

        $expired = $this->service('2026-12-01');
        $this->service('2026-12-10');

        $this->artisan('app:process-billing-reminders');

        Notification::assertNothingSent();
        $this->assertSame('vencido', $expired->fresh()->status);
    }

    public function test_channels_follow_the_settings(): void
    {
        $notification = new ExpiryReminderNotification('servicio', 'Hosting', '10/12/2026', 3);

        $this->assertSame(['mail', 'database'], $notification->via($this->user));

        Setting::set('reminders_channel_mail', '0', 'avisos');

        $this->assertSame(['database'], $notification->via($this->user));
    }

    public function test_a_new_invoice_is_announced_to_the_client(): void
    {
        Notification::fake();
        $this->service('2026-12-15');

        app(BillingRunner::class)->run();

        Notification::assertSentTo($this->user, InvoiceIssuedNotification::class);
    }

    public function test_a_mail_failure_does_not_break_the_operation(): void
    {
        // Un servidor de correo caído no puede impedir emitir la factura.
        config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => '127.0.0.1', 'mail.mailers.smtp.port' => 1]);
        $this->service('2026-12-15');

        $invoices = app(BillingRunner::class)->run();

        $this->assertCount(1, $invoices);
    }

    public function test_a_renewed_domain_goes_back_to_active(): void
    {
        $domain = $this->client->domains()->create([
            'name' => 'rosa.pe', 'expires_at' => '2027-12-01', 'status' => 'por_vencer',
        ]);

        $this->artisan('app:process-billing-reminders');

        $this->assertSame('activo', $domain->fresh()->status);
    }

    public function test_admin_saves_billing_and_reminder_rules_from_settings(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole('Administrador');
        $this->actingAs($admin);

        Livewire::test(Settings::class)
            ->fillForm([
                'brand_name' => 'zupraHost',
                'billing_lead_days' => 20,
                'billing_due_days' => 5,
                'billing_time' => '06:15',
                'billing_tax_rate' => 18,
                'billing_prices_include_tax' => true,
                'reminders_days_before' => '3, 15,15, 0',
                'reminders_days_after' => '',
                'reminders_time' => '09:00',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame(20, BillingSettings::leadDays());
        $this->assertSame(5, BillingSettings::dueDays());
        $this->assertTrue(BillingSettings::pricesIncludeTax());
        $this->assertSame([15, 3, 0], BillingSettings::daysBefore());
        $this->assertSame([], BillingSettings::daysAfter());
        $this->assertSame('06:15', BillingSettings::billingTime());
        $this->assertSame('09:00', BillingSettings::remindersTime());

        // Una hora mal escrita no se guarda.
        Livewire::test(Settings::class)
            ->fillForm(['reminders_time' => '25:99'])
            ->call('save')
            ->assertHasFormErrors(['reminders_time']);
    }
}

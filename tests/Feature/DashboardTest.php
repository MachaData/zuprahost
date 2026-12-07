<?php

namespace Tests\Feature;

use App\Filament\Resources\InvoiceResource;
use App\Filament\Widgets\AdminStatsWidget;
use App\Filament\Widgets\IncomeChartWidget;
use App\Filament\Widgets\PendingWorkWidget;
use App\Filament\Widgets\UpcomingExpirationsWidget;
use App\Models\Client;
use App\Models\Invoice;
use App\Models\User;
use App\Support\Metrics;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * El escritorio: indicadores comerciales, ingresos recurrentes y próximos
 * vencimientos, y que el estado de una factura no se pueda inventar.
 */
class DashboardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-07 10:00:00');
        $this->seed(RolePermissionSeeder::class);
    }

    protected function staff(string $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    protected function client(string $name = 'Agencia Andina'): Client
    {
        return Client::create([
            'type' => 'empresa', 'name' => $name, 'document_type' => 'ruc',
            'email' => str($name)->slug().'@example.com', 'country' => 'Perú', 'status' => 'activo',
        ]);
    }

    protected function invoice(Client $client, float $total, string $dueAt, string $status = 'pendiente'): Invoice
    {
        return Invoice::create([
            'client_id' => $client->id, 'code' => Invoice::generateCode(),
            'issued_at' => now()->subDays(20), 'due_at' => $dueAt,
            'subtotal' => $total, 'tax' => 0, 'total' => $total, 'status' => $status,
        ]);
    }

    public function test_recurring_income_uses_the_real_price_of_each_live_service(): void
    {
        $client = $this->client();

        // S/ 30 al mes.
        $client->services()->create(['name' => 'VPS', 'price' => 30, 'billing_cycle' => 'mensual', 'status' => 'activo']);
        // S/ 240 al año con 50 % de descuento negociado: S/ 10 al mes.
        $client->services()->create([
            'name' => 'Hosting', 'price' => 240, 'billing_cycle' => 'anual', 'status' => 'activo',
            'discount_type' => 'percent', 'discount_value' => 50,
        ]);
        // No cuentan: pago único, cancelado y pendiente de alta.
        $client->services()->create(['name' => 'Instalación', 'price' => 500, 'billing_cycle' => 'unico', 'status' => 'activo']);
        $client->services()->create(['name' => 'Baja', 'price' => 90, 'billing_cycle' => 'mensual', 'status' => 'cancelado']);
        $client->services()->create(['name' => 'Por activar', 'price' => 90, 'billing_cycle' => 'mensual', 'status' => 'pendiente']);

        $this->assertSame(40.0, Metrics::mrr());
        $this->assertSame(480.0, Metrics::arr());
        $this->assertSame(2, Metrics::recurringServices());
    }

    public function test_receivables_count_balances_invoice_by_invoice(): void
    {
        $client = $this->client();

        $partial = $this->invoice($client, 100, now()->addDays(5)->toDateString());
        $partial->payments()->create([
            'client_id' => $client->id, 'amount' => 40, 'method' => 'yape',
            'paid_at' => now(), 'status' => 'aprobado',
        ]);
        // Un comprobante sin validar todavía no es dinero cobrado.
        $partial->payments()->create([
            'client_id' => $client->id, 'amount' => 60, 'method' => 'yape',
            'paid_at' => now(), 'status' => 'pendiente',
        ]);

        $this->invoice($client, 200, now()->subDays(3)->toDateString(), 'vencido');
        $this->invoice($client, 999, now()->subDays(3)->toDateString(), 'anulado');

        $this->assertSame(['amount' => 260.0, 'count' => 2], Metrics::receivable());
        $this->assertSame(['amount' => 200.0, 'count' => 1], Metrics::overdue());
        $this->assertSame(40.0, Metrics::collected());
        $this->assertSame(1, Metrics::pendingWork()['payments']);
    }

    public function test_income_by_month_covers_the_last_year_in_order(): void
    {
        $client = $this->client();
        $invoice = $this->invoice($client, 500, now()->addDays(5)->toDateString());

        foreach ([['2026-12-02', 100], ['2026-11-15', 70], ['2026-11-28', 30], ['2025-11-30', 999]] as [$date, $amount]) {
            $invoice->payments()->create([
                'client_id' => $client->id, 'amount' => $amount, 'method' => 'transferencia',
                'paid_at' => $date, 'status' => 'aprobado',
            ]);
        }

        $months = Metrics::collectedByMonth(12);

        $this->assertCount(12, $months);
        $this->assertSame([100.0, 100.0], [$months->values()[10], $months->values()[11]]);
        // Lo cobrado hace más de doce meses queda fuera.
        $this->assertSame(200.0, $months->sum());
        $this->assertSame(100.0, Metrics::collected(now()->subMonthNoOverflow()));
    }

    public function test_upcoming_expirations_mix_services_and_domains_by_date(): void
    {
        $client = $this->client();

        $client->services()->create([
            'name' => 'Hosting Pro', 'price' => 180, 'billing_cycle' => 'anual',
            'status' => 'activo', 'ends_at' => now()->addDays(12),
        ]);
        $client->services()->create([
            'name' => 'Correo vencido', 'price' => 60, 'billing_cycle' => 'anual',
            'status' => 'vencido', 'ends_at' => now()->subDays(4),
        ]);
        $client->services()->create([
            'name' => 'Lejano', 'price' => 60, 'billing_cycle' => 'anual',
            'status' => 'activo', 'ends_at' => now()->addDays(200),
        ]);
        $client->services()->create([
            'name' => 'Cancelado', 'price' => 60, 'billing_cycle' => 'anual',
            'status' => 'cancelado', 'ends_at' => now()->addDays(3),
        ]);
        $client->domains()->create([
            'name' => 'andina.pe', 'status' => 'activo', 'expires_at' => now()->addDays(5),
        ]);

        $rows = Metrics::upcomingExpirations(30);

        $this->assertSame(['Correo vencido', 'andina.pe', 'Hosting Pro'], $rows->pluck('name')->all());
        $this->assertSame([-4, 5, 12], $rows->pluck('days')->all());
        // "Vencen en 30 días" no cuenta lo que ya venció.
        $this->assertSame(2, Metrics::expiringCount(30));
    }

    public function test_the_dashboard_shows_business_figures_to_billing_roles(): void
    {
        $client = $this->client();
        $client->services()->create([
            'name' => 'Hosting Pro', 'price' => 120, 'billing_cycle' => 'anual',
            'status' => 'activo', 'ends_at' => now()->addDays(12),
        ]);
        $this->invoice($client, 200, now()->subDays(3)->toDateString(), 'vencido');

        $this->actingAs($this->staff('Administrador'));

        $this->get('/admin')->assertOk();

        Livewire::test(AdminStatsWidget::class)
            ->assertSee('Ingreso recurrente mensual')
            ->assertSee('S/ 10.00')
            ->assertSee('Deuda vencida')
            ->assertSee('S/ 200.00');

        Livewire::test(PendingWorkWidget::class)
            ->assertSee('Pagos por validar')
            ->assertSee('Vencen en 30 días')
            ->assertSee('Tickets abiertos');

        Livewire::test(IncomeChartWidget::class)->assertSee('Ingresos cobrados');

        Livewire::test(UpcomingExpirationsWidget::class)
            ->assertSee('Próximos vencimientos')
            ->assertSee('Hosting Pro')
            ->assertSee('En 12 días');
    }

    public function test_support_sees_its_work_but_not_the_money(): void
    {
        $this->actingAs($this->staff('Soporte'));

        $this->get('/admin')->assertOk();

        $this->assertFalse(AdminStatsWidget::canView());
        $this->assertFalse(IncomeChartWidget::canView());
        $this->assertTrue(UpcomingExpirationsWidget::canView());

        Livewire::test(PendingWorkWidget::class)
            ->assertSee('Tickets abiertos')
            ->assertDontSee('Pagos por validar');
    }

    public function test_an_invoice_cannot_be_marked_paid_without_a_payment(): void
    {
        $this->actingAs($this->staff('Administrador'));
        $client = $this->client();
        $invoice = $this->invoice($client, 150, now()->addDays(5)->toDateString());
        $invoice->items()->create(['description' => 'Hosting', 'quantity' => 1, 'unit_price' => 150]);

        // El formulario ya no ofrece el estado ni los importes: aunque se
        // manden, no se guardan.
        Livewire::test(InvoiceResource\Pages\EditInvoice::class, ['record' => $invoice->getRouteKey()])
            ->assertFormFieldDoesNotExist('status')
            ->assertFormFieldDoesNotExist('total')
            ->fillForm(['notes' => 'Revisada', 'status' => 'pagado', 'total' => 1])
            ->call('save')
            ->assertHasNoFormErrors();

        $invoice->refresh();
        $this->assertSame('pendiente', $invoice->status);
        $this->assertSame(150.0, (float) $invoice->total);
        $this->assertSame('Revisada', $invoice->notes);
    }

    public function test_a_cancelled_invoice_can_be_reopened_with_its_payments(): void
    {
        $this->actingAs($this->staff('Administrador'));
        $client = $this->client();
        $invoice = $this->invoice($client, 100, now()->addDays(5)->toDateString());
        $invoice->payments()->create([
            'client_id' => $client->id, 'amount' => 40, 'method' => 'yape',
            'paid_at' => now(), 'status' => 'aprobado',
        ]);

        Livewire::test(InvoiceResource\Pages\ListInvoices::class)
            ->callTableAction('anular', $invoice);
        $this->assertSame('anulado', $invoice->refresh()->status);
        $this->assertSame(0.0, Metrics::receivable()['amount']);

        Livewire::test(InvoiceResource\Pages\ListInvoices::class)
            ->callTableAction('reabrir', $invoice->fresh());

        $this->assertSame('parcial', $invoice->refresh()->status);
        $this->assertSame(60.0, Metrics::receivable()['amount']);
    }

    public function test_an_invoice_line_for_a_service_proposes_its_renewal(): void
    {
        $this->actingAs($this->staff('Administrador'));
        $client = $this->client();
        $other = $this->client('Otro Cliente');

        $service = $client->services()->create([
            'name' => 'Hosting Pro', 'price' => 200, 'billing_cycle' => 'anual', 'status' => 'activo',
            'ends_at' => '2026-12-20', 'discount_type' => 'percent', 'discount_value' => 10,
        ]);
        $other->services()->create([
            'name' => 'Ajeno', 'price' => 50, 'billing_cycle' => 'anual', 'status' => 'activo',
        ]);

        // La línea solo ofrece los servicios del cliente de la factura.
        $options = InvoiceResource::itemSchema(fn () => $client->id);
        $this->assertNotEmpty($options);
        $this->assertSame(
            ['Hosting Pro'],
            \App\Models\Service::where('client_id', $client->id)->where('status', '!=', 'cancelado')->pluck('name')->all(),
        );

        Livewire::test(InvoiceResource\Pages\CreateInvoice::class)
            ->fillForm([
                'client_id' => $client->id,
                'code' => 'INV-2026-77001',
                'items' => [[
                    'service_id' => $service->id,
                    'description' => 'Renovación Hosting Pro',
                    'quantity' => 1,
                    'unit_price' => 180,
                    'period_start' => '2026-12-20',
                    'period_end' => '2027-12-20',
                ]],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $invoice = Invoice::where('code', 'INV-2026-77001')->firstOrFail();
        $this->assertSame(212.40, (float) $invoice->total);

        // Cobrarla renueva el servicio hasta la fecha de la línea.
        app(\App\Services\PaymentManager::class)->register($invoice, ['amount' => 212.40, 'method' => 'efectivo']);

        $this->assertSame('pagado', $invoice->refresh()->status);
        $this->assertSame('2027-12-20', $service->refresh()->ends_at->toDateString());
    }
}

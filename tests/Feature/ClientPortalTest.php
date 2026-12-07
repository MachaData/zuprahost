<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Service;
use App\Models\Ticket;
use App\Models\User;
use App\Notifications\TicketRepliedNotification;
use App\Services\BillingRunner;
use App\Services\PaymentManager;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Lo que el cliente hace por su cuenta en el portal: pagar, renovar,
 * contratar, pedir soporte y mantener sus datos. Todo en /panel, con datos
 * que son solo suyos.
 */
class ClientPortalTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected Client $client;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-07 10:00:00');
        $this->seed(RolePermissionSeeder::class);
        Storage::fake('public');

        [$this->user, $this->client] = $this->makeClient('rosa@ejemplo.com', 'Rosa Quispe', '45678912');
        $this->actingAs($this->user);

        \App\Models\PaymentMethod::create(['code' => 'yape', 'name' => 'Yape', 'requires_receipt' => true]);
    }

    /**
     * @return array{0: User, 1: Client}
     */
    protected function makeClient(string $email, string $name, string $document): array
    {
        $user = User::factory()->create(['email' => $email, 'name' => $name, 'password' => Hash::make('Clave-Actual#2026')]);
        $user->assignRole('Cliente');

        $client = Client::create([
            'user_id' => $user->id, 'type' => 'natural', 'name' => $name,
            'document_type' => 'dni', 'document_number' => $document,
            'email' => $email, 'country' => 'Perú', 'status' => 'activo',
        ]);

        return [$user, $client];
    }

    protected function service(array $attributes = []): Service
    {
        return $this->client->services()->create(array_merge([
            'name' => 'Hosting Emprende', 'price' => 180, 'billing_cycle' => 'anual',
            'status' => 'activo', 'starts_at' => '2025-12-15', 'ends_at' => '2026-12-15',
        ], $attributes));
    }

    protected function invoice(float $total = 212.40): Invoice
    {
        return Invoice::create([
            'client_id' => $this->client->id, 'code' => Invoice::generateCode(),
            'issued_at' => today(), 'due_at' => today()->addDays(7),
            'subtotal' => $total, 'total' => $total, 'status' => 'pendiente',
        ]);
    }

    // ------------------------------------------------------------- Pagos

    public function test_the_client_reports_a_payment_from_the_invoice_page(): void
    {
        $invoice = $this->invoice();

        $this->get(route('panel.payment', $invoice))
            ->assertOk()
            ->assertSee('Ya pagué: subir comprobante');

        $this->post(route('panel.payment.store', $invoice), [
            'amount' => '212.40',
            'method' => 'yape',
            'paid_at' => '2026-12-07',
            'operation_code' => 'OP-7781',
            'receipt' => UploadedFile::fake()->image('yape.jpg'),
        ])->assertRedirect(route('panel.payment', $invoice));

        $payment = Payment::firstOrFail();

        $this->assertSame('pendiente', $payment->status);
        $this->assertSame($this->client->id, $payment->client_id);
        Storage::disk('public')->assertExists($payment->receipt_path);

        // Subirlo no da la factura por pagada: falta que el equipo lo valide.
        $this->assertSame('pendiente', $invoice->fresh()->status);
        $this->get(route('panel.payment', $invoice))->assertSee('Estamos validando tu comprobante');

        app(PaymentManager::class)->approve($payment);

        $this->assertSame('pagado', $invoice->fresh()->status);
    }

    public function test_the_same_operation_code_is_not_accepted_twice(): void
    {
        $invoice = $this->invoice();
        $payload = fn () => [
            'amount' => '100', 'method' => 'yape', 'paid_at' => '2026-12-07',
            'operation_code' => 'OP-1', 'receipt' => UploadedFile::fake()->image('a.jpg'),
        ];

        $this->post(route('panel.payment.store', $invoice), $payload());
        $this->post(route('panel.payment.store', $invoice), $payload())->assertSessionHasErrors('operation_code');

        $this->assertSame(1, Payment::count());
    }

    public function test_a_payment_needs_a_valid_receipt_and_method(): void
    {
        $invoice = $this->invoice();

        $this->post(route('panel.payment.store', $invoice), [
            'amount' => '0', 'method' => 'bitcoin', 'paid_at' => '2027-01-01',
            'receipt' => UploadedFile::fake()->create('virus.exe', 10),
        ])->assertSessionHasErrors(['amount', 'method', 'paid_at', 'receipt']);

        $this->assertSame(0, Payment::count());
    }

    public function test_a_client_cannot_pay_or_see_another_clients_invoice(): void
    {
        [, $other] = $this->makeClient('otro@ejemplo.com', 'Otro Cliente', '11223344');
        $foreign = Invoice::create([
            'client_id' => $other->id, 'code' => 'INV-2026-09999', 'total' => 50, 'status' => 'pendiente',
        ]);

        $this->get(route('panel.payment', $foreign))->assertNotFound();
        $this->post(route('panel.payment.store', $foreign), [
            'amount' => '50', 'method' => 'yape', 'paid_at' => '2026-12-07',
            'receipt' => UploadedFile::fake()->image('a.jpg'),
        ])->assertNotFound();

        $this->assertSame(0, Payment::count());
    }

    // -------------------------------------------------------- Renovación

    public function test_renewing_from_the_portal_issues_the_invoice_and_payment_extends_the_service(): void
    {
        $service = $this->service();

        $response = $this->post(route('panel.service.renew', $service));

        $invoice = Invoice::firstOrFail();
        $response->assertRedirect(route('panel.payment', $invoice));
        $this->assertSame(180.0, (float) $invoice->subtotal);

        // Pedirlo otra vez lleva a la misma factura: no se emite una segunda.
        $this->post(route('panel.service.renew', $service))->assertRedirect(route('panel.payment', $invoice));
        $this->assertSame(1, Invoice::count());

        app(PaymentManager::class)->register($invoice, ['amount' => $invoice->total]);

        $this->assertSame('2027-12-15', $service->fresh()->ends_at->toDateString());
    }

    public function test_a_service_without_a_price_becomes_a_renewal_request(): void
    {
        $service = $this->service(['price' => 0, 'auto_renew' => false]);

        $this->post(route('panel.service.renew', $service))->assertRedirect(route('panel.service', $service));

        $this->assertNotNull($service->fresh()->renewal_requested_at);
        $this->assertSame(0, Invoice::count());
        $this->get(route('panel.service', $service))->assertSee('Recibimos tu solicitud de renovación');
    }

    public function test_a_managed_domain_is_renewed_from_the_portal(): void
    {
        $domain = $this->client->domains()->create([
            'name' => 'rosa.pe', 'renewal_managed' => true, 'expires_at' => '2026-12-20',
            'renewal_price' => 110, 'status' => 'por_vencer',
        ]);
        $external = $this->client->domains()->create([
            'name' => 'externo.com', 'origin' => 'externo', 'renewal_managed' => false,
            'expires_at' => '2026-12-20', 'renewal_price' => 0, 'status' => 'activo',
        ]);

        $this->post(route('panel.domain.renew', $external))->assertForbidden();
        $this->post(route('panel.domain.renew', $domain))->assertRedirect();

        $invoice = Invoice::firstOrFail();
        app(PaymentManager::class)->register($invoice, ['amount' => $invoice->total]);

        $this->assertSame('2027-12-20', $domain->fresh()->expires_at->toDateString());
    }

    public function test_a_client_cannot_renew_another_clients_service(): void
    {
        [, $other] = $this->makeClient('otro@ejemplo.com', 'Otro Cliente', '11223344');
        $foreign = $other->services()->create([
            'name' => 'Ajeno', 'price' => 100, 'billing_cycle' => 'anual', 'status' => 'activo', 'ends_at' => '2026-12-15',
        ]);

        $this->post(route('panel.service.renew', $foreign))->assertNotFound();
        $this->get(route('panel.service', $foreign))->assertNotFound();
        $this->assertSame(0, Invoice::count());
    }

    public function test_the_service_page_shows_discount_and_special_terms(): void
    {
        $service = $this->service([
            'price' => 200, 'discount_type' => 'percent', 'discount_value' => 10,
            'discount_reason' => 'Cliente antiguo', 'special_terms' => 'Incluye 2 horas de soporte al mes.',
            'notes' => 'NOTA INTERNA QUE NO DEBE VERSE',
        ]);

        $this->get(route('panel.service', $service))
            ->assertOk()
            ->assertSee('S/ 180.00')
            ->assertSee('10 % de descuento · Cliente antiguo')
            ->assertSee('Incluye 2 horas de soporte al mes.')
            ->assertDontSee('NOTA INTERNA');
    }

    // ---------------------------------------------------------- Contratar

    public function test_ordering_a_plan_creates_a_pending_service_and_its_first_invoice(): void
    {
        $plan = Product::create([
            'name' => 'Hosting Inicia', 'category' => 'hosting', 'billing_cycle' => 'mensual',
            'price' => 10, 'cycle_prices' => [['cycle' => 'anual', 'price' => 90]],
        ]);

        $this->get('/contratar')->assertOk()->assertSee('Hosting Inicia');
        $this->get(route('order.show', $plan))->assertOk()->assertSee('Anual')->assertSee('Mensual');

        $response = $this->post(route('order.store', $plan), [
            'cycle' => 'anual', 'domain' => 'rosaquispe.pe', 'note' => 'Migrar desde otro proveedor',
        ]);

        $service = Service::firstOrFail();
        $invoice = Invoice::firstOrFail();

        $response->assertRedirect(route('panel.payment', $invoice));
        $this->assertSame('pendiente', $service->status);
        $this->assertSame('anual', $service->billing_cycle);
        $this->assertSame(90.0, (float) $service->price);
        $this->assertSame('Hosting Inicia · rosaquispe.pe', $service->name);
        $this->assertStringContainsString('Migrar desde otro proveedor', $service->notes);
        $this->assertNull($service->ends_at);

        // El primer pago activa el servicio y fija su vencimiento.
        app(PaymentManager::class)->register($invoice, ['amount' => $invoice->total]);

        $this->assertSame('activo', $service->fresh()->status);
        $this->assertSame('2027-12-06', $service->fresh()->ends_at->toDateString());
    }

    public function test_the_negotiated_discount_follows_the_client_when_ordering(): void
    {
        $this->client->update(['discount_percent' => 20]);
        $plan = Product::create(['name' => 'Correo', 'category' => 'correo', 'billing_cycle' => 'anual', 'price' => 100]);

        $this->post(route('order.store', $plan), ['cycle' => 'anual']);

        $this->assertSame(80.0, Service::firstOrFail()->effectivePrice());
        $this->assertSame(80.0, (float) Invoice::firstOrFail()->subtotal);
    }

    public function test_only_plans_the_client_may_buy_can_be_ordered(): void
    {
        [, $other] = $this->makeClient('otro@ejemplo.com', 'Otro Cliente', '11223344');

        $foreign = Product::create(['name' => 'Plan de otro', 'category' => 'hosting', 'billing_cycle' => 'anual', 'price' => 50, 'client_id' => $other->id]);
        $retired = Product::create(['name' => 'Plan retirado', 'category' => 'hosting', 'billing_cycle' => 'anual', 'price' => 50, 'is_active' => false]);
        $mine = Product::create(['name' => 'Plan a mi medida', 'category' => 'hosting', 'billing_cycle' => 'anual', 'price' => 50, 'client_id' => $this->client->id]);

        $this->get('/contratar')->assertSee('Plan a mi medida')->assertDontSee('Plan de otro')->assertDontSee('Plan retirado');
        $this->get(route('order.show', $foreign))->assertNotFound();
        $this->post(route('order.store', $foreign), ['cycle' => 'anual'])->assertNotFound();
        $this->post(route('order.store', $retired), ['cycle' => 'anual'])->assertNotFound();
        $this->post(route('order.store', $mine), ['cycle' => 'trimestral'])->assertSessionHasErrors('cycle');

        $this->assertSame(0, Service::count());
    }

    public function test_a_visitor_sees_the_catalogue_but_must_sign_in_to_order(): void
    {
        auth()->logout();
        $plan = Product::create(['name' => 'Hosting Inicia', 'category' => 'hosting', 'billing_cycle' => 'anual', 'price' => 90]);

        $this->get('/contratar')->assertOk()->assertSee('Hosting Inicia')->assertSee('Entrar para contratar');
        $this->get(route('order.show', $plan))->assertRedirect();
    }

    // ------------------------------------------------------------ Soporte

    public function test_the_client_opens_a_ticket_and_talks_with_support(): void
    {
        Notification::fake();

        $this->post(route('panel.tickets.store'), [
            'subject' => 'Mi correo no envía', 'category' => 'correo', 'priority' => 'alta',
            'message' => 'Desde ayer no salen los mensajes.',
            'attachments' => [UploadedFile::fake()->image('captura.png')],
        ])->assertRedirect();

        $ticket = Ticket::firstOrFail();

        $this->assertSame('abierto', $ticket->status);
        $this->assertSame($this->client->id, $ticket->client_id);
        $this->assertCount(1, $ticket->replies);
        Storage::disk('public')->assertExists($ticket->replies->first()->attachments[0]);

        // Responde el equipo: el ticket queda esperando al cliente y se le avisa.
        $staff = User::factory()->create(['name' => 'Ana Soporte']);
        $ticket->replies()->create(['user_id' => $staff->id, 'message' => 'Revisa tu contraseña SMTP.', 'is_staff' => true]);

        $this->assertSame('esperando_cliente', $ticket->fresh()->status);
        Notification::assertSentTo($this->user, TicketRepliedNotification::class);

        $this->get(route('panel.ticket', $ticket))
            ->assertOk()
            ->assertSee('Revisa tu contraseña SMTP.')
            ->assertSee('Espera tu respuesta');

        $this->post(route('panel.ticket.reply', $ticket), ['message' => 'Era eso, gracias.'])->assertRedirect();
        $this->assertSame('abierto', $ticket->fresh()->status);

        $this->post(route('panel.ticket.close', $ticket))->assertRedirect(route('panel.tickets'));
        $this->assertSame('cerrado', $ticket->fresh()->status);

        // El adjunto se descarga pasando por el portal.
        $this->get(route('panel.ticket.attachment', [$ticket, $ticket->replies->first()->id, 0]))->assertOk();
    }

    public function test_tickets_and_attachments_are_private_to_their_owner(): void
    {
        [$otherUser, $other] = $this->makeClient('otro@ejemplo.com', 'Otro Cliente', '11223344');
        $ticket = $other->tickets()->create(['code' => 'TK-1', 'subject' => 'Privado', 'category' => 'soporte', 'priority' => 'media', 'status' => 'abierto']);
        $reply = $ticket->replies()->create(['user_id' => $otherUser->id, 'message' => 'secreto', 'attachments' => ['ticket-attachments/x.png'], 'is_staff' => false]);
        Storage::disk('public')->put('ticket-attachments/x.png', 'x');

        $this->get(route('panel.ticket', $ticket))->assertNotFound();
        $this->post(route('panel.ticket.reply', $ticket), ['message' => 'hola'])->assertNotFound();
        $this->get(route('panel.ticket.attachment', [$ticket, $reply->id, 0]))->assertNotFound();
        $this->get(route('panel.tickets'))->assertDontSee('Privado');
    }

    public function test_deleting_a_ticket_does_not_break_the_next_code(): void
    {
        $first = $this->client->tickets()->create(['code' => Ticket::generateCode(), 'subject' => 'A', 'category' => 'soporte', 'priority' => 'media', 'status' => 'abierto']);
        $this->client->tickets()->create(['code' => Ticket::generateCode(), 'subject' => 'B', 'category' => 'soporte', 'priority' => 'media', 'status' => 'abierto']);
        $first->delete();

        $this->assertSame('TK-20261207-0003', Ticket::generateCode());
    }

    // ------------------------------------------------------------- Avisos

    public function test_notices_are_listed_opened_and_marked_as_read(): void
    {
        $this->service(['ends_at' => '2026-12-10']);
        $this->artisan('app:process-billing-reminders');

        $notification = $this->user->notifications()->firstOrFail();

        $this->get('/panel/avisos')->assertOk()->assertSee('Recordatorio de vencimiento')->assertSee('Marcar todo como leído');
        $this->get('/panel')->assertOk();

        // Abrirlo lo marca como leído y lleva a lo que anuncia.
        $this->get(route('panel.notifications.open', $notification->id))->assertRedirect($notification->data['url']);
        $this->assertNotNull($notification->fresh()->read_at);

        $this->user->notify(new \App\Notifications\ExpiryReminderNotification('servicio', 'Otro', '10/12/2026', 3));
        $this->post(route('panel.notifications.read'))->assertRedirect();
        $this->assertSame(0, $this->user->unreadNotifications()->count());
    }

    public function test_a_notice_never_redirects_outside_the_portal(): void
    {
        $this->user->notifications()->create([
            'id' => (string) \Illuminate\Support\Str::uuid(),
            'type' => 'manual',
            'data' => ['title' => 'x', 'message' => 'y', 'url' => 'https://sitio-malicioso.example'],
        ]);

        $notification = $this->user->notifications()->firstOrFail();

        $this->get(route('panel.notifications.open', $notification->id))->assertRedirect('/panel/avisos');
    }

    // ---------------------------------------------------------- Mi cuenta

    public function test_the_client_updates_contact_and_billing_data(): void
    {
        $this->get('/panel/cuenta')->assertOk()->assertSee('Datos de contacto')->assertSee('Datos de facturación');

        $this->put(route('panel.account.profile'), [
            'name' => 'Rosa Quispe Mamani', 'phone' => '987654321', 'whatsapp' => '987654321',
            'address' => 'Av. Arequipa 123', 'city' => 'Lima', 'country' => 'Perú',
        ])->assertRedirect(route('panel.account'));

        $this->put(route('panel.account.billing'), [
            'wants_invoice' => '1', 'document_type' => 'ruc', 'document_number' => '20512345678',
        ])->assertRedirect(route('panel.account'));

        $this->client->refresh();
        $this->assertSame('Rosa Quispe Mamani', $this->client->name);
        $this->assertSame('Lima', $this->client->city);
        $this->assertTrue($this->client->wants_invoice);
        $this->assertSame('factura', $this->client->defaultDocumentType());
        $this->assertSame('Rosa Quispe Mamani', $this->user->fresh()->name);

        // Un RUC son once dígitos.
        $this->put(route('panel.account.billing'), ['wants_invoice' => '1', 'document_type' => 'ruc', 'document_number' => '123'])
            ->assertSessionHasErrorsIn('billing', 'document_number');
    }

    public function test_the_client_cannot_change_what_only_staff_decides(): void
    {
        // Campos que no están en el formulario no se cuelan por la petición.
        $this->put(route('panel.account.profile'), [
            'name' => 'Rosa', 'country' => 'Perú',
            'status' => 'suspendido', 'discount_percent' => 90, 'email' => 'otro@correo.com', 'user_id' => 999,
        ]);

        $this->client->refresh();
        $this->assertSame('activo', $this->client->status);
        $this->assertNull($this->client->discount_percent);
        $this->assertSame('rosa@ejemplo.com', $this->client->email);
        $this->assertSame($this->user->id, $this->client->user_id);
    }

    public function test_the_client_changes_their_password_from_the_portal(): void
    {
        $this->put(route('panel.account.password'), [
            'current_password' => 'equivocada', 'password' => 'Nueva-Clave#2027', 'password_confirmation' => 'Nueva-Clave#2027',
        ])->assertSessionHasErrorsIn('password', 'current_password');

        $this->put(route('panel.account.password'), [
            'current_password' => 'Clave-Actual#2026', 'password' => 'corta', 'password_confirmation' => 'corta',
        ])->assertSessionHasErrorsIn('password', 'password');

        $this->put(route('panel.account.password'), [
            'current_password' => 'Clave-Actual#2026', 'password' => 'Nueva-Clave#2027', 'password_confirmation' => 'Nueva-Clave#2027',
        ])->assertRedirect(route('panel.account'));

        $this->assertTrue(Hash::check('Nueva-Clave#2027', $this->user->fresh()->password));
        // Y sigue dentro: no se le expulsa de su propia sesión.
        $this->get('/panel')->assertOk();
    }

    public function test_the_whole_portal_renders_with_the_demo_data(): void
    {
        $this->seed(DatabaseSeeder::class);
        $demo = User::where('email', 'cliente@zuprahost.com')->firstOrFail();
        $this->flushSession();
        $this->actingAs($demo);

        $service = $demo->client->services()->firstOrFail();
        $invoice = $demo->client->invoices()->firstOrFail();

        foreach ([
            '/panel', '/panel/servicios', route('panel.service', $service), '/panel/dominios',
            '/panel/dominios?vista=lista', '/panel/renovaciones', '/panel/pagos', '/panel/pagos?estado=pagadas',
            route('panel.payment', $invoice), '/panel/licencias', '/panel/soporte', '/panel/soporte/nuevo',
            '/panel/avisos', '/panel/cuenta', '/contratar',
        ] as $url) {
            $this->get($url)->assertOk();
        }
    }
}

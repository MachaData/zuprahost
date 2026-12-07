<?php

namespace Tests\Feature;

use App\Filament\Resources\ServiceResource;
use App\Models\Client;
use App\Models\Domain;
use App\Models\Invoice;
use App\Models\Product;
use App\Models\Service;
use App\Models\Setting;
use App\Models\User;
use App\Services\ApisPeruService;
use App\Services\BillingRunner;
use App\Services\PaymentManager;
use App\Services\ServiceManager;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Cobrar y renovar son un solo flujo: una factura de periodo que se paga
 * extiende lo que cobra, y si el pago se cae, lo devuelve a donde estaba.
 */
class RenewalFlowTest extends TestCase
{
    use RefreshDatabase;

    protected Client $client;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-07 10:00:00');
        $this->seed(RolePermissionSeeder::class);

        $admin = User::factory()->create();
        $admin->assignRole('Administrador');
        $this->actingAs($admin);

        $this->client = Client::create([
            'type' => 'natural', 'name' => 'Rosa Quispe', 'document_type' => 'dni',
            'document_number' => '45678912', 'email' => 'rosa@ejemplo.com',
            'country' => 'Perú', 'status' => 'activo',
        ]);
    }

    protected function service(array $attributes = []): Service
    {
        return $this->client->services()->create(array_merge([
            'name' => 'Hosting Emprende', 'price' => 180, 'billing_cycle' => 'anual',
            'status' => 'activo', 'ends_at' => '2026-12-15',
        ], $attributes));
    }

    public function test_paying_the_renewal_invoice_extends_the_service(): void
    {
        $service = $this->service();
        $invoice = app(BillingRunner::class)->run()->first();

        // Emitir la factura no mueve nada: todavía no se cobró.
        $this->assertSame('2026-12-15', $service->fresh()->ends_at->toDateString());

        app(PaymentManager::class)->register($invoice, ['amount' => $invoice->total]);

        $service->refresh();
        $this->assertSame('pagado', $invoice->fresh()->status);
        $this->assertSame('2027-12-15', $service->ends_at->toDateString());
        $this->assertSame('activo', $service->status);

        $renewal = $service->renewals()->firstOrFail();
        $this->assertSame('pago', $renewal->source);
        $this->assertSame($invoice->id, $renewal->invoice_id);
        $this->assertSame('2026-12-15', $renewal->previous_ends_at->toDateString());
    }

    public function test_a_partial_payment_does_not_renew_yet(): void
    {
        $service = $this->service();
        $invoice = app(BillingRunner::class)->run()->first();

        app(PaymentManager::class)->register($invoice, ['amount' => 100]);

        $this->assertSame('parcial', $invoice->fresh()->status);
        $this->assertSame('2026-12-15', $service->fresh()->ends_at->toDateString());
        $this->assertSame(0, $service->renewals()->count());
    }

    public function test_an_expired_service_comes_back_to_life_when_paid(): void
    {
        $service = $this->service(['status' => 'vencido', 'ends_at' => '2026-11-30']);
        $invoice = app(BillingRunner::class)->run()->first();

        app(PaymentManager::class)->register($invoice, ['amount' => $invoice->total]);

        $this->assertSame('activo', $service->fresh()->status);
        $this->assertSame('2027-11-30', $service->fresh()->ends_at->toDateString());
    }

    public function test_rejecting_the_payment_puts_the_service_back(): void
    {
        $service = $this->service();
        $invoice = app(BillingRunner::class)->run()->first();
        $payment = app(PaymentManager::class)->register($invoice, ['amount' => $invoice->total]);

        $this->assertSame('2027-12-15', $service->fresh()->ends_at->toDateString());

        app(PaymentManager::class)->reject($payment, 'El depósito no llegó');

        $this->assertNotSame('pagado', $invoice->fresh()->status);
        $this->assertSame('2026-12-15', $service->fresh()->ends_at->toDateString());
        $this->assertSame(0, $service->renewals()->count());
    }

    public function test_paying_twice_or_recalculating_never_extends_twice(): void
    {
        $service = $this->service();
        $invoice = app(BillingRunner::class)->run()->first();
        app(PaymentManager::class)->register($invoice, ['amount' => $invoice->total]);

        // Cualquier cosa que vuelva a tocar la factura ya pagada.
        $invoice->fresh()->recalculateTotals();
        app(ServiceManager::class)->applyPaidInvoice($invoice->fresh());

        $this->assertSame('2027-12-15', $service->fresh()->ends_at->toDateString());
        $this->assertSame(1, $service->renewals()->count());
    }

    public function test_a_manual_renewal_with_invoice_is_not_extended_again_when_paid(): void
    {
        $service = $this->service();

        $renewal = app(ServiceManager::class)->renew($service, Carbon::parse('2027-12-15'), 180, true);
        $invoice = $renewal->invoice;

        $this->assertSame('2027-12-15', $service->fresh()->ends_at->toDateString());
        // El periodo queda registrado: la facturación automática no lo repite.
        $this->assertSame('2026-12-16', $invoice->items->first()->period_start->toDateString());
        $this->assertCount(0, app(BillingRunner::class)->dueServices(now()->addYears(2))->where('id', $service->id)->filter(
            fn (Service $s) => app(BillingRunner::class)->periodStart($s)->toDateString() === '2026-12-16',
        ));

        app(PaymentManager::class)->register($invoice, ['amount' => $invoice->total]);

        $this->assertSame('2027-12-15', $service->fresh()->ends_at->toDateString());
        $this->assertSame(1, $service->renewals()->count());
    }

    public function test_a_pending_service_is_activated_by_its_first_payment(): void
    {
        // Alta: servicio recién contratado, sin vencimiento todavía.
        $service = $this->service(['status' => 'pendiente', 'ends_at' => null, 'starts_at' => '2026-12-07', 'billing_cycle' => 'semestral']);

        $invoice = app(BillingRunner::class)->invoiceService($service);
        $line = $invoice->items->first();

        $this->assertSame('2026-12-07', $line->period_start->toDateString());
        $this->assertSame('2027-06-06', $line->period_end->toDateString());

        app(PaymentManager::class)->register($invoice, ['amount' => $invoice->total]);

        $this->assertSame('activo', $service->fresh()->status);
        $this->assertSame('2027-06-06', $service->fresh()->ends_at->toDateString());
    }

    public function test_services_without_automatic_renewal_wait_for_someone_to_decide(): void
    {
        $auto = $this->service(['name' => 'Automático']);
        $manual = $this->service(['name' => 'A pedido', 'auto_renew' => false]);
        $oneTime = $this->service(['name' => 'Instalación', 'billing_cycle' => 'unico']);

        $due = app(BillingRunner::class)->dueServices()->pluck('id');

        $this->assertTrue($due->contains($auto->id));
        $this->assertFalse($due->contains($manual->id));
        $this->assertFalse($due->contains($oneTime->id));
    }

    public function test_a_plan_that_does_not_renew_is_not_billed_again(): void
    {
        $plan = Product::create([
            'name' => 'Migración', 'category' => 'migracion', 'billing_cycle' => 'anual',
            'price' => 100, 'is_renewable' => false,
        ]);
        $this->service(['product_id' => $plan->id]);

        $this->assertCount(0, app(BillingRunner::class)->dueServices());
    }

    public function test_managed_domains_are_invoiced_and_renewed_on_payment(): void
    {
        $domain = $this->client->domains()->create([
            'name' => 'rosaquispe.pe', 'origin' => 'propio', 'renewal_managed' => true,
            'expires_at' => '2026-12-12', 'renewal_price' => 110, 'status' => 'por_vencer',
        ]);
        // El que renueva el cliente por su cuenta nunca se cobra.
        $this->client->domains()->create([
            'name' => 'externo.com', 'origin' => 'externo', 'renewal_managed' => false,
            'expires_at' => '2026-12-12', 'renewal_price' => 60, 'status' => 'activo',
        ]);
        $this->service();

        $invoices = app(BillingRunner::class)->run();

        // Una sola factura para el cliente, con servicio y dominio.
        $this->assertCount(1, $invoices);
        $invoice = $invoices->first();
        $this->assertCount(2, $invoice->items);
        $this->assertSame($domain->id, $invoice->items->firstWhere('domain_id')->domain_id);

        // Correr otra vez no duplica nada.
        $this->assertCount(0, app(BillingRunner::class)->run());

        app(PaymentManager::class)->register($invoice, ['amount' => $invoice->total]);

        $this->assertSame('2027-12-12', $domain->fresh()->expires_at->toDateString());
        $this->assertSame('activo', $domain->fresh()->status);
    }

    public function test_a_domain_already_billed_through_a_service_is_not_billed_twice(): void
    {
        $plan = Product::create(['name' => 'Dominio .pe', 'category' => 'dominio', 'billing_cycle' => 'anual', 'price' => 110]);
        $domain = $this->client->domains()->create([
            'name' => 'rosaquispe.pe', 'renewal_managed' => true,
            'expires_at' => '2026-12-12', 'renewal_price' => 110, 'status' => 'activo',
        ]);
        $this->service(['name' => 'Dominio rosaquispe.pe', 'product_id' => $plan->id, 'domain_id' => $domain->id, 'price' => 110]);

        $this->assertCount(0, app(BillingRunner::class)->dueDomains());
        $this->assertCount(1, app(BillingRunner::class)->run()->first()->items);
    }

    public function test_domain_invoicing_can_be_switched_off(): void
    {
        $this->client->domains()->create([
            'name' => 'rosaquispe.pe', 'renewal_managed' => true,
            'expires_at' => '2026-12-12', 'renewal_price' => 110, 'status' => 'activo',
        ]);

        Setting::set('billing_invoice_domains', '0', 'cobranza');

        $this->assertCount(0, app(BillingRunner::class)->run());
    }

    public function test_lead_and_due_days_come_from_settings(): void
    {
        $this->service(['ends_at' => '2027-01-10']); // a 34 días

        $this->assertCount(0, app(BillingRunner::class)->dueServices());

        Setting::set('billing_lead_days', '45', 'cobranza');
        Setting::set('billing_due_days', '10', 'cobranza');

        $invoice = app(BillingRunner::class)->run()->first();

        $this->assertNotNull($invoice);
        $this->assertSame('2026-12-17', $invoice->due_at->toDateString());
    }

    public function test_prices_can_include_tax_without_touching_older_invoices(): void
    {
        // Antes del cambio: el impuesto se suma encima.
        $old = Invoice::create(['client_id' => $this->client->id, 'code' => Invoice::generateCode(), 'status' => 'pendiente']);
        $old->items()->create(['description' => 'Hosting', 'quantity' => 1, 'unit_price' => 118]);
        $old->recalculateTotals();
        $this->assertSame(139.24, (float) $old->total);

        Setting::set('billing_prices_include_tax', '1', 'cobranza');

        $new = Invoice::create(['client_id' => $this->client->id, 'code' => Invoice::generateCode(), 'status' => 'pendiente']);
        $new->items()->create(['description' => 'Hosting', 'quantity' => 1, 'unit_price' => 118]);
        $new->recalculateTotals();

        $this->assertSame(118.0, (float) $new->total);
        $this->assertSame(100.0, (float) $new->subtotal);
        $this->assertSame(18.0, (float) $new->tax);

        // La antigua se recalcula con su propia regla, no con la nueva.
        $old->fresh()->recalculateTotals();
        $this->assertSame(139.24, (float) $old->fresh()->total);
    }

    public function test_the_electronic_invoice_lines_add_up_to_its_totals(): void
    {
        foreach ([false, true] as $includesTax) {
            Setting::set('billing_prices_include_tax', $includesTax ? '1' : '0', 'cobranza');

            $invoice = Invoice::create([
                'client_id' => $this->client->id, 'code' => Invoice::generateCode(),
                'status' => 'pendiente', 'document_type' => 'boleta',
            ]);
            $invoice->items()->create(['description' => 'Hosting', 'quantity' => 1, 'unit_price' => 118]);
            $invoice->items()->create(['description' => 'Dominio', 'quantity' => 2, 'unit_price' => 59]);
            $invoice->recalculateTotals();

            $payload = app(ApisPeruService::class)->buildPayload($invoice->fresh());

            $lineValue = collect($payload['details'])->sum('mtoValorVenta');
            $lineTax = collect($payload['details'])->sum('igv');

            $this->assertEqualsWithDelta($payload['mtoOperGravadas'], $lineValue, 0.02);
            $this->assertEqualsWithDelta($payload['mtoIGV'], $lineTax, 0.02);
            $this->assertEqualsWithDelta($payload['mtoImpVenta'], $lineValue + $lineTax, 0.02);
        }
    }

    public function test_the_electronic_invoice_uses_the_requested_fiscal_data_and_company_settings(): void
    {
        Setting::set('company_ruc', '20600000001', 'empresa');
        Setting::set('company_name', 'MachaData E.I.R.L.', 'empresa');

        $invoice = Invoice::create([
            'client_id' => $this->client->id, 'code' => Invoice::generateCode(), 'status' => 'pagado',
            'document_type' => 'factura', 'billing_document_type' => 'ruc',
            'billing_document_number' => '20512345678', 'billing_name' => 'Rosa Quispe S.A.C.',
        ]);

        $payload = app(ApisPeruService::class)->buildPayload($invoice);

        $this->assertSame('20600000001', $payload['company']['ruc']);
        $this->assertSame('MachaData E.I.R.L.', $payload['company']['razonSocial']);
        $this->assertSame('6', $payload['client']['tipoDoc']);
        $this->assertSame('20512345678', $payload['client']['numDoc']);
        $this->assertSame('Rosa Quispe S.A.C.', $payload['client']['rznSocial']);
    }

    public function test_deleting_an_invoice_does_not_break_the_next_code(): void
    {
        $first = Invoice::create(['client_id' => $this->client->id, 'code' => Invoice::generateCode(), 'status' => 'pendiente']);
        Invoice::create(['client_id' => $this->client->id, 'code' => Invoice::generateCode(), 'status' => 'pendiente']);
        $first->delete();

        // Contando facturas, el siguiente código repetía el de la segunda.
        $this->assertSame('INV-2026-00003', Invoice::generateCode());
    }

    public function test_admin_bills_and_manages_a_service_from_the_list(): void
    {
        $service = $this->service();

        $list = fn () => Livewire::test(ServiceResource\Pages\ListServices::class);

        $list()->callTableAction('facturar', $service)->assertHasNoTableActionErrors();
        $this->assertSame(1, Invoice::count());

        // Volver a pulsarlo no duplica el periodo.
        $list()->callTableAction('facturar', $service);
        $this->assertSame(1, Invoice::count());

        $list()->callTableAction('suspender', $service, ['reason' => 'Falta de pago']);
        $this->assertSame('suspendido', $service->fresh()->status);
        $this->assertStringContainsString('Falta de pago', $service->fresh()->notes);

        $list()->callTableAction('reactivar', $service->fresh());
        $this->assertSame('activo', $service->fresh()->status);

        $list()->callTableAction('cancelar', $service->fresh(), ['reason' => 'Migró']);
        $this->assertSame('cancelado', $service->fresh()->status);
        // Un servicio cancelado ya no se factura.
        $this->assertCount(0, app(BillingRunner::class)->dueServices());
    }

    public function test_hosting_follows_its_service_when_renewed(): void
    {
        $service = $this->service();
        $hosting = $this->client->hostings()->create([
            'service_id' => $service->id, 'plan' => 'Emprende', 'status' => 'activo', 'expires_at' => '2026-12-15',
        ]);

        $invoice = app(BillingRunner::class)->run()->first();
        app(PaymentManager::class)->register($invoice, ['amount' => $invoice->total]);

        $this->assertSame('2027-12-15', $hosting->fresh()->expires_at->toDateString());
    }
}

<?php

namespace Tests\Feature;

use App\Filament\Resources\ProductResource;
use App\Filament\Resources\ServiceResource;
use App\Models\Client;
use App\Models\Product;
use App\Models\Service;
use App\Models\User;
use App\Services\BillingRunner;
use App\Support\BillingCycle;
use App\Support\Catalog;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Planes flexibles: ciclos, precios por ciclo, descuentos y planes a medida.
 * Nada de esto debe alterar la tarifa comercial ni lo ya contratado.
 */
class FlexibleBillingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-07 10:00:00');
        $this->seed(RolePermissionSeeder::class);

        $admin = User::factory()->create();
        $admin->assignRole('Administrador');
        $this->actingAs($admin);
    }

    protected function client(array $attributes = []): Client
    {
        return Client::create(array_merge([
            'type' => 'empresa', 'name' => 'Agencia Andina', 'document_type' => 'ruc',
            'document_number' => '20512345678', 'email' => 'hola@andina.pe',
            'country' => 'Perú', 'status' => 'activo',
        ], $attributes));
    }

    protected function plan(array $attributes = []): Product
    {
        return Product::create(array_merge([
            'name' => 'Hosting Emprende', 'category' => 'hosting',
            'billing_cycle' => 'mensual', 'price' => 20,
        ], $attributes));
    }

    public function test_every_cycle_advances_the_right_number_of_months(): void
    {
        $from = Carbon::parse('2026-01-31');

        $this->assertSame('2026-02-28', BillingCycle::advance($from, 'mensual')->toDateString());
        $this->assertSame('2026-04-30', BillingCycle::advance($from, 'trimestral')->toDateString());
        $this->assertSame('2026-07-31', BillingCycle::advance($from, 'semestral')->toDateString());
        $this->assertSame('2027-01-31', BillingCycle::advance($from, 'anual')->toDateString());
        $this->assertSame('2028-01-31', BillingCycle::advance($from, 'bienal')->toDateString());
        $this->assertSame('2026-06-30', BillingCycle::advance($from, 'personalizado', 5)->toDateString());
        // Un pago único no tiene periodo siguiente.
        $this->assertSame('2026-01-31', BillingCycle::advance($from, 'unico')->toDateString());
        $this->assertNull(BillingCycle::months('unico'));
    }

    public function test_a_plan_knows_its_price_for_each_cycle(): void
    {
        $plan = $this->plan(['cycle_prices' => [['cycle' => 'anual', 'price' => 180]]]);

        $this->assertSame(20.0, $plan->priceFor('mensual'));
        // El anual tiene precio propio, más barato que doce mensualidades.
        $this->assertSame(180.0, $plan->priceFor('anual'));
        // El trimestral no se cargó: se calcula en proporción.
        $this->assertSame(60.0, $plan->priceFor('trimestral'));
        $this->assertSame(100.0, $plan->priceFor('personalizado', 5));
    }

    public function test_a_quarterly_service_is_billed_for_three_months(): void
    {
        $service = $this->client()->services()->create([
            'name' => 'Mantenimiento', 'price' => 300, 'billing_cycle' => 'trimestral',
            'status' => 'activo', 'ends_at' => '2026-12-15',
        ]);

        $invoice = app(BillingRunner::class)->run()->first();
        $line = $invoice->items->first();

        $this->assertSame('2026-12-16', $line->period_start->toDateString());
        $this->assertSame('2027-03-15', $line->period_end->toDateString());
        $this->assertSame(300.0, (float) $line->unit_price);
    }

    public function test_a_service_discount_lowers_what_is_billed_and_is_named_on_the_invoice(): void
    {
        $service = $this->client()->services()->create([
            'name' => 'Hosting Pro', 'price' => 200, 'billing_cycle' => 'anual',
            'status' => 'activo', 'ends_at' => '2026-12-15',
            'discount_type' => 'percent', 'discount_value' => 25, 'discount_reason' => 'Cliente antiguo',
        ]);

        $this->assertSame(50.0, $service->discountAmount());
        $this->assertSame(150.0, $service->effectivePrice());
        $this->assertTrue($service->hasNegotiatedTerms());

        $line = app(BillingRunner::class)->run()->first()->items->first();

        $this->assertSame(150.0, (float) $line->unit_price);
        $this->assertStringContainsString('25 % de descuento · Cliente antiguo', $line->description);
        // El precio pactado no se pisa: el descuento es aparte.
        $this->assertSame(200.0, (float) $service->fresh()->price);
    }

    public function test_an_expired_discount_stops_applying(): void
    {
        $service = $this->client()->services()->create([
            'name' => 'Hosting Pro', 'price' => 200, 'billing_cycle' => 'anual',
            'status' => 'activo', 'ends_at' => '2026-12-15',
            'discount_type' => 'amount', 'discount_value' => 40, 'discount_ends_at' => '2026-12-10',
        ]);

        // Hoy (7 de diciembre) todavía aplica…
        $this->assertSame(160.0, $service->effectivePrice());
        // …pero el periodo que se factura empieza el 16, ya sin descuento.
        $this->assertSame(200.0, (float) app(BillingRunner::class)->run()->first()->items->first()->unit_price);
    }

    public function test_a_discount_never_makes_the_price_negative(): void
    {
        $service = new Service(['price' => 50, 'discount_type' => 'amount', 'discount_value' => 80]);

        $this->assertSame(0.0, $service->effectivePrice());
    }

    public function test_a_custom_plan_is_only_offered_to_its_client_and_never_in_public(): void
    {
        $owner = $this->client();
        $other = $this->client(['name' => 'Otro Cliente', 'email' => 'otro@cliente.pe', 'document_number' => '20999999999']);

        $commercial = $this->plan();
        $custom = $this->plan(['name' => 'Hosting Andina a medida', 'price' => 12, 'client_id' => $owner->id]);

        $forOwner = collect(ServiceResource::planOptions($owner->id))->flatMap(fn ($group) => array_keys($group));
        $forOther = collect(ServiceResource::planOptions($other->id))->flatMap(fn ($group) => array_keys($group));

        $this->assertTrue($forOwner->contains($custom->id));
        $this->assertTrue($forOwner->contains($commercial->id));
        $this->assertFalse($forOther->contains($custom->id));

        // El sitio público solo enseña la tarifa comercial.
        $this->assertFalse(Catalog::plansByCategory()->flatten()->contains('id', $custom->id));
        $this->get('/')->assertOk()->assertDontSee('Hosting Andina a medida');
    }

    public function test_creating_a_custom_plan_from_a_commercial_one_leaves_the_original_untouched(): void
    {
        $client = $this->client();
        $plan = $this->plan(['price' => 180, 'billing_cycle' => 'anual', 'disk_limit_mb' => 20480]);

        Livewire::test(ProductResource\Pages\ListProducts::class)
            ->callTableAction('personalizar', $plan, [
                'client_id' => $client->id,
                'name' => 'Hosting Emprende · Andina',
                'billing_cycle' => 'semestral',
                'price' => 75,
            ])
            ->assertHasNoTableActionErrors();

        $custom = Product::where('client_id', $client->id)->firstOrFail();

        $this->assertSame('semestral', $custom->billing_cycle);
        $this->assertSame(75.0, (float) $custom->price);
        $this->assertSame(20480, $custom->disk_limit_mb);
        $this->assertSame(180.0, (float) $plan->fresh()->price);
        $this->assertNull($plan->fresh()->client_id);
    }

    public function test_changing_a_plan_price_does_not_touch_contracted_services(): void
    {
        $plan = $this->plan(['price' => 180, 'billing_cycle' => 'anual']);
        $service = $this->client()->services()->create([
            'product_id' => $plan->id, 'name' => 'Hosting', 'price' => 150,
            'billing_cycle' => 'anual', 'status' => 'activo',
        ]);

        $plan->update(['price' => 220]);

        $this->assertSame(150.0, (float) $service->fresh()->price);
        // Y el servicio queda señalado como negociado: no sigue la tarifa.
        $this->assertTrue($service->fresh()->hasNegotiatedTerms());
    }

    public function test_admin_contracts_a_service_with_custom_cycle_and_discount(): void
    {
        $client = $this->client(['discount_percent' => 10]);
        $plan = $this->plan(['cycle_prices' => [['cycle' => 'anual', 'price' => 180]]]);

        Livewire::test(ServiceResource\Pages\CreateService::class)
            ->fillForm([
                'client_id' => $client->id,
                'product_id' => $plan->id,
                'name' => 'Hosting Emprende · andina.pe',
                'billing_cycle' => 'personalizado',
                'cycle_months' => 5,
                'price' => 90,
                'discount_type' => 'amount',
                'discount_value' => 15,
                'discount_reason' => 'Paquete con dominio',
                'status' => 'activo',
                'starts_at' => '2026-12-07',
                'ends_at' => '2027-05-06',
                'special_terms' => 'Precio congelado dos años.',
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $service = Service::firstOrFail();

        $this->assertSame(5, $service->cycle_months);
        $this->assertSame('Cada 5 meses', $service->cycleLabel());
        $this->assertSame(75.0, $service->effectivePrice());
        $this->assertSame('Precio congelado dos años.', $service->special_terms);
        $this->assertTrue($service->auto_renew);
        // Vencimiento y próxima renovación son la misma fecha.
        $this->assertSame('2027-05-06', $service->next_renewal_at->toDateString());
    }

    public function test_the_plan_form_saves_prices_for_other_cycles(): void
    {
        Livewire::test(ProductResource\Pages\CreateProduct::class)
            ->fillForm([
                'name' => 'Correo Empresa',
                'category' => 'correo',
                'billing_cycle' => 'mensual',
                'price' => 25,
                'cycle_prices' => [
                    ['cycle' => 'trimestral', 'price' => 70],
                    ['cycle' => 'anual', 'price' => 250],
                ],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $plan = Product::firstOrFail();

        $this->assertEquals(['mensual' => 25.0, 'trimestral' => 70.0, 'anual' => 250.0], $plan->cyclePriceTable());
        $this->assertSame(250.0, $plan->priceFor('anual'));

        // Y al volver a abrirlo, las filas siguen ahí.
        Livewire::test(ProductResource\Pages\EditProduct::class, ['record' => $plan->id])
            ->assertFormSet(fn (array $state) => count($state['cycle_prices']) === 2)
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertEquals(['mensual' => 25.0, 'trimestral' => 70.0, 'anual' => 250.0], $plan->fresh()->cyclePriceTable());
    }

    public function test_monthly_recurring_value_is_normalised_across_cycles(): void
    {
        $annual = new Service(['price' => 120, 'billing_cycle' => 'anual']);
        $quarterly = new Service(['price' => 90, 'billing_cycle' => 'trimestral', 'discount_type' => 'percent', 'discount_value' => 50]);
        $oneTime = new Service(['price' => 500, 'billing_cycle' => 'unico']);

        $this->assertSame(10.0, $annual->monthlyValue());
        $this->assertSame(15.0, $quarterly->monthlyValue());
        $this->assertSame(0.0, $oneTime->monthlyValue());
    }

    public function test_an_active_recurring_service_always_gets_an_expiry_date(): void
    {
        $client = $this->client();
        $plan = $this->plan(['billing_cycle' => 'trimestral', 'price' => 150]);

        // Elegir el plan propone el vencimiento: un periodo desde hoy.
        $form = Livewire::test(ServiceResource\Pages\CreateService::class)
            ->fillForm(['client_id' => $client->id, 'status' => 'activo'])
            ->fillForm(['product_id' => $plan->id])
            ->assertFormSet(['billing_cycle' => 'trimestral', 'ends_at' => '2027-03-06']);

        // Sin esa fecha el servicio nunca avisaría ni se cobraría: se exige.
        $form->fillForm(['ends_at' => null])
            ->call('create')
            ->assertHasFormErrors(['ends_at' => 'required']);

        // Un servicio pendiente sí puede quedar sin fecha: la fija su primer cobro.
        $form->fillForm(['status' => 'pendiente', 'ends_at' => null])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertNull(Service::where('client_id', $client->id)->firstOrFail()->ends_at);
    }
}

<?php

namespace App\Http\Controllers\Portal;

use App\Models\Product;
use App\Services\BillingRunner;
use App\Support\BillingCycle;
use App\Support\Catalog;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Contratar un servicio desde el portal.
 *
 * El pedido crea el servicio como «pendiente» y emite la factura de su
 * primer periodo. Al registrarse el pago el servicio pasa a activo: es el
 * mismo flujo de cobro que una renovación, así que no hay un camino aparte
 * que mantener.
 */
class OrderController extends PortalController
{
    /**
     * Catálogo. Es público: quien todavía no es cliente lo ve y, al elegir,
     * se le pide entrar.
     */
    public function index(Request $request): View
    {
        $client = $request->user()?->client;

        $plans = Product::query()
            ->where('is_active', true)
            ->availableFor($client?->id)
            ->orderBy('price')
            ->get()
            ->groupBy('category');

        // Mismo orden que el sitio público; las categorías sin ficha, al final.
        $order = array_flip(array_keys(Catalog::PRESENTATION));

        return view('order.catalog', [
            'client' => $client,
            'groups' => $plans
                ->sortBy(fn ($products, string $category) => $order[$category] ?? 999)
                ->map(fn ($products, string $category) => Catalog::describe($category) + ['plans' => $products]),
            'selected' => (string) $request->query('categoria', ''),
        ]);
    }

    public function show(Request $request, int $product): View
    {
        $client = $this->client($request);
        $plan = $this->plan($client->id, $product);

        return view('order.confirm', [
            'client' => $client,
            'plan' => $plan,
            'cycles' => $plan->cyclePriceTable(),
            'features' => $plan->planFeatures(),
            'discountPercent' => (float) $client->discount_percent,
            'pricesIncludeTax' => \App\Support\BillingSettings::pricesIncludeTax(),
            'taxRate' => \App\Support\BillingSettings::taxRate(),
        ]);
    }

    public function store(Request $request, int $product, BillingRunner $billing): RedirectResponse
    {
        $client = $this->client($request);
        $plan = $this->plan($client->id, $product);

        $data = $request->validate([
            'cycle' => ['required', Rule::in(array_keys($plan->cyclePriceTable()))],
            'domain' => ['nullable', 'string', 'max:120'],
            'note' => ['nullable', 'string', 'max:1000'],
        ]);

        // Un doble envío del formulario no debe crear dos pedidos iguales.
        $duplicate = $client->services()
            ->where('product_id', $plan->id)
            ->where('status', 'pendiente')
            ->where('created_at', '>=', now()->subMinutes(2))
            ->first();

        if ($duplicate) {
            return redirect()->route('panel.service', $duplicate)
                ->with('status', 'Este pedido ya estaba registrado.');
        }

        [$service, $invoice] = DB::transaction(function () use ($client, $plan, $data, $billing) {
            $name = $plan->name.(filled($data['domain'] ?? null) ? ' · '.trim($data['domain']) : '');

            $service = $client->services()->create([
                'product_id' => $plan->id,
                'name' => $name,
                'price' => $plan->priceFor($data['cycle'], $plan->cycle_months),
                'billing_cycle' => $data['cycle'],
                'cycle_months' => $data['cycle'] === BillingCycle::CUSTOM ? $plan->cycle_months : null,
                'starts_at' => today(),
                'status' => 'pendiente',
                'auto_renew' => $plan->is_renewable && BillingCycle::isRecurring($data['cycle']),
                // El descuento acordado con el cliente lo acompaña también
                // cuando contrata por su cuenta.
                'discount_type' => $client->discount_percent > 0 ? 'percent' : null,
                'discount_value' => $client->discount_percent > 0 ? $client->discount_percent : 0,
                'discount_reason' => $client->discount_percent > 0 ? 'Descuento acordado con el cliente' : null,
                'notes' => trim("Pedido desde el portal el ".now()->format('d/m/Y H:i').'.'
                    .(filled($data['domain'] ?? null) ? "\nDominio indicado: ".$data['domain'] : '')
                    .(filled($data['note'] ?? null) ? "\nComentario del cliente: ".$data['note'] : '')),
            ]);

            $invoice = $service->effectivePrice() > 0 ? $billing->invoiceService($service) : null;

            return [$service, $invoice];
        });

        if ($invoice) {
            return redirect()
                ->route('panel.payment', $invoice)
                ->with('status', "Pedido registrado. Paga esta factura y activamos «{$service->name}».");
        }

        return redirect()
            ->route('panel.service', $service)
            ->with('status', 'Pedido registrado. Te contactaremos para activarlo.');
    }

    /**
     * Solo lo que este cliente puede contratar: planes activos, comerciales
     * o armados para él. El plan a medida de otro cliente responde 404.
     */
    protected function plan(int $clientId, int $product): Product
    {
        return Product::query()
            ->where('is_active', true)
            ->availableFor($clientId)
            ->findOrFail($product);
    }
}

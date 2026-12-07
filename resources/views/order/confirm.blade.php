@php
    use App\Support\BillingCycle;

    $default = old('cycle', $plan->billing_cycle);
@endphp

<x-portal-shell :client="$client" active="order" title="Contratar {{ $plan->name }}">
    <div class="mx-auto max-w-3xl">
        <a href="{{ route('order.create') }}" class="ys-link mb-4">
            <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"
                stroke-linecap="round" stroke-linejoin="round"><path d="m15 18-6-6 6-6"/></svg>
            Volver al catálogo
        </a>

        <p class="ys-eyebrow">Paso 2 de 2 · Confirmar</p>
        <h1 class="mt-1 text-2xl font-extrabold tracking-tight text-ink sm:text-3xl">{{ $plan->name }}</h1>
        @if ($plan->description)
            <p class="mt-1 text-muted">{{ $plan->description }}</p>
        @endif

        <div class="mt-6">
            <x-portal-flash/>
        </div>

        <form method="POST" action="{{ route('order.store', $plan) }}" class="space-y-6">
            @csrf

            <section class="ys-card">
                <h2 class="font-bold text-ink">¿Cada cuánto quieres pagar?</h2>

                <div class="mt-4 space-y-2.5">
                    @foreach ($cycles as $cycle => $price)
                        @php
                            $net = $discountPercent > 0 ? round($price * (1 - $discountPercent / 100), 2) : $price;
                            $months = BillingCycle::months($cycle, $plan->cycle_months);
                        @endphp
                        <label class="zp-choice">
                            <span class="flex items-center gap-3">
                                <input type="radio" name="cycle" value="{{ $cycle }}" class="size-4 accent-[var(--color-brand-600)]"
                                    @checked($default === $cycle) required>
                                <span>
                                    <span class="block font-semibold text-ink">{{ BillingCycle::label($cycle, $plan->cycle_months) }}</span>
                                    @if ($months && $months > 1)
                                        <span class="block text-xs text-muted">Equivale a S/ {{ number_format($net / $months, 2) }} al mes</span>
                                    @endif
                                </span>
                            </span>
                            <span class="text-right">
                                @if ($discountPercent > 0)
                                    <span class="block text-xs text-muted line-through">S/ {{ number_format($price, 2) }}</span>
                                @endif
                                <span class="zp-num block font-bold text-ink">S/ {{ number_format($net, 2) }}</span>
                            </span>
                        </label>
                    @endforeach
                </div>

                <p class="zp-help mt-3">
                    @if ($discountPercent > 0)
                        Incluye tu descuento de {{ rtrim(rtrim(number_format($discountPercent, 2), '0'), '.') }} %.
                    @endif
                    {{ $pricesIncludeTax ? 'Precios con IGV incluido.' : 'Precios sin IGV: se añade '.rtrim(rtrim(number_format($taxRate * 100, 2), '0'), '.').' % en la factura.' }}
                </p>
            </section>

            <section class="ys-card grid gap-4">
                <h2 class="font-bold text-ink">Detalles del pedido</h2>

                <div>
                    <label for="domain" class="zp-label">Dominio <span class="font-normal text-muted">(si aplica)</span></label>
                    <input id="domain" name="domain" class="zp-input" maxlength="120"
                        value="{{ old('domain') }}" placeholder="miempresa.com">
                    <p class="zp-help">El dominio que quieres registrar o donde va este servicio.</p>
                </div>

                <div>
                    <label for="note" class="zp-label">Comentario <span class="font-normal text-muted">(opcional)</span></label>
                    <textarea id="note" name="note" class="zp-input" maxlength="1000" rows="3"
                        placeholder="Algo que debamos saber para dejarlo listo.">{{ old('note') }}</textarea>
                </div>
            </section>

            @if ($features)
                <section class="ys-card">
                    <h2 class="font-bold text-ink">Lo que incluye</h2>
                    <ul class="mt-3 grid gap-x-8 sm:grid-cols-2">
                        @foreach ($features as $feature)
                            <li class="zs-feature">
                                <span class="text-muted">{{ $feature['label'] }}</span>
                                <span class="font-semibold text-ink">{{ $feature['value'] }}</span>
                            </li>
                        @endforeach
                    </ul>
                </section>
            @endif

            <div class="flex flex-wrap items-center justify-between gap-4 rounded-2xl border border-line bg-white px-6 py-5">
                <p class="max-w-md text-sm text-muted">
                    Al confirmar emitimos la factura de tu primer periodo. El servicio se activa cuando registramos tu pago.
                </p>
                <button type="submit" class="ys-btn ys-btn--primary">Confirmar pedido</button>
            </div>
        </form>
    </div>
</x-portal-shell>

{{-- Catálogo de lo que se puede contratar. Lo ven el cliente (dentro de su
     portal) y el visitante (en el sitio público). --}}
<div class="mx-auto max-w-6xl">
    <x-portal-flash/>

    <p class="ys-eyebrow">Catálogo</p>
    <h1 class="mt-2 text-2xl font-extrabold tracking-tight text-ink sm:text-3xl">¿Qué deseas contratar?</h1>
    <p class="mt-1 max-w-2xl text-muted">
        Elige el plan. En el siguiente paso confirmas el ciclo de pago y te emitimos la factura;
        al registrar tu pago, activamos el servicio.
    </p>

    @if ($groups->isEmpty())
        <div class="ys-card mt-8 text-center">
            <p class="font-semibold text-ink">Todavía no hay planes publicados</p>
            <p class="mt-1 text-sm text-muted">Escríbenos y armamos una propuesta para ti.</p>
        </div>
    @endif

    {{-- Índice de categorías --}}
    @if ($groups->count() > 1)
        <nav class="mt-6 flex flex-wrap gap-2" aria-label="Categorías">
            @foreach ($groups as $group)
                <a href="#cat-{{ $group['key'] }}" class="zp-tab">{{ $group['label'] }}</a>
            @endforeach
        </nav>
    @endif

    @foreach ($groups as $group)
        <section id="cat-{{ $group['key'] }}" class="mt-10 scroll-mt-6">
            <div class="flex items-center gap-3">
                <span class="ys-icon !size-10 !rounded-lg">
                    <svg class="size-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"
                        stroke-linecap="round" stroke-linejoin="round">{!! $group['icon'] !!}</svg>
                </span>
                <div>
                    <h2 class="text-lg font-bold text-ink">{{ $group['label'] }}</h2>
                    @if ($group['tagline'])
                        <p class="text-sm text-muted">{{ $group['tagline'] }}</p>
                    @endif
                </div>
            </div>

            <div class="mt-5 grid gap-5 sm:grid-cols-2 lg:grid-cols-3">
                @foreach ($group['plans'] as $plan)
                    <article class="zs-plan">
                        @if ($plan->isCustom())
                            <span class="zp-badge mb-3 self-start bg-amber-50 text-amber-800">Plan a tu medida</span>
                        @endif

                        <h3 class="text-base font-bold text-ink">{{ $plan->name }}</h3>
                        @if ($plan->description)
                            <p class="mt-1 text-sm leading-relaxed text-muted">{{ $plan->description }}</p>
                        @endif

                        <p class="mt-4">
                            <span class="zs-plan__price zp-num">S/ {{ number_format((float) $plan->price, (float) $plan->price == floor((float) $plan->price) ? 0 : 2) }}</span>
                            <span class="zs-plan__cycle">{{ $plan->cycleSuffix() }}</span>
                        </p>

                        @php $others = collect($plan->cyclePriceTable())->except($plan->billing_cycle); @endphp
                        @if ($others->isNotEmpty())
                            <p class="mt-1 text-xs text-muted">
                                También
                                {{ $others->map(fn ($price, $cycle) => 'S/ '.number_format($price, 2).' '.\App\Support\BillingCycle::suffix($cycle))->implode(' · ') }}
                            </p>
                        @endif

                        @php $features = array_slice($plan->planFeatures(), 0, 6); @endphp
                        @if ($features)
                            <ul class="mt-4 flex-1">
                                @foreach ($features as $feature)
                                    <li class="zs-feature">
                                        <span class="text-muted">{{ $feature['label'] }}</span>
                                        <span class="font-semibold text-ink">{{ $feature['value'] }}</span>
                                    </li>
                                @endforeach
                            </ul>
                        @else
                            <div class="flex-1"></div>
                        @endif

                        @if ($client)
                            <a href="{{ route('order.show', $plan) }}" class="ys-btn ys-btn--primary mt-5 w-full">Contratar</a>
                        @else
                            <a href="{{ url('/client/login') }}" class="ys-btn ys-btn--outline mt-5 w-full">Entrar para contratar</a>
                        @endif
                    </article>
                @endforeach
            </div>
        </section>
    @endforeach

    <p class="mt-10 text-sm text-muted">
        ¿Necesitas algo distinto?
        @if ($client)
            <a href="{{ route('panel.tickets.create', ['asunto' => 'Quiero una propuesta a medida', 'categoria' => 'otro']) }}" class="font-semibold text-brand-600 hover:text-brand-700">Pídenos una propuesta a medida</a>.
        @else
            Escríbenos y armamos una propuesta a tu medida.
        @endif
    </p>
</div>

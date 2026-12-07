@php
    $tones = [
        'success' => ['bg-emerald-50 text-emerald-700', '<circle cx="12" cy="12" r="9"/><path d="m8.5 12.5 2.5 2.5 4.5-5"/>'],
        'warning' => ['bg-amber-50 text-amber-700', '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>'],
        'danger' => ['bg-red-50 text-red-700', '<path d="M12 3 2.5 20h19z"/><path d="M12 10v4M12 17h.01"/>'],
        'info' => ['bg-brand-100 text-brand-700', '<path d="M18 8a6 6 0 1 0-12 0c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.7 21a2 2 0 0 1-3.4 0"/>'],
    ];
@endphp

<x-portal-shell :client="$client" active="notices" title="Avisos">
    <div class="mx-auto max-w-3xl">
        <x-portal-flash/>

        <div class="flex flex-wrap items-end justify-between gap-4">
            <div>
                <p class="ys-eyebrow">Avisos</p>
                <h1 class="mt-2 text-2xl font-extrabold tracking-tight text-ink sm:text-3xl">Lo que te hemos avisado</h1>
                <p class="mt-1 text-muted">Vencimientos, facturas nuevas, pagos validados y respuestas de soporte.</p>
            </div>

            @if ($unread > 0)
                <form method="POST" action="{{ route('panel.notifications.read') }}">
                    @csrf
                    <button type="submit" class="ys-btn ys-btn--ghost border border-line bg-white">Marcar todo como leído</button>
                </form>
            @endif
        </div>

        <section class="ys-card mt-6 !p-0 overflow-hidden">
            @forelse ($notifications as $notification)
                @php
                    $data = $notification->data;
                    [$toneClass, $icon] = $tones[$data['tone'] ?? 'info'] ?? $tones['info'];
                    $isUnread = $notification->read_at === null;
                @endphp
                <a href="{{ route('panel.notifications.open', $notification->id) }}"
                    @class(['flex items-start gap-4 border-b border-line px-6 py-4 transition last:border-0 hover:bg-brand-50/40', 'bg-brand-50/30' => $isUnread])>
                    <span class="flex size-10 shrink-0 items-center justify-center rounded-xl {{ $toneClass }}">
                        <svg class="size-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"
                            stroke-linecap="round" stroke-linejoin="round">{!! $icon !!}</svg>
                    </span>
                    <div class="min-w-0 flex-1">
                        <p @class(['text-sm text-ink', 'font-bold' => $isUnread, 'font-medium' => ! $isUnread])>
                            {{ $data['title'] ?? 'Aviso' }}
                        </p>
                        <p class="mt-0.5 text-sm leading-relaxed text-muted">{{ $data['message'] ?? '' }}</p>
                        <p class="mt-1 text-xs text-muted">{{ $notification->created_at->diffForHumans() }}</p>
                    </div>
                    @if ($isUnread)
                        <span class="mt-2 size-2.5 shrink-0 rounded-full bg-brand-600" title="Sin leer"></span>
                    @endif
                </a>
            @empty
                <div class="zp-empty">
                    <p class="font-semibold text-ink">No tienes avisos todavía</p>
                    <p class="mt-1 text-sm text-muted">Aquí aparecerán los recordatorios de vencimiento y las novedades de tus pagos.</p>
                </div>
            @endforelse
        </section>

        <div class="mt-6">{{ $notifications->links() }}</div>
    </div>
</x-portal-shell>

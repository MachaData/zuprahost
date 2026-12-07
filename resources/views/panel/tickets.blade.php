<x-portal-shell :client="$client" active="tickets" title="Soporte">
    <div class="mx-auto max-w-5xl">
        <x-portal-flash/>

        <div class="flex flex-wrap items-end justify-between gap-4">
            <div>
                <p class="ys-eyebrow">Soporte</p>
                <h1 class="mt-2 text-2xl font-extrabold tracking-tight text-ink sm:text-3xl">¿En qué te ayudamos?</h1>
                <p class="mt-1 text-muted">Abre un ticket y conversa con el equipo. Te avisamos cuando haya respuesta.</p>
            </div>
            <a href="{{ route('panel.tickets.create') }}" class="ys-btn ys-btn--primary">
                <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"
                    stroke-linecap="round" stroke-linejoin="round"><path d="M12 5v14M5 12h14"/></svg>
                Nuevo ticket
            </a>
        </div>

        @if ($waitingCount > 0)
            <div class="mt-6 rounded-2xl border border-amber-200 bg-amber-50 px-5 py-4 text-sm font-medium text-amber-900">
                {{ $waitingCount === 1 ? 'Un ticket espera' : $waitingCount.' tickets esperan' }} tu respuesta.
            </div>
        @endif

        <div class="mt-6 flex flex-wrap gap-2">
            <a href="{{ route('panel.tickets') }}" @class(['zp-tab', 'zp-tab--active' => $tab === 'abiertos'])>
                Abiertos <span class="zp-count bg-slate-100 text-ink-soft">{{ $openCount }}</span>
            </a>
            <a href="{{ route('panel.tickets', ['estado' => 'cerrados']) }}" @class(['zp-tab', 'zp-tab--active' => $tab === 'cerrados'])>
                Resueltos y cerrados <span class="zp-count bg-slate-100 text-ink-soft">{{ $closedCount }}</span>
            </a>
        </div>

        <section class="ys-card mt-4 !p-0 overflow-hidden">
            @forelse ($tickets as $ticket)
                <a href="{{ route('panel.ticket', $ticket) }}"
                    class="flex flex-wrap items-center justify-between gap-3 border-b border-line px-6 py-4 transition last:border-0 hover:bg-brand-50/40">
                    <div class="min-w-0">
                        <p class="truncate font-semibold text-ink">{{ $ticket->subject }}</p>
                        <p class="mt-0.5 text-xs text-muted">
                            {{ $ticket->code }} · {{ \App\Http\Controllers\Portal\TicketController::CATEGORIES[$ticket->category] ?? ucfirst($ticket->category) }}
                            · {{ $ticket->replies_count }} {{ $ticket->replies_count === 1 ? 'mensaje' : 'mensajes' }}
                            · actualizado {{ $ticket->updated_at->diffForHumans() }}
                        </p>
                    </div>
                    <x-status-badge :status="$ticket->status" group="ticket"/>
                </a>
            @empty
                <div class="zp-empty">
                    <p class="font-semibold text-ink">
                        {{ $tab === 'cerrados' ? 'No tienes tickets cerrados' : 'No tienes tickets abiertos' }}
                    </p>
                    <p class="mt-1 text-sm text-muted">Si algo no funciona o tienes una duda, escríbenos.</p>
                    <a href="{{ route('panel.tickets.create') }}" class="ys-link mt-3 justify-center">Abrir un ticket →</a>
                </div>
            @endforelse
        </section>

        <div class="mt-6">{{ $tickets->links() }}</div>
    </div>
</x-portal-shell>

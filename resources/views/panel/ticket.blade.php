<x-portal-shell :client="$client" active="tickets" title="{{ $ticket->subject }}">
    <div class="mx-auto max-w-3xl">
        <a href="{{ route('panel.tickets') }}" class="ys-link mb-4">
            <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"
                stroke-linecap="round" stroke-linejoin="round"><path d="m15 18-6-6 6-6"/></svg>
            Volver a soporte
        </a>

        <x-portal-flash/>

        <div class="flex flex-wrap items-start justify-between gap-4">
            <div class="min-w-0">
                <p class="ys-eyebrow">{{ $ticket->code }} · {{ $category }}</p>
                <h1 class="mt-1 text-2xl font-extrabold tracking-tight text-ink">{{ $ticket->subject }}</h1>
                <p class="mt-1 text-sm text-muted">
                    Abierto el {{ $ticket->created_at->format('d/m/Y H:i') }}
                    · Urgencia {{ mb_strtolower(\App\Support\Status::label('priority', $ticket->priority)) }}
                </p>
            </div>
            <x-status-badge :status="$ticket->status" group="ticket" class="!px-4 !py-1.5 !text-sm"/>
        </div>

        {{-- Conversación --}}
        <div class="mt-6 space-y-4">
            @foreach ($ticket->replies as $reply)
                <article @class(['zp-message', 'zp-message--staff' => $reply->is_staff])>
                    <header class="flex flex-wrap items-center justify-between gap-2">
                        <p class="text-sm font-bold text-ink">
                            {{ $reply->is_staff ? 'Equipo de soporte' : 'Tú' }}
                            @if ($reply->is_staff && $reply->user)
                                <span class="font-normal text-muted">· {{ $reply->user->name }}</span>
                            @endif
                        </p>
                        <time class="text-xs text-muted" datetime="{{ $reply->created_at->toIso8601String() }}">
                            {{ $reply->created_at->format('d/m/Y H:i') }}
                        </time>
                    </header>

                    <div class="mt-2 whitespace-pre-line break-words text-sm leading-relaxed text-ink-soft">{{ $reply->message }}</div>

                    @if (! empty($reply->attachments))
                        <ul class="mt-3 flex flex-wrap gap-2">
                            @foreach ($reply->attachments as $i => $path)
                                <li>
                                    <a href="{{ route('panel.ticket.attachment', [$ticket, $reply->id, $i]) }}" class="ys-pill hover:bg-brand-50 hover:text-brand-700">
                                        <svg class="mr-1.5 size-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"
                                            stroke-linecap="round" stroke-linejoin="round"><path d="m21 12-8.5 8.5a5 5 0 0 1-7-7L14 5a3.5 3.5 0 0 1 5 5l-8.5 8.5a2 2 0 0 1-3-3L15 8"/></svg>
                                        Adjunto {{ $i + 1 }}
                                    </a>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </article>
            @endforeach
        </div>

        {{-- Responder --}}
        <section class="ys-card mt-6">
            <h2 class="font-bold text-ink">{{ $isClosed ? '¿Volvió a pasar? Respóndenos y lo reabrimos' : 'Responder' }}</h2>

            <form method="POST" action="{{ route('panel.ticket.reply', $ticket) }}" enctype="multipart/form-data" class="mt-4 space-y-4">
                @csrf

                <div>
                    <label for="message" class="sr-only">Tu mensaje</label>
                    <textarea id="message" name="message" class="zp-input" required maxlength="10000" rows="5"
                        placeholder="Escribe tu mensaje…">{{ old('message') }}</textarea>
                    @error('message') <p class="zp-error">{{ $message }}</p> @enderror
                </div>

                <div>
                    <label for="attachments" class="zp-label">Adjuntos <span class="font-normal text-muted">(opcional)</span></label>
                    <input id="attachments" name="attachments[]" type="file" multiple class="zp-input"
                        accept=".jpg,.jpeg,.png,.webp,.pdf,.txt,.zip,.doc,.docx,.xls,.xlsx">
                    @error('attachments.*') <p class="zp-error">{{ $message }}</p> @enderror
                </div>

                <div class="flex flex-wrap items-center justify-between gap-3">
                    <button type="submit" class="ys-btn ys-btn--primary">Enviar respuesta</button>
                </div>
            </form>

            @unless ($isClosed)
                <form method="POST" action="{{ route('panel.ticket.close', $ticket) }}" class="mt-4 border-t border-line pt-4">
                    @csrf
                    <button type="submit" class="ys-link text-muted hover:text-ink">Ya está resuelto: cerrar el ticket</button>
                </form>
            @endunless
        </section>
    </div>
</x-portal-shell>

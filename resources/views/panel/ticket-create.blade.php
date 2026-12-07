<x-portal-shell :client="$client" active="tickets" title="Nuevo ticket">
    <div class="mx-auto max-w-3xl">
        <a href="{{ route('panel.tickets') }}" class="ys-link mb-4">
            <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"
                stroke-linecap="round" stroke-linejoin="round"><path d="m15 18-6-6 6-6"/></svg>
            Volver a soporte
        </a>

        <h1 class="text-2xl font-extrabold tracking-tight text-ink sm:text-3xl">Nuevo ticket</h1>
        <p class="mt-1 text-muted">Cuéntanos qué pasa con el mayor detalle posible: así lo resolvemos en la primera respuesta.</p>

        <div class="mt-6">
            <x-portal-flash/>
        </div>

        <form method="POST" action="{{ route('panel.tickets.store') }}" enctype="multipart/form-data" class="ys-card grid gap-5 sm:grid-cols-2">
            @csrf

            <div class="sm:col-span-2">
                <label for="subject" class="zp-label">Asunto</label>
                <input id="subject" name="subject" class="zp-input" required maxlength="150"
                    value="{{ old('subject', $prefill['subject']) }}" placeholder="Mi correo no envía mensajes">
            </div>

            <div>
                <label for="category" class="zp-label">¿Sobre qué es?</label>
                <select id="category" name="category" class="zp-input" required>
                    @foreach ($categories as $value => $label)
                        <option value="{{ $value }}" @selected(old('category', $prefill['category']) === $value)>{{ $label }}</option>
                    @endforeach
                </select>
            </div>

            <div>
                <label for="priority" class="zp-label">Urgencia</label>
                <select id="priority" name="priority" class="zp-input" required>
                    @foreach ($priorities as $value => $label)
                        <option value="{{ $value }}" @selected(old('priority', 'media') === $value)>{{ $label }}</option>
                    @endforeach
                </select>
                <p class="zp-help">«Urgente» es para un sitio o un correo caído.</p>
            </div>

            <div class="sm:col-span-2">
                <label for="message" class="zp-label">Describe lo que necesitas</label>
                <textarea id="message" name="message" class="zp-input" required maxlength="10000" rows="7"
                    placeholder="Qué intentabas hacer, qué pasó y desde cuándo.">{{ old('message') }}</textarea>
                @if ($services->isNotEmpty())
                    <p class="zp-help">Tus servicios: {{ $services->implode(' · ') }}</p>
                @endif
            </div>

            <div class="sm:col-span-2">
                <label for="attachments" class="zp-label">Adjuntos <span class="font-normal text-muted">(opcional)</span></label>
                <input id="attachments" name="attachments[]" type="file" multiple class="zp-input"
                    accept=".jpg,.jpeg,.png,.webp,.pdf,.txt,.zip,.doc,.docx,.xls,.xlsx">
                <p class="zp-help">Capturas de pantalla o documentos. Hasta 5 archivos de 8 MB cada uno.</p>
            </div>

            <div class="flex flex-wrap gap-3 sm:col-span-2">
                <button type="submit" class="ys-btn ys-btn--primary">Enviar ticket</button>
                <a href="{{ route('panel.tickets') }}" class="ys-btn ys-btn--ghost">Cancelar</a>
            </div>
        </form>
    </div>
</x-portal-shell>

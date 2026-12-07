@php
    $documentTypes = [
        'dni' => 'DNI',
        'ruc' => 'RUC',
        'ce' => 'Carné de extranjería',
        'pasaporte' => 'Pasaporte',
        'otro' => 'Otro',
    ];
@endphp

<x-portal-shell :client="$client" active="account" title="Mi cuenta">
    <div class="mx-auto max-w-3xl">
        <p class="ys-eyebrow">Mi cuenta</p>
        <h1 class="mt-2 text-2xl font-extrabold tracking-tight text-ink sm:text-3xl">Tus datos</h1>
        <p class="mt-1 text-muted">Con estos datos te contactamos, emitimos tus comprobantes y proteges tu acceso.</p>

        <div class="mt-6">
            <x-portal-flash/>
        </div>

        {{-- Datos de contacto --}}
        <section class="ys-card" id="contacto">
            <h2 class="text-lg font-bold text-ink">Datos de contacto</h2>
            <p class="mt-1 text-sm text-muted">A quién y cómo te escribimos.</p>

            <div class="mt-4"><x-portal-flash bag="profile" :status="false"/></div>

            <form method="POST" action="{{ route('panel.account.profile') }}" class="mt-5 grid gap-4 sm:grid-cols-2">
                @csrf
                @method('PUT')

                <div class="sm:col-span-2">
                    <label for="name" class="zp-label">Nombre o razón social</label>
                    <input id="name" name="name" class="zp-input" required maxlength="255"
                        value="{{ old('name', $client->name) }}" autocomplete="name">
                </div>

                <div>
                    <label for="phone" class="zp-label">Teléfono</label>
                    <input id="phone" name="phone" class="zp-input" inputmode="tel" maxlength="30"
                        value="{{ old('phone', $client->phone) }}" autocomplete="tel">
                </div>

                <div>
                    <label for="whatsapp" class="zp-label">WhatsApp</label>
                    <input id="whatsapp" name="whatsapp" class="zp-input" inputmode="tel" maxlength="30"
                        value="{{ old('whatsapp', $client->whatsapp) }}" placeholder="987 654 321">
                    <p class="zp-help">Si lo dejas, también te avisamos por aquí.</p>
                </div>

                <div class="sm:col-span-2">
                    <label for="address" class="zp-label">Dirección</label>
                    <input id="address" name="address" class="zp-input" maxlength="255"
                        value="{{ old('address', $client->address) }}" autocomplete="street-address">
                </div>

                <div>
                    <label for="city" class="zp-label">Ciudad</label>
                    <input id="city" name="city" class="zp-input" maxlength="120"
                        value="{{ old('city', $client->city) }}" autocomplete="address-level2">
                </div>

                <div>
                    <label for="country" class="zp-label">País</label>
                    <input id="country" name="country" class="zp-input" required maxlength="120"
                        value="{{ old('country', $client->country) }}" autocomplete="country-name">
                </div>

                <div class="sm:col-span-2">
                    <label for="email" class="zp-label">Correo de acceso</label>
                    <input id="email" class="zp-input" value="{{ $user->email }}" disabled>
                    <p class="zp-help">Es el correo con el que entras. Para cambiarlo, escríbenos por soporte.</p>
                </div>

                <div class="sm:col-span-2">
                    <button type="submit" class="ys-btn ys-btn--primary">Guardar datos de contacto</button>
                </div>
            </form>
        </section>

        {{-- Datos de facturación --}}
        <section class="ys-card mt-6" id="facturacion">
            <h2 class="text-lg font-bold text-ink">Datos de facturación</h2>
            <p class="mt-1 text-sm text-muted">Con qué documento emitimos tus comprobantes.</p>

            <div class="mt-4"><x-portal-flash bag="billing" :status="false"/></div>

            <form method="POST" action="{{ route('panel.account.billing') }}" class="mt-5 grid gap-4 sm:grid-cols-2">
                @csrf
                @method('PUT')

                <label class="zp-choice sm:col-span-2">
                    <span>
                        <span class="block font-semibold text-ink">Quiero comprobante electrónico por mis pagos</span>
                        <span class="mt-0.5 block text-xs text-muted">Factura si tienes RUC; boleta con DNI. Se emite ante SUNAT.</span>
                    </span>
                    <input type="checkbox" name="wants_invoice" value="1" class="size-5 accent-[var(--color-brand-600)]"
                        @checked(old('wants_invoice', $client->wants_invoice))>
                </label>

                <div>
                    <label for="document_type" class="zp-label">Tipo de documento</label>
                    <select id="document_type" name="document_type" class="zp-input" required>
                        @foreach ($documentTypes as $value => $label)
                            <option value="{{ $value }}" @selected(old('document_type', $client->document_type) === $value)>{{ $label }}</option>
                        @endforeach
                    </select>
                </div>

                <div>
                    <label for="document_number" class="zp-label">Número de documento</label>
                    <input id="document_number" name="document_number" class="zp-input" inputmode="numeric" maxlength="20"
                        value="{{ old('document_number', $client->document_number) }}">
                    <p class="zp-help">RUC: 11 dígitos · DNI: 8 dígitos</p>
                </div>

                <div class="sm:col-span-2">
                    <button type="submit" class="ys-btn ys-btn--primary">Guardar datos de facturación</button>
                </div>
            </form>
        </section>

        {{-- Contraseña --}}
        <section class="ys-card mt-6" id="acceso">
            <h2 class="text-lg font-bold text-ink">Contraseña</h2>
            <p class="mt-1 text-sm text-muted">
                Mínimo 12 caracteres, con mayúsculas, minúsculas, números y un símbolo.
                @if ($user->password_changed_at)
                    Última vez que la cambiaste: {{ $user->password_changed_at->format('d/m/Y') }}.
                @endif
            </p>

            <div class="mt-4"><x-portal-flash bag="password" :status="false"/></div>

            <form method="POST" action="{{ route('panel.account.password') }}" class="mt-5 grid gap-4 sm:grid-cols-2">
                @csrf
                @method('PUT')

                <div class="sm:col-span-2">
                    <label for="current_password" class="zp-label">Contraseña actual</label>
                    <input id="current_password" name="current_password" type="password" class="zp-input" required autocomplete="current-password">
                </div>

                <div>
                    <label for="password" class="zp-label">Contraseña nueva</label>
                    <input id="password" name="password" type="password" class="zp-input" required autocomplete="new-password">
                </div>

                <div>
                    <label for="password_confirmation" class="zp-label">Repite la contraseña nueva</label>
                    <input id="password_confirmation" name="password_confirmation" type="password" class="zp-input" required autocomplete="new-password">
                </div>

                <div class="sm:col-span-2">
                    <button type="submit" class="ys-btn ys-btn--primary">Cambiar contraseña</button>
                </div>
            </form>
        </section>
    </div>
</x-portal-shell>

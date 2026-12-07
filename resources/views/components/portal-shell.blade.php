@props([
    'client' => null,
    'active' => 'panel',
])

@php
    $user = auth()->user();

    // Contadores de la barra lateral: lo que pide atención del cliente.
    $unread = $user ? $user->unreadNotifications()->count() : 0;
    $toPay = $client ? $client->invoices()->outstanding()->count() : 0;
    $waiting = $client ? $client->tickets()->where('status', 'esperando_cliente')->count() : 0;
    $hasLicenses = $client ? $client->licenses()->exists() : false;

    $nav = array_values(array_filter([
        ['key' => 'panel',    'label' => 'Inicio',        'url' => url('/panel'),              'icon' => '<path d="M3 10.5 12 3l9 7.5"/><path d="M5 9.5V21h14V9.5"/><path d="M9.5 21v-6h5v6"/>'],
        ['key' => 'services', 'label' => 'Mis servicios', 'url' => url('/panel/servicios'),    'icon' => '<rect x="3" y="4" width="18" height="8" rx="2"/><rect x="3" y="14" width="18" height="6" rx="2"/><path d="M7 8h.01M7 17h.01"/>'],
        ['key' => 'domains',  'label' => 'Dominios',      'url' => url('/panel/dominios'),     'icon' => '<circle cx="12" cy="12" r="9"/><path d="M3 12h18"/><path d="M12 3a15 15 0 0 1 0 18a15 15 0 0 1 0-18z"/>'],
        ['key' => 'renewals', 'label' => 'Renovaciones',  'url' => url('/panel/renovaciones'), 'icon' => '<path d="M21 12a9 9 0 1 1-3-6.7"/><path d="M21 4v5h-5"/>'],
        ['key' => 'payments', 'label' => 'Pagos y facturas', 'url' => url('/panel/pagos'),     'icon' => '<rect x="3" y="6" width="18" height="12" rx="2"/><path d="M3 10h18"/><path d="M7 15h4"/>', 'count' => $toPay, 'tone' => 'amber'],
        $hasLicenses
            ? ['key' => 'licenses', 'label' => 'Licencias', 'url' => url('/panel/licencias'), 'icon' => '<circle cx="8" cy="15" r="4"/><path d="m10.8 12.2 8.2-8.2"/><path d="m17 6 2 2M15 8l2 2"/>']
            : null,
        ['key' => 'tickets',  'label' => 'Soporte',       'url' => url('/panel/soporte'),      'icon' => '<path d="M21 12a8 8 0 0 1-11.6 7.1L4 20l1-4.6A8 8 0 1 1 21 12z"/><path d="M9 11h6M9 14h3"/>', 'count' => $waiting, 'tone' => 'brand'],
        ['key' => 'notices',  'label' => 'Avisos',        'url' => url('/panel/avisos'),       'icon' => '<path d="M18 8a6 6 0 1 0-12 0c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.7 21a2 2 0 0 1-3.4 0"/>', 'count' => $unread, 'tone' => 'brand'],
        ['key' => 'account',  'label' => 'Mi cuenta',     'url' => url('/panel/cuenta'),       'icon' => '<circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/>'],
    ]));

    $brandName = \App\Support\Branding::name();
    $brandLogo = \App\Support\Branding::logoUrl();
    $brandFavicon = \App\Support\Branding::faviconUrl();
    $brandColor = \App\Support\Branding::color();
@endphp

<!DOCTYPE html>
<html lang="es" class="h-full">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title ?? 'Mi panel' }} · {{ $brandName }}</title>
    @if ($brandFavicon)
        <link rel="icon" href="{{ $brandFavicon }}">
    @endif
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    @vite('resources/css/app.css')
    {{-- El color de marca se define en Configuración y pisa el valor del tema. --}}
    <style>:root { --color-brand-600: {{ $brandColor }}; }</style>
</head>
<body class="min-h-full">
    <div class="flex min-h-screen">
        {{-- Barra lateral (escritorio) --}}
        <aside class="hidden w-64 shrink-0 flex-col border-r border-line bg-white px-4 py-5 lg:flex">
            <a href="{{ url('/panel') }}" class="flex items-center gap-2 px-2">
                @if ($brandLogo)
                    <img src="{{ $brandLogo }}" alt="{{ $brandName }}" class="h-9 w-auto max-w-[11rem] object-contain">
                @else
                    <span class="flex size-9 items-center justify-center rounded-xl bg-brand-600 text-sm font-extrabold text-white">{{ \App\Support\Branding::initials() }}</span>
                    <span class="text-lg font-extrabold tracking-tight text-ink">{{ $brandName }}</span>
                @endif
            </a>

            {{-- Cuenta --}}
            <a href="{{ url('/panel/cuenta') }}" class="mt-6 block rounded-xl border border-line bg-canvas px-3 py-2.5 transition hover:border-brand-200">
                <p class="text-[11px] uppercase tracking-wide text-muted">Cuenta</p>
                <p class="truncate text-sm font-semibold text-ink">{{ $client?->name ?? 'Mi cuenta' }}</p>
            </a>

            <nav class="mt-6 flex flex-1 flex-col gap-1" aria-label="Secciones del portal">
                @foreach ($nav as $item)
                    <a href="{{ $item['url'] }}" @class(['zp-nav', 'zp-nav--active' => $active === $item['key']])
                        @if ($active === $item['key']) aria-current="page" @endif>
                        <svg class="size-5 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"
                            stroke-linecap="round" stroke-linejoin="round">{!! $item['icon'] !!}</svg>
                        <span class="flex-1">{{ $item['label'] }}</span>
                        @if (! empty($item['count']))
                            <span @class([
                                'zp-count',
                                'bg-amber-100 text-amber-800' => ($item['tone'] ?? '') === 'amber',
                                'bg-brand-600 text-white' => ($item['tone'] ?? '') === 'brand',
                            ])>{{ $item['count'] }}</span>
                        @endif
                    </a>
                @endforeach
            </nav>

            <form method="POST" action="{{ url('/client/logout') }}" class="mt-4">
                @csrf
                <button type="submit" class="zp-nav w-full text-left text-muted hover:bg-red-50 hover:text-red-600">
                    <svg class="size-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"
                        stroke-linecap="round" stroke-linejoin="round">
                        <path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><path d="m16 17 5-5-5-5"/><path d="M21 12H9"/>
                    </svg>
                    Cerrar sesión
                </button>
            </form>
        </aside>

        {{-- Contenido --}}
        <div class="flex min-w-0 flex-1 flex-col">
            <header class="flex h-16 items-center justify-between gap-3 border-b border-line bg-white px-4 sm:px-6">
                {{-- Menú del teléfono: <details> nativo, sin JavaScript --}}
                <details class="zp-mobile-menu lg:hidden">
                    <summary class="ys-btn-round list-none" aria-label="Abrir menú">
                        <svg class="size-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"
                            stroke-linecap="round"><path d="M4 7h16M4 12h16M4 17h16"/></svg>
                    </summary>
                    <div class="zp-mobile-menu__panel">
                        <p class="truncate px-3 pb-2 text-sm font-semibold text-ink">{{ $client?->name }}</p>
                        <nav class="flex flex-col gap-1" aria-label="Secciones del portal">
                            @foreach ($nav as $item)
                                <a href="{{ $item['url'] }}" @class(['zp-nav', 'zp-nav--active' => $active === $item['key']])>
                                    <svg class="size-5 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"
                                        stroke-linecap="round" stroke-linejoin="round">{!! $item['icon'] !!}</svg>
                                    <span class="flex-1">{{ $item['label'] }}</span>
                                    @if (! empty($item['count']))
                                        <span class="zp-count bg-brand-600 text-white">{{ $item['count'] }}</span>
                                    @endif
                                </a>
                            @endforeach
                        </nav>
                        <form method="POST" action="{{ url('/client/logout') }}" class="mt-2 border-t border-line pt-2">
                            @csrf
                            <button type="submit" class="zp-nav w-full text-left text-muted">Cerrar sesión</button>
                        </form>
                    </div>
                </details>

                <a href="{{ url('/panel') }}" class="flex min-w-0 items-center gap-2 lg:hidden">
                    @if ($brandLogo)
                        <img src="{{ $brandLogo }}" alt="{{ $brandName }}" class="h-8 w-auto max-w-[9rem] object-contain">
                    @else
                        <span class="truncate font-extrabold text-ink">{{ $brandName }}</span>
                    @endif
                </a>

                <p class="hidden truncate text-sm text-muted lg:block">{{ $user?->email }}</p>

                <div class="flex shrink-0 items-center gap-2">
                    <a href="{{ url('/panel/avisos') }}" class="ys-btn-round relative" aria-label="Avisos{{ $unread ? " ({$unread} sin leer)" : '' }}">
                        <svg class="size-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"
                            stroke-linecap="round" stroke-linejoin="round"><path d="M18 8a6 6 0 1 0-12 0c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.7 21a2 2 0 0 1-3.4 0"/></svg>
                        @if ($unread)
                            <span class="absolute -right-1 -top-1 flex min-w-5 items-center justify-center rounded-full bg-red-500 px-1 text-[11px] font-bold leading-5 text-white">{{ $unread > 9 ? '9+' : $unread }}</span>
                        @endif
                    </a>
                    <a href="{{ url('/contratar') }}" class="ys-btn ys-btn--primary !px-4 !py-2.5">
                        <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"
                            stroke-linecap="round" stroke-linejoin="round"><path d="M12 5v14M5 12h14"/></svg>
                        <span class="hidden sm:inline">Contratar servicio</span>
                        <span class="sm:hidden">Contratar</span>
                    </a>
                </div>
            </header>

            <main class="flex-1 bg-canvas px-4 py-8 sm:px-6">
                {{ $slot }}
            </main>
        </div>
    </div>
</body>
</html>

<?php

namespace App\Providers\Filament;

use App\Support\Branding;
use App\Support\MailDelivery;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\View\PanelsRenderHook;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;

/**
 * Puerta de entrada del cliente.
 *
 * Este panel solo resuelve el acceso: iniciar sesión, cerrar sesión y
 * recuperar la contraseña. Todo lo que el cliente hace después vive en
 * /panel/*, con un único diseño. Antes sus pantallas estaban repartidas
 * entre los dos sitios y algunas existían dos veces.
 */
class ClientPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->id('client')
            ->path('client')
            ->login()
            // «¿Olvidaste tu contraseña?» solo si hay correo saliente de
            // verdad; si no, el cliente esperaría un mensaje que nunca sale.
            // Sin correo configurado, quien restablece es el administrador
            // desde la ficha del cliente.
            ->when(
                MailDelivery::isConfigured(),
                fn (Panel $panel): Panel => $panel->passwordReset(),
            )
            ->brandName(fn (): string => Branding::name().' · Clientes')
            ->brandLogo(fn (): ?string => Branding::logoUrl())
            ->brandLogoHeight('2rem')
            ->favicon(fn (): ?string => Branding::faviconUrl())
            ->colors([
                // Color de marca configurable; por defecto el azul del portal
                // (--color-brand-600 en resources/css/app.css).
                'primary' => Color::hex(Branding::color()),
            ])
            ->font('Inter')
            // El portal solo tiene versión clara: la pantalla de acceso no
            // debe salir negra por la preferencia del sistema.
            ->darkMode(false)
            ->renderHook(
                PanelsRenderHook::HEAD_END,
                fn (): string => view('filament.client.theme')->render(),
            )
            ->discoverPages(in: app_path('Filament/Client/Pages'), for: 'App\\Filament\\Client\\Pages')
            ->pages([
                // Redirige a /panel: es donde aterriza quien acaba de entrar.
                \App\Filament\Client\Pages\Dashboard::class,
            ])
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                VerifyCsrfToken::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([
                Authenticate::class,
            ]);
    }
}

<?php

use App\Http\Controllers\PanelController;
use App\Http\Controllers\Portal\AccountController;
use App\Http\Controllers\Portal\NotificationController;
use App\Http\Controllers\Portal\OrderController;
use App\Http\Controllers\Portal\PaymentController;
use App\Http\Controllers\Portal\RenewalController;
use App\Http\Controllers\Portal\TicketController;
use App\Http\Controllers\SiteController;
use Illuminate\Support\Facades\Route;

// Sitio público: los planes y los precios salen del catálogo real, así que
// una tarifa que se cambia en el panel se ve aquí sin tocar código.
Route::get('/', [SiteController::class, 'home'])->name('site.home');

// Catálogo para contratar. Lo ve cualquiera; para confirmar un pedido hay
// que entrar como cliente.
Route::get('/contratar', [OrderController::class, 'index'])->name('order.create');
Route::redirect('/constructor', '/contratar');

/*
|--------------------------------------------------------------------------
| Portal del cliente
|--------------------------------------------------------------------------
| Todas las pantallas del cliente viven aquí, con un solo diseño. El panel
| de Filament en /client queda únicamente para iniciar sesión y recuperar la
| contraseña.
|
| `auth.session` cierra la sesión cuando la contraseña cambia en otro sitio:
| así «Restablecer contraseña» desde administración expulsa de verdad a
| quien estuviera dentro.
*/
Route::middleware(['auth', 'auth.session'])->group(function () {
    Route::get('/panel', [PanelController::class, 'index'])->name('panel');

    // Servicios
    Route::get('/panel/servicios', [PanelController::class, 'services'])->name('panel.services');
    Route::get('/panel/servicios/{service}', [PanelController::class, 'service'])->name('panel.service');
    Route::post('/panel/servicios/{service}/renovar', [RenewalController::class, 'service'])->name('panel.service.renew');

    // Dominios
    Route::get('/panel/dominios', [PanelController::class, 'domains'])->name('panel.domains');
    Route::post('/panel/dominios/{domain}/renovar', [RenewalController::class, 'domain'])->name('panel.domain.renew');

    Route::get('/panel/renovaciones', [PanelController::class, 'renewals'])->name('panel.renewals');
    Route::get('/panel/licencias', [PanelController::class, 'licenses'])->name('panel.licenses');

    // Pagos y facturas
    Route::get('/panel/pagos', [PanelController::class, 'payments'])->name('panel.payments');
    Route::get('/panel/pagos/{invoice}', [PanelController::class, 'payment'])->name('panel.payment');
    Route::post('/panel/pagos/{invoice}/pago', [PaymentController::class, 'store'])
        ->middleware('throttle:10,1')
        ->name('panel.payment.store');
    Route::get('/panel/pagos/{invoice}/recibo', [PanelController::class, 'receipt'])->name('panel.receipt');
    Route::get('/panel/pagos/{invoice}/comprobante', [PanelController::class, 'invoiceDocument'])->name('panel.invoice.document');
    Route::post('/panel/pagos/{invoice}/factura', [PanelController::class, 'requestInvoice'])->name('panel.invoice.request');

    // Soporte
    Route::get('/panel/soporte', [TicketController::class, 'index'])->name('panel.tickets');
    Route::get('/panel/soporte/nuevo', [TicketController::class, 'create'])->name('panel.tickets.create');
    Route::post('/panel/soporte', [TicketController::class, 'store'])
        ->middleware('throttle:10,1')
        ->name('panel.tickets.store');
    Route::get('/panel/soporte/{ticket}', [TicketController::class, 'show'])->whereNumber('ticket')->name('panel.ticket');
    Route::post('/panel/soporte/{ticket}/responder', [TicketController::class, 'reply'])
        ->middleware('throttle:20,1')
        ->name('panel.ticket.reply');
    Route::post('/panel/soporte/{ticket}/cerrar', [TicketController::class, 'close'])->name('panel.ticket.close');
    Route::get('/panel/soporte/{ticket}/adjunto/{reply}/{index}', [TicketController::class, 'attachment'])
        ->whereNumber(['reply', 'index'])
        ->name('panel.ticket.attachment');

    // Avisos
    Route::get('/panel/avisos', [NotificationController::class, 'index'])->name('panel.notifications');
    Route::post('/panel/avisos/leidos', [NotificationController::class, 'readAll'])->name('panel.notifications.read');
    Route::get('/panel/avisos/{notification}', [NotificationController::class, 'open'])->name('panel.notifications.open');

    // Mi cuenta
    Route::get('/panel/cuenta', [AccountController::class, 'edit'])->name('panel.account');
    Route::put('/panel/cuenta/contacto', [AccountController::class, 'updateProfile'])->name('panel.account.profile');
    Route::put('/panel/cuenta/facturacion', [AccountController::class, 'updateBilling'])->name('panel.account.billing');
    Route::put('/panel/cuenta/acceso', [AccountController::class, 'updatePassword'])
        ->middleware('throttle:6,1')
        ->name('panel.account.password');

    // Contratar
    Route::get('/contratar/{product}', [OrderController::class, 'show'])->whereNumber('product')->name('order.show');
    Route::post('/contratar/{product}', [OrderController::class, 'store'])
        ->whereNumber('product')
        ->middleware('throttle:6,1')
        ->name('order.store');

    // Direcciones anteriores: las pantallas del cliente estaban repartidas
    // entre /panel y el panel de Filament. Se conservan como redirecciones
    // para que ningún enlace guardado o enviado por correo se rompa.
    Route::redirect('/panel/facturas', '/panel/pagos');
    Route::redirect('/client/services', '/panel/servicios');
    Route::redirect('/client/domains', '/panel/dominios');
    Route::redirect('/client/invoices', '/panel/pagos');
    Route::redirect('/client/licenses', '/panel/licencias');
    Route::redirect('/client/tickets', '/panel/soporte');
    Route::redirect('/client/tickets/create', '/panel/soporte/nuevo');
    Route::redirect('/client/billing-profile', '/panel/cuenta');
    Route::redirect('/client/profile', '/panel/cuenta');
});

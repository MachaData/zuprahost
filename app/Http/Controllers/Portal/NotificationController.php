<?php

namespace App\Http\Controllers\Portal;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Centro de avisos: lo que el sistema le fue diciendo al cliente
 * (vencimientos, facturas nuevas, pagos validados, respuestas de soporte).
 */
class NotificationController extends PortalController
{
    public function index(Request $request): View
    {
        $client = $this->client($request);
        $user = $request->user();

        $notifications = $user->notifications()->paginate(20);
        $unread = $user->unreadNotifications()->count();

        return view('panel.notifications', [
            'client' => $client,
            'notifications' => $notifications,
            'unread' => $unread,
        ]);
    }

    /**
     * Abre un aviso: lo marca como leído y lleva a lo que anuncia.
     */
    public function open(Request $request, string $notification): RedirectResponse
    {
        $this->client($request);

        $notification = $request->user()->notifications()->findOrFail($notification);
        $notification->markAsRead();

        $url = $notification->data['url'] ?? null;

        // Solo rutas propias del portal: el destino viene de la base de datos
        // y no debe poder sacar al cliente a otro sitio.
        return redirect(is_string($url) && str_starts_with($url, '/panel') ? $url : '/panel/avisos');
    }

    public function readAll(Request $request): RedirectResponse
    {
        $this->client($request);

        $request->user()->unreadNotifications->markAsRead();

        return back()->with('status', 'Todos los avisos quedaron como leídos.');
    }
}

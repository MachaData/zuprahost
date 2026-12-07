<?php

namespace App\Http\Controllers\Portal;

use App\Http\Controllers\Controller;
use App\Models\Client;
use Illuminate\Http\Request;

/**
 * Base de las pantallas del portal del cliente.
 */
abstract class PortalController extends Controller
{
    /**
     * Cliente autenticado. Sin perfil de cliente no hay portal que mostrar:
     * una cuenta del equipo que entra aquí recibe un 403, no datos ajenos.
     */
    protected function client(Request $request): Client
    {
        $client = $request->user()?->client;

        abort_unless($client, 403, 'Tu usuario no tiene un perfil de cliente.');

        return $client;
    }
}

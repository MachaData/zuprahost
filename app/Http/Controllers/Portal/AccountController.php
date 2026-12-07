<?php

namespace App\Http\Controllers\Portal;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\View\View;

/**
 * Mi cuenta: datos de contacto, datos de facturación y contraseña, en una
 * sola pantalla del portal.
 */
class AccountController extends PortalController
{
    public function edit(Request $request): View
    {
        return view('panel.account', [
            'client' => $this->client($request),
            'user' => $request->user(),
        ]);
    }

    public function updateProfile(Request $request): RedirectResponse
    {
        $client = $this->client($request);

        $data = $request->validateWithBag('profile', [
            'name' => ['required', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:30'],
            'whatsapp' => ['nullable', 'string', 'max:30'],
            'address' => ['nullable', 'string', 'max:255'],
            'city' => ['nullable', 'string', 'max:120'],
            'country' => ['required', 'string', 'max:120'],
        ]);

        $client->update($data);

        // El nombre de la cuenta sigue al del cliente: es el que saluda el portal.
        $request->user()->update(['name' => $data['name']]);

        return redirect()->route('panel.account')->with('status', 'Tus datos de contacto quedaron actualizados.');
    }

    public function updateBilling(Request $request): RedirectResponse
    {
        $client = $this->client($request);

        $wantsInvoice = $request->boolean('wants_invoice');

        $data = $request->validateWithBag('billing', [
            'document_type' => ['required', Rule::in(['dni', 'ruc', 'ce', 'pasaporte', 'otro'])],
            'document_number' => [
                // Sin comprobante electrónico el documento es opcional.
                $wantsInvoice ? 'required' : 'nullable', 'string', 'max:20',
                Rule::when($request->input('document_type') === 'ruc', ['digits:11']),
                Rule::when($request->input('document_type') === 'dni', ['digits:8']),
            ],
        ], [
            'document_number.digits' => 'El número de documento debe tener :digits dígitos.',
            'document_number.required' => 'Para emitir tu comprobante necesitamos el número de documento.',
        ]);

        $client->update($data + ['wants_invoice' => $wantsInvoice]);

        return redirect()->route('panel.account')->with('status', 'Tus datos de facturación quedaron actualizados.');
    }

    public function updatePassword(Request $request): RedirectResponse
    {
        $this->client($request);

        $data = $request->validateWithBag('password', [
            'current_password' => ['required', 'current_password'],
            'password' => ['required', 'confirmed', 'different:current_password', Password::defaults()],
        ], [
            'password.different' => 'La contraseña nueva debe ser distinta de la actual.',
        ]);

        $request->user()->update([
            'password' => Hash::make($data['password']),
            'password_changed_at' => now(),
        ]);

        // La sesión actual sigue válida; el resto se cierra al cambiar el hash.
        $request->session()->put('password_hash_'.auth()->getDefaultDriver(), $request->user()->getAuthPassword());

        return redirect()->route('panel.account')->with('status', 'Tu contraseña fue cambiada.');
    }
}

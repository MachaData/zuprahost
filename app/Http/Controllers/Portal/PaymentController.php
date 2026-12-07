<?php

namespace App\Http\Controllers\Portal;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * El cliente informa un pago subiendo su comprobante.
 *
 * Vive en la misma página de la factura. Antes el botón llevaba a otra
 * pantalla, con otro diseño, donde había que volver a buscar la factura.
 */
class PaymentController extends PortalController
{
    public function store(Request $request, int $invoice): RedirectResponse
    {
        $client = $this->client($request);
        $invoice = $client->invoices()->findOrFail($invoice);

        abort_if($invoice->status === 'anulado' || $invoice->balance() <= 0, 403, 'Esta factura no tiene saldo por pagar.');

        $methods = $client->availablePaymentMethods()->pluck('code')->all();

        $data = $request->validate([
            'amount' => ['required', 'numeric', 'min:0.01', 'max:999999'],
            'method' => ['required', Rule::in($methods)],
            'paid_at' => ['required', 'date', 'before_or_equal:today'],
            'operation_code' => ['nullable', 'string', 'max:60'],
            'receipt' => ['required', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:5120'],
        ], [
            'receipt.max' => 'El comprobante no debe pesar más de 5 MB.',
            'receipt.mimes' => 'El comprobante debe ser una imagen (JPG, PNG) o un PDF.',
            'paid_at.before_or_equal' => 'La fecha de pago no puede ser futura.',
        ]);

        // El mismo número de operación para la misma factura es, casi
        // siempre, un doble clic o un reenvío por impaciencia.
        if (filled($data['operation_code'] ?? null)
            && $invoice->payments()
                ->where('operation_code', $data['operation_code'])
                ->whereIn('status', ['pendiente', 'aprobado'])
                ->exists()) {
            return back()
                ->withErrors(['operation_code' => 'Ya recibimos un comprobante con ese código de operación para esta factura.'])
                ->withInput()
                ->with('open', 'pago');
        }

        $invoice->payments()->create([
            'client_id' => $client->id,
            'amount' => $data['amount'],
            'method' => $data['method'],
            'paid_at' => $data['paid_at'],
            'operation_code' => $data['operation_code'] ?? null,
            'receipt_path' => $request->file('receipt')->store('receipts', 'public'),
            'status' => 'pendiente',
        ]);

        return redirect()
            ->route('panel.payment', $invoice)
            ->with('status', 'Recibimos tu comprobante. Lo validamos en menos de 24 horas y te avisamos.');
    }
}

<?php

namespace App\Http\Controllers\Portal;

use App\Models\Ticket;
use App\Support\Status;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Soporte: el cliente abre tickets, conversa y los cierra, con el mismo
 * diseño que el resto de su portal.
 */
class TicketController extends PortalController
{
    public const CATEGORIES = [
        'hosting' => 'Hosting',
        'dominio' => 'Dominio',
        'correo' => 'Correo corporativo',
        'facturacion' => 'Pagos y facturación',
        'wordpress' => 'WordPress',
        'seo' => 'SEO',
        'licencias' => 'Licencias',
        'soporte' => 'Soporte técnico',
        'otro' => 'Otro',
    ];

    protected const ATTACHMENT_RULES = ['file', 'mimes:jpg,jpeg,png,webp,pdf,txt,zip,doc,docx,xls,xlsx', 'max:8192'];

    public function index(Request $request): View
    {
        $client = $this->client($request);

        $tab = $request->query('estado') === 'cerrados' ? 'cerrados' : 'abiertos';
        $closed = ['resuelto', 'cerrado'];

        return view('panel.tickets', [
            'client' => $client,
            'tab' => $tab,
            'tickets' => $client->tickets()
                ->when($tab === 'cerrados', fn ($q) => $q->whereIn('status', $closed), fn ($q) => $q->whereNotIn('status', $closed))
                ->withCount('replies')
                ->latest('updated_at')
                ->paginate(15)
                ->appends(['estado' => $tab]),
            'openCount' => $client->tickets()->whereNotIn('status', $closed)->count(),
            'closedCount' => $client->tickets()->whereIn('status', $closed)->count(),
            'waitingCount' => $client->tickets()->where('status', 'esperando_cliente')->count(),
        ]);
    }

    public function create(Request $request): View
    {
        $client = $this->client($request);

        return view('panel.ticket-create', [
            'client' => $client,
            'categories' => self::CATEGORIES,
            'priorities' => Status::options('priority'),
            'services' => $client->services()->whereNotIn('status', ['cancelado'])->orderBy('name')->pluck('name'),
            // Se puede llegar con el asunto ya puesto, por ejemplo desde el
            // detalle de un servicio.
            'prefill' => [
                'subject' => (string) $request->query('asunto', ''),
                'category' => array_key_exists($request->query('categoria'), self::CATEGORIES) ? $request->query('categoria') : 'soporte',
            ],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $client = $this->client($request);

        $data = $request->validate([
            'subject' => ['required', 'string', 'max:150'],
            'category' => ['required', Rule::in(array_keys(self::CATEGORIES))],
            'priority' => ['required', Rule::in(array_keys(Status::options('priority')))],
            'message' => ['required', 'string', 'max:10000'],
            'attachments' => ['nullable', 'array', 'max:5'],
            'attachments.*' => self::ATTACHMENT_RULES,
        ]);

        $ticket = $client->tickets()->create([
            'user_id' => $request->user()->id,
            'code' => Ticket::generateCode(),
            'subject' => $data['subject'],
            'category' => $data['category'],
            'priority' => $data['priority'],
            'status' => 'abierto',
        ]);

        $ticket->replies()->create([
            'user_id' => $request->user()->id,
            'message' => $data['message'],
            'attachments' => $this->storeAttachments($request),
            'is_staff' => false,
        ]);

        return redirect()
            ->route('panel.ticket', $ticket)
            ->with('status', "Ticket {$ticket->code} creado. Te responderemos aquí y te avisaremos por correo.");
    }

    public function show(Request $request, int $ticket): View
    {
        $client = $this->client($request);

        $ticket = $client->tickets()
            ->with(['replies' => fn ($q) => $q->oldest('id'), 'replies.user'])
            ->findOrFail($ticket);

        return view('panel.ticket', [
            'client' => $client,
            'ticket' => $ticket,
            'category' => self::CATEGORIES[$ticket->category] ?? ucfirst($ticket->category),
            'isClosed' => in_array($ticket->status, ['resuelto', 'cerrado'], true),
        ]);
    }

    public function reply(Request $request, int $ticket): RedirectResponse
    {
        $client = $this->client($request);
        $ticket = $client->tickets()->findOrFail($ticket);

        $data = $request->validate([
            'message' => ['required', 'string', 'max:10000'],
            'attachments' => ['nullable', 'array', 'max:5'],
            'attachments.*' => self::ATTACHMENT_RULES,
        ]);

        $ticket->replies()->create([
            'user_id' => $request->user()->id,
            'message' => $data['message'],
            'attachments' => $this->storeAttachments($request),
            'is_staff' => false,
        ]);

        // Responder devuelve el ticket a la bandeja del equipo, también si
        // estaba resuelto: el cliente tiene algo más que decir.
        $ticket->update(['status' => 'abierto']);

        return redirect()->route('panel.ticket', $ticket)->with('status', 'Respuesta enviada.');
    }

    public function close(Request $request, int $ticket): RedirectResponse
    {
        $client = $this->client($request);
        $ticket = $client->tickets()->findOrFail($ticket);

        $ticket->update(['status' => 'cerrado']);

        return redirect()->route('panel.tickets')->with('status', "Ticket {$ticket->code} cerrado. Si vuelve a pasar, respóndelo y se reabre.");
    }

    /**
     * Descarga de un adjunto. Pasa por aquí —y no por la URL pública del
     * archivo— para comprobar que el ticket es de quien lo pide.
     */
    public function attachment(Request $request, int $ticket, int $reply, int $index): StreamedResponse
    {
        $client = $this->client($request);
        $ticket = $client->tickets()->findOrFail($ticket);
        $reply = $ticket->replies()->findOrFail($reply);

        $path = $reply->attachments[$index] ?? null;

        abort_unless($path && Storage::disk('public')->exists($path), 404);

        return Storage::disk('public')->download($path);
    }

    /**
     * @return array<int, string>|null
     */
    protected function storeAttachments(Request $request): ?array
    {
        $paths = collect($request->file('attachments', []))
            ->map(fn ($file) => $file->store('ticket-attachments', 'public'))
            ->all();

        return $paths ?: null;
    }
}

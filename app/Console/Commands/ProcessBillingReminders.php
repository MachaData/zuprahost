<?php

namespace App\Console\Commands;

use App\Models\Client;
use App\Models\Domain;
use App\Models\Invoice;
use App\Models\ReminderLog;
use App\Models\Service;
use App\Notifications\ExpiryReminderNotification;
use App\Support\BillingSettings;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;

/**
 * Tarea diaria: pone al día los estados (facturas vencidas, servicios y
 * dominios caducados, clientes deudores) y envía los avisos de vencimiento.
 *
 * Cuándo se avisa y por dónde se decide en Configuración → Cobranza y avisos.
 */
class ProcessBillingReminders extends Command
{
    protected $signature = 'app:process-billing-reminders
                            {--dry-run : Muestra qué avisos saldrían sin enviar nada}';

    protected $description = 'Marca vencimientos y envía recordatorios de servicios, dominios y facturas.';

    protected int $sent = 0;

    public function handle(): int
    {
        if (! $this->option('dry-run')) {
            $this->markOverdueInvoices();
            $this->markExpiredServices();
            $this->markDomainStatuses();
            $this->syncDebtors();
        }

        if (! BillingSettings::remindersEnabled()) {
            $this->info('Estados actualizados. Los recordatorios están desactivados en Configuración.');

            return self::SUCCESS;
        }

        $this->sendReminders();

        $this->info($this->option('dry-run')
            ? "Simulación: saldrían {$this->sent} avisos."
            : "Estados actualizados y {$this->sent} avisos enviados.");

        return self::SUCCESS;
    }

    protected function markOverdueInvoices(): void
    {
        Invoice::whereIn('status', ['pendiente', 'parcial'])
            ->whereDate('due_at', '<', today())
            ->update(['status' => 'vencido']);
    }

    protected function markExpiredServices(): void
    {
        Service::where('status', 'activo')
            ->whereDate('ends_at', '<', today())
            ->update(['status' => 'vencido']);
    }

    protected function markDomainStatuses(): void
    {
        Domain::whereIn('status', ['activo', 'por_vencer'])
            ->whereDate('expires_at', '<', today())
            ->update(['status' => 'vencido']);

        Domain::where('status', 'activo')
            ->whereDate('expires_at', '>=', today())
            ->whereDate('expires_at', '<=', today()->addDays(30))
            ->update(['status' => 'por_vencer']);

        // Un dominio renovado vuelve a "activo": antes se quedaba para siempre
        // en "por vencer" aunque le faltara un año.
        Domain::where('status', 'por_vencer')
            ->whereDate('expires_at', '>', today()->addDays(30))
            ->update(['status' => 'activo']);
    }

    /**
     * Se corre después de marcar las facturas vencidas: un cliente pasa a
     * deudor el mismo día en que su factura vence, sin tocar nada a mano.
     */
    protected function syncDebtors(): void
    {
        Client::whereIn('status', ['activo', 'deudor'])
            ->each(fn (Client $client) => $client->syncDebtorStatus());
    }

    protected function sendReminders(): void
    {
        foreach (BillingSettings::offsets() as $offset) {
            $target = today()->addDays($offset);

            // Solo lo que sigue vivo: avisar del vencimiento de un servicio
            // cancelado o que aún no se entregó solo confunde.
            Service::with('client.user')
                ->whereIn('status', ['activo', 'vencido', 'suspendido'])
                ->whereDate('ends_at', $target)
                ->get()
                ->each(fn (Service $service) => $this->remind(
                    $service, 'servicio', $service->name, $service->ends_at, $offset,
                    '/panel/servicios/'.$service->id,
                    $service->auto_renew ? null : 'Pídenos la renovación desde tu panel.',
                ));

            Domain::with('client.user')
                ->whereIn('status', ['activo', 'por_vencer', 'vencido'])
                ->whereDate('expires_at', $target)
                ->get()
                ->each(fn (Domain $domain) => $this->remind(
                    $domain, 'dominio', $domain->name, $domain->expires_at, $offset,
                    '/panel/dominios',
                    // El que renueva el cliente por su cuenta no se le cobra:
                    // se le recuerda que lo haga con su proveedor.
                    $domain->renewal_managed ? null : 'Lo renuevas tú con tu proveedor'.($domain->provider ? " ({$domain->provider})" : '').'.',
                ));

            Invoice::with('client.user')
                ->outstanding()
                ->whereDate('due_at', $target)
                ->get()
                ->filter(fn (Invoice $invoice) => $invoice->balance() > 0)
                ->each(fn (Invoice $invoice) => $this->remind(
                    $invoice, 'factura', $invoice->code, $invoice->due_at, $offset,
                    '/panel/pagos/'.$invoice->id,
                    'Saldo: S/ '.number_format($invoice->balance(), 2).'.',
                ));
        }
    }

    /**
     * Envía un aviso una sola vez por concepto, vencimiento y momento.
     */
    protected function remind(Model $subject, string $kind, string $name, $dueDate, int $offset, string $path, ?string $note): void
    {
        $client = $subject->client;

        if (! $client || ! $dueDate) {
            return;
        }

        $already = ReminderLog::query()
            ->where('subject_type', $subject->getMorphClass())
            ->where('subject_id', $subject->getKey())
            ->whereDate('due_date', $dueDate)
            ->where('offset_days', $offset)
            ->exists();

        if ($already) {
            return;
        }

        $this->sent++;

        if ($this->option('dry-run')) {
            $this->line(sprintf('  %s · %s «%s» · %s', $client->name, $kind, $name, $dueDate->format('d/m/Y')));

            return;
        }

        try {
            ReminderLog::create([
                'client_id' => $client->id,
                'subject_type' => $subject->getMorphClass(),
                'subject_id' => $subject->getKey(),
                'kind' => $kind,
                'subject_name' => $name,
                'offset_days' => $offset,
                'due_date' => $dueDate,
                'channels' => implode(', ', BillingSettings::channelLabels($client->user !== null)),
                'recipient' => $client->user?->email ?? $client->email,
            ]);
        } catch (QueryException) {
            // Otra ejecución simultánea ya lo registró: ese aviso ya salió.
            $this->sent--;

            return;
        }

        $client->sendNotification(new ExpiryReminderNotification(
            $kind, $name, $dueDate->format('d/m/Y'), $offset, $path, $note,
        ));
    }
}

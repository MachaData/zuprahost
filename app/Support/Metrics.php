<?php

namespace App\Support;

use App\Models\Domain;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Service;
use App\Models\Ticket;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Los números del negocio, calculados en un solo sitio.
 *
 * El escritorio, el estado de cuenta y cualquier reporte leen de aquí, para
 * que "ingreso recurrente" o "por cobrar" signifiquen lo mismo en todas las
 * pantallas.
 */
class Metrics
{
    /**
     * Ingreso recurrente mensual: lo que dejan al mes los servicios activos
     * que se renuevan, con su precio real (descuentos y precios negociados
     * incluidos). Un plan anual de S/ 120 aporta S/ 10 al mes.
     */
    public static function mrr(): float
    {
        return round(
            Service::query()
                ->recurring()
                ->where('status', 'activo')
                ->get()
                ->sum(fn (Service $service) => $service->monthlyValue()),
            2,
        );
    }

    public static function arr(): float
    {
        return round(static::mrr() * 12, 2);
    }

    /**
     * Servicios recurrentes activos: la base sobre la que se calcula el MRR.
     */
    public static function recurringServices(): int
    {
        return Service::query()->recurring()->where('status', 'activo')->count();
    }

    /**
     * Cobrado en un mes: pagos aprobados con fecha de pago en ese mes.
     */
    public static function collected(?Carbon $month = null): float
    {
        $month = ($month ?? now())->copy();

        return round((float) Payment::query()
            ->where('status', 'aprobado')
            ->whereBetween('paid_at', [$month->copy()->startOfMonth(), $month->copy()->endOfMonth()])
            ->sum('amount'), 2);
    }

    /**
     * Cobrado mes a mes, del más antiguo al actual.
     *
     * @return Collection<string, float>  "Ene 26" => 1250.00
     */
    public static function collectedByMonth(int $months = 12): Collection
    {
        $from = now()->startOfMonth()->subMonths($months - 1);

        // Se agrupa en PHP y no con funciones de fecha de SQL: así da lo
        // mismo en MySQL que en SQLite.
        $byMonth = Payment::query()
            ->where('status', 'aprobado')
            ->where('paid_at', '>=', $from)
            ->get(['amount', 'paid_at'])
            ->groupBy(fn (Payment $payment) => Carbon::parse($payment->paid_at)->format('Y-m'))
            ->map(fn (Collection $group) => round((float) $group->sum('amount'), 2));

        return collect(range(0, $months - 1))->mapWithKeys(function (int $offset) use ($from, $byMonth) {
            $month = $from->copy()->addMonths($offset);

            return [ucfirst($month->translatedFormat('M y')) => (float) ($byMonth[$month->format('Y-m')] ?? 0)];
        });
    }

    /**
     * Cuentas por cobrar: saldo de las facturas que aún generan deuda.
     *
     * Se calcula factura por factura para no compensar la deuda de una con
     * lo pagado de más en otra.
     *
     * @return array{amount: float, count: int}
     */
    public static function receivable(): array
    {
        return static::balanceOf(Invoice::query()->outstanding());
    }

    /**
     * La parte de las cuentas por cobrar que ya pasó su fecha de vencimiento.
     *
     * @return array{amount: float, count: int}
     */
    public static function overdue(): array
    {
        return static::balanceOf(Invoice::query()->overdue());
    }

    /**
     * Lo que vence pronto, servicios y dominios en una sola lista ordenada
     * por fecha. Incluye lo ya vencido que sigue sin renovarse ni cancelarse,
     * porque es justo lo que hay que perseguir.
     *
     * @return Collection<int, array{type: string, name: string, client: ?string, date: Carbon, days: int, amount: ?float, status: string, group: string, url: ?string}>
     */
    public static function upcomingExpirations(int $days = 30, int $limit = 12): Collection
    {
        $until = today()->addDays($days);
        $since = today()->subDays(30);

        $services = Service::query()
            ->with('client:id,name')
            ->recurring()
            ->whereIn('status', ['activo', 'vencido', 'suspendido'])
            ->whereNotNull('ends_at')
            ->whereBetween('ends_at', [$since, $until])
            ->orderBy('ends_at')
            ->limit($limit)
            ->get()
            ->map(fn (Service $service) => [
                'type' => 'Servicio',
                'name' => $service->name,
                'client' => $service->client?->name,
                'date' => $service->ends_at,
                'days' => (int) today()->diffInDays($service->ends_at, false),
                'amount' => $service->effectivePrice(),
                'status' => $service->status,
                'group' => 'service',
                'url' => \App\Filament\Resources\ServiceResource::getUrl('edit', ['record' => $service]),
            ]);

        $domains = Domain::query()
            ->with('client:id,name')
            ->whereIn('status', ['activo', 'por_vencer', 'vencido'])
            ->whereNotNull('expires_at')
            ->whereBetween('expires_at', [$since, $until])
            ->orderBy('expires_at')
            ->limit($limit)
            ->get()
            ->map(fn (Domain $domain) => [
                'type' => 'Dominio',
                'name' => $domain->name,
                'client' => $domain->client?->name,
                'date' => $domain->expires_at,
                'days' => (int) today()->diffInDays($domain->expires_at, false),
                'amount' => $domain->renewal_managed && (float) $domain->renewal_price > 0
                    ? (float) $domain->renewal_price
                    : null,
                'status' => $domain->status,
                'group' => 'domain',
                'url' => \App\Filament\Resources\DomainResource::getUrl('edit', ['record' => $domain]),
            ]);

        return $services->concat($domains)->sortBy('date')->take($limit)->values();
    }

    /**
     * Cuántas cosas vencen en el plazo (sin contar lo ya vencido).
     */
    public static function expiringCount(int $days = 30): int
    {
        $services = Service::query()
            ->recurring()
            ->where('status', 'activo')
            ->whereBetween('ends_at', [today(), today()->addDays($days)])
            ->count();

        $domains = Domain::query()
            ->whereIn('status', ['activo', 'por_vencer'])
            ->whereBetween('expires_at', [today(), today()->addDays($days)])
            ->count();

        return $services + $domains;
    }

    /**
     * Trabajo que espera a alguien del equipo.
     *
     * @return array{payments: int, renewals: int, pending_services: int, tickets: int, invoice_requests: int}
     */
    public static function pendingWork(): array
    {
        return [
            'payments' => Payment::where('status', 'pendiente')->count(),
            'renewals' => Service::whereNotNull('renewal_requested_at')
                ->whereNotIn('status', ['cancelado'])->count(),
            'pending_services' => Service::where('status', 'pendiente')->count(),
            'tickets' => Ticket::whereIn('status', ['abierto', 'en_proceso'])->count(),
            'invoice_requests' => Invoice::whereNotNull('invoice_requested_at')
                ->where('sunat_status', '!=', 'aceptado')->count(),
        ];
    }

    /**
     * @return array{amount: float, count: int}
     */
    protected static function balanceOf(\Illuminate\Database\Eloquent\Builder $query): array
    {
        $invoices = $query
            ->withSum(['payments as paid_sum' => fn ($payments) => $payments->where('status', 'aprobado')], 'amount')
            ->get(['id', 'total', 'status']);

        $amount = $invoices->sum(fn (Invoice $invoice) => max(0, (float) $invoice->total - (float) $invoice->paid_sum));

        return ['amount' => round($amount, 2), 'count' => $invoices->count()];
    }
}

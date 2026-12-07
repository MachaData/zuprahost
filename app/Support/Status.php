<?php

namespace App\Support;

/**
 * Cómo se llama y de qué color es cada estado.
 *
 * Los estados se guardan en minúsculas y con guion bajo ("por_vencer",
 * "esperando_cliente"); así salían en las tablas del panel. Este es el único
 * sitio que los traduce, para que el mismo estado se lea igual en el panel de
 * administración y en el portal del cliente.
 */
class Status
{
    /**
     * @var array<string, array<string, array{0: string, 1: string}>>  estado => [etiqueta, color de Filament]
     */
    public const MAP = [
        'service' => [
            'pendiente' => ['Pendiente', 'gray'],
            'activo' => ['Activo', 'success'],
            'suspendido' => ['Suspendido', 'warning'],
            'vencido' => ['Vencido', 'danger'],
            'cancelado' => ['Cancelado', 'gray'],
        ],
        'domain' => [
            'activo' => ['Activo', 'success'],
            'por_vencer' => ['Por vencer', 'warning'],
            'vencido' => ['Vencido', 'danger'],
            'suspendido' => ['Suspendido', 'gray'],
        ],
        'hosting' => [
            'activo' => ['Activo', 'success'],
            'suspendido' => ['Suspendido', 'warning'],
            'vencido' => ['Vencido', 'danger'],
            'cancelado' => ['Cancelado', 'gray'],
        ],
        'invoice' => [
            'pendiente' => ['Pendiente', 'warning'],
            'parcial' => ['Pago parcial', 'info'],
            'pagado' => ['Pagada', 'success'],
            'vencido' => ['Vencida', 'danger'],
            'anulado' => ['Anulada', 'gray'],
        ],
        'payment' => [
            'pendiente' => ['Por validar', 'warning'],
            'aprobado' => ['Aprobado', 'success'],
            'rechazado' => ['Rechazado', 'danger'],
        ],
        'ticket' => [
            'abierto' => ['Abierto', 'info'],
            'en_proceso' => ['En proceso', 'warning'],
            'esperando_cliente' => ['Esperando al cliente', 'warning'],
            'resuelto' => ['Resuelto', 'success'],
            'cerrado' => ['Cerrado', 'gray'],
        ],
        'priority' => [
            'baja' => ['Baja', 'gray'],
            'media' => ['Media', 'info'],
            'alta' => ['Alta', 'warning'],
            'urgente' => ['Urgente', 'danger'],
        ],
        'license' => [
            'activa' => ['Activa', 'success'],
            'vencida' => ['Vencida', 'danger'],
            'suspendida' => ['Suspendida', 'warning'],
            'cancelada' => ['Cancelada', 'gray'],
        ],
        'client' => [
            'prospecto' => ['Prospecto', 'gray'],
            'activo' => ['Activo', 'success'],
            'suspendido' => ['Suspendido', 'warning'],
            'deudor' => ['Deudor', 'danger'],
        ],
        'client_type' => [
            'natural' => ['Persona natural', 'gray'],
            'empresa' => ['Empresa', 'info'],
            'agencia' => ['Agencia', 'warning'],
        ],
        'sunat' => [
            'no_enviado' => ['Sin emitir', 'gray'],
            'enviado' => ['Enviado', 'info'],
            'aceptado' => ['Aceptado', 'success'],
            'rechazado' => ['Rechazado', 'danger'],
            'anulado' => ['Anulado', 'gray'],
        ],
        'document' => [
            'nota_venta' => ['Nota de venta', 'gray'],
            'boleta' => ['Boleta', 'info'],
            'factura' => ['Factura', 'primary'],
        ],
    ];

    public static function label(string $group, ?string $state): string
    {
        if ($state === null || $state === '') {
            return '—';
        }

        return self::MAP[$group][$state][0] ?? ucfirst(str_replace('_', ' ', $state));
    }

    public static function color(string $group, ?string $state): string
    {
        return self::MAP[$group][$state][1] ?? 'gray';
    }

    /**
     * Opciones para un desplegable o un filtro.
     *
     * @return array<string, string>
     */
    public static function options(string $group): array
    {
        return array_map(fn (array $entry) => $entry[0], self::MAP[$group] ?? []);
    }

    /**
     * Columna de estado para una tabla del panel: etiqueta en español y el
     * color que le toca, igual en todas las pantallas.
     */
    public static function column(string $field, string $group, string $label = 'Estado'): \Filament\Tables\Columns\TextColumn
    {
        return \Filament\Tables\Columns\TextColumn::make($field)
            ->label($label)
            ->badge()
            ->formatStateUsing(fn (?string $state) => static::label($group, $state))
            ->color(fn (?string $state) => static::color($group, $state));
    }

    /**
     * Etiqueta sin saber el grupo: sirve al portal, que pinta estados de
     * servicios, dominios, facturas y licencias con el mismo componente.
     */
    public static function anyLabel(?string $state): string
    {
        foreach (['service', 'domain', 'invoice', 'license', 'payment', 'ticket'] as $group) {
            if (isset(self::MAP[$group][$state])) {
                return self::MAP[$group][$state][0];
            }
        }

        return static::label('service', $state);
    }
}

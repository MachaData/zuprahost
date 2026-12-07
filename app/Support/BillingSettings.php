<?php

namespace App\Support;

use App\Models\Setting;
use Throwable;

/**
 * Reglas de cobro y de avisos que el administrador ajusta desde
 * Configuración → Cobranza y avisos.
 *
 * Antes estaban escritas en el código: 15 días de anticipación, 7 para pagar
 * y avisos a 10, 3 y 0 días. Cambiar cualquiera exigía un despliegue. Los
 * valores por defecto son esos mismos, así que nada cambia hasta que alguien
 * los toque.
 */
class BillingSettings
{
    public const DEFAULTS = [
        'billing_lead_days' => '15',
        'billing_due_days' => '7',
        'billing_auto_invoice' => '1',
        'billing_invoice_domains' => '1',
        'billing_prices_include_tax' => '0',
        'billing_tax_rate' => '18',
        'reminders_enabled' => '1',
        'reminders_days_before' => '10,3,0',
        'reminders_days_after' => '3,7',
        'reminders_channel_mail' => '1',
        'reminders_channel_panel' => '1',
        'reminders_channel_whatsapp' => '1',
        'reminders_time' => '08:00',
        'billing_time' => '07:30',
    ];

    /** Días de anticipación con que se emite la factura de renovación. */
    public static function leadDays(): int
    {
        return static::number('billing_lead_days');
    }

    /** Días que tiene el cliente para pagar desde la emisión. */
    public static function dueDays(): int
    {
        return static::number('billing_due_days');
    }

    /** ¿El programador emite solo las facturas de renovación cada día? */
    public static function autoInvoice(): bool
    {
        return static::flag('billing_auto_invoice');
    }

    /** ¿Se facturan también los dominios que renovamos nosotros? */
    public static function invoiceDomains(): bool
    {
        return static::flag('billing_invoice_domains');
    }

    /**
     * ¿Los precios cargados ya incluyen el impuesto? Si es así, una línea de
     * S/ 118 se factura por S/ 118 (S/ 100 + S/ 18); si no, por S/ 139.24.
     * Solo afecta a las facturas que se emitan desde ahora.
     */
    public static function pricesIncludeTax(): bool
    {
        return static::flag('billing_prices_include_tax');
    }

    /** Tasa de impuesto como fracción: 0.18 para un 18 %. */
    public static function taxRate(): float
    {
        $rate = static::value('billing_tax_rate');
        $rate = is_numeric($rate) ? (float) $rate : (float) self::DEFAULTS['billing_tax_rate'];

        return max(0, min(100, $rate)) / 100;
    }

    public static function remindersEnabled(): bool
    {
        return static::flag('reminders_enabled');
    }

    /**
     * Días antes del vencimiento en que se avisa. 0 es el mismo día.
     *
     * @return array<int, int>
     */
    public static function daysBefore(): array
    {
        return static::dayList('reminders_days_before');
    }

    /**
     * Días después del vencimiento en que se insiste, mientras siga sin pagar.
     *
     * @return array<int, int>
     */
    public static function daysAfter(): array
    {
        return array_values(array_filter(static::dayList('reminders_days_after')));
    }

    /**
     * Desplazamientos respecto al vencimiento: positivos antes, negativos
     * después. Es lo que recorre el comando de recordatorios.
     *
     * @return array<int, int>
     */
    public static function offsets(): array
    {
        return array_values(array_unique(array_merge(
            static::daysBefore(),
            array_map(fn (int $days) => -$days, static::daysAfter()),
        )));
    }

    /**
     * Canales por los que sale un aviso. WhatsApp solo cuenta si además la
     * integración está encendida en el entorno.
     *
     * @return array<int, string>
     */
    public static function channels(): array
    {
        return array_keys(array_filter([
            'mail' => static::flag('reminders_channel_mail'),
            'database' => static::flag('reminders_channel_panel'),
            'whatsapp' => static::flag('reminders_channel_whatsapp') && (bool) config('whatsapp.enabled'),
        ]));
    }

    /**
     * Canales en palabras, para el registro de avisos enviados. La campana
     * del portal solo existe para quien tiene acceso.
     *
     * @return array<int, string>
     */
    public static function channelLabels(bool $hasPortalAccess = true): array
    {
        $labels = ['mail' => 'correo', 'database' => 'portal', 'whatsapp' => 'WhatsApp'];

        return collect(static::channels())
            ->reject(fn (string $channel) => $channel === 'database' && ! $hasPortalAccess)
            ->map(fn (string $channel) => $labels[$channel])
            ->values()
            ->all();
    }

    /** Hora del día (HH:MM) en que salen los recordatorios. */
    public static function remindersTime(): string
    {
        return static::time('reminders_time', env('REMINDERS_TIME'));
    }

    /** Hora del día en que se emiten las facturas de renovación. */
    public static function billingTime(): string
    {
        return static::time('billing_time', env('BILLING_TIME'));
    }

    protected static function time(string $key, ?string $fallback): string
    {
        foreach ([static::value($key), $fallback, self::DEFAULTS[$key]] as $candidate) {
            if (is_string($candidate) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $candidate)) {
                return $candidate;
            }
        }

        return self::DEFAULTS[$key];
    }

    /**
     * Convierte "10, 3,0" en [10, 3, 0]: enteros entre 0 y 365, sin repetir
     * y de mayor a menor.
     *
     * @return array<int, int>
     */
    public static function parseDays(?string $raw): array
    {
        $days = collect(preg_split('/[\s,;]+/', (string) $raw, -1, PREG_SPLIT_NO_EMPTY))
            ->filter(fn (string $part) => ctype_digit($part))
            ->map(fn (string $part) => (int) $part)
            ->filter(fn (int $day) => $day <= 365)
            ->unique()
            ->sortDesc()
            ->values()
            ->all();

        return $days;
    }

    protected static function dayList(string $key): array
    {
        return static::parseDays(static::value($key));
    }

    protected static function number(string $key): int
    {
        $value = static::value($key);

        return max(0, (int) (is_numeric($value) ? $value : self::DEFAULTS[$key]));
    }

    protected static function flag(string $key): bool
    {
        return in_array(static::value($key), ['1', 1, true, 'true'], true);
    }

    /**
     * Lectura protegida: el programador y los paneles pueden consultar esto
     * antes de que exista la tabla (una base recién creada), y entonces vale
     * el valor por defecto. Un valor guardado vacío se respeta: es la forma
     * de decir "ningún aviso después del vencimiento".
     */
    public static function value(string $key): ?string
    {
        try {
            $value = Setting::get($key);
        } catch (Throwable) {
            $value = null;
        }

        return $value === null ? (self::DEFAULTS[$key] ?? null) : (string) $value;
    }
}

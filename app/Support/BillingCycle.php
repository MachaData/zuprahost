<?php

namespace App\Support;

use Illuminate\Support\Carbon;

/**
 * Ciclos de facturación.
 *
 * Única fuente de verdad de cuánto dura cada ciclo y cómo se llama. Antes la
 * duración estaba repetida en la renovación manual y en la facturación por
 * periodos, y solo existían mensual y anual: un servicio trimestral no se
 * podía registrar.
 */
class BillingCycle
{
    public const ONE_TIME = 'unico';

    public const CUSTOM = 'personalizado';

    /**
     * Ciclo => meses. `unico` no renueva y `personalizado` toma los meses
     * del propio plan o servicio.
     *
     * @var array<string, int>
     */
    public const MONTHS = [
        'mensual' => 1,
        'trimestral' => 3,
        'semestral' => 6,
        'anual' => 12,
        'bienal' => 24,
    ];

    /**
     * Opciones para los formularios, en el orden en que se ofrecen.
     *
     * @return array<string, string>
     */
    public static function options(): array
    {
        return [
            'mensual' => 'Mensual',
            'trimestral' => 'Trimestral',
            'semestral' => 'Semestral',
            'anual' => 'Anual',
            'bienal' => 'Cada 2 años',
            self::CUSTOM => 'Personalizado',
            self::ONE_TIME => 'Pago único',
        ];
    }

    /**
     * Ciclos con duración fija: los que un plan puede tener en su tabla de
     * precios alternativos.
     *
     * @return array<string, string>
     */
    public static function fixedOptions(): array
    {
        return array_intersect_key(static::options(), self::MONTHS);
    }

    /**
     * Meses que cubre un periodo. Null para el pago único: no hay siguiente
     * periodo que cobrar.
     */
    public static function months(?string $cycle, ?int $customMonths = null): ?int
    {
        if ($cycle === self::ONE_TIME) {
            return null;
        }

        if ($cycle === self::CUSTOM) {
            return max(1, (int) ($customMonths ?: 1));
        }

        return self::MONTHS[$cycle] ?? 1;
    }

    public static function isRecurring(?string $cycle): bool
    {
        return $cycle !== self::ONE_TIME;
    }

    public static function label(?string $cycle, ?int $customMonths = null): string
    {
        if ($cycle === self::CUSTOM) {
            $months = static::months($cycle, $customMonths);

            return $months === 1 ? 'Cada mes' : "Cada {$months} meses";
        }

        return static::options()[$cycle] ?? '—';
    }

    /**
     * Lo que va junto al precio: "S/ 180 /año".
     */
    public static function suffix(?string $cycle, ?int $customMonths = null): string
    {
        return match ($cycle) {
            'mensual' => '/mes',
            'trimestral' => '/trimestre',
            'semestral' => '/semestre',
            'anual' => '/año',
            'bienal' => '/2 años',
            self::CUSTOM => '/'.static::months($cycle, $customMonths).' meses',
            default => '',
        };
    }

    /**
     * Fecha desplazada un ciclo. Sin desbordar el mes: del 31 de enero se
     * pasa al 28 de febrero, no al 3 de marzo. El pago único devuelve la
     * misma fecha.
     */
    public static function advance(Carbon $date, ?string $cycle, ?int $customMonths = null): Carbon
    {
        $months = static::months($cycle, $customMonths);

        return $months === null
            ? $date->copy()
            : $date->copy()->addMonthsNoOverflow($months);
    }

    /**
     * Cuánto aporta un importe al ingreso recurrente mensual. Un plan anual
     * de S/ 120 aporta S/ 10 al mes; un pago único no aporta nada.
     */
    public static function monthlyValue(float $amount, ?string $cycle, ?int $customMonths = null): float
    {
        $months = static::months($cycle, $customMonths);

        return $months === null ? 0.0 : round($amount / $months, 2);
    }
}

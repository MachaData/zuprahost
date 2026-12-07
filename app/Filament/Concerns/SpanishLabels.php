<?php

namespace App\Filament\Concerns;

use Illuminate\Support\Str;

/**
 * Títulos en español.
 *
 * Filament pone en mayúscula cada palabra de los títulos, a la inglesa:
 * «Métodos De Pago», «Productos Y Planes». En español solo va en mayúscula
 * la primera.
 */
trait SpanishLabels
{
    public static function getTitleCasePluralModelLabel(): string
    {
        return Str::ucfirst(static::getPluralModelLabel());
    }

    public static function getTitleCaseModelLabel(): string
    {
        return Str::ucfirst(static::getModelLabel());
    }
}

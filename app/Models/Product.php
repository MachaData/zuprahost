<?php

namespace App\Models;

use App\Support\BillingCycle;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Product extends Model
{
    protected $fillable = [
        'client_id', 'name', 'category', 'billing_cycle', 'cycle_months', 'price', 'cycle_prices', 'cost',
        'description', 'is_active', 'is_renewable',
        'email_accounts_limit', 'disk_limit_mb', 'bandwidth_limit_mb',
        'websites_limit', 'databases_limit', 'panel_type', 'specs',
    ];

    protected $casts = [
        'price' => 'decimal:2',
        'cost' => 'decimal:2',
        'is_active' => 'boolean',
        'is_renewable' => 'boolean',
        'specs' => 'array',
        'cycle_prices' => 'array',
        'cycle_months' => 'integer',
        'email_accounts_limit' => 'integer',
        'disk_limit_mb' => 'integer',
        'bandwidth_limit_mb' => 'integer',
        'websites_limit' => 'integer',
        'databases_limit' => 'integer',
    ];

    /**
     * Lo que incluye el plan, listo para pintar: primero las cuotas con
     * número, después lo que se cargó como texto libre en "specs".
     *
     * Un límite en 0 se muestra como "Ilimitado"; en null significa que esa
     * cuota no aplica a este producto (un VPS no tiene buzones) y se omite.
     *
     * @return array<int, array{label: string, value: string}>
     */
    public function planFeatures(): array
    {
        $quotas = [
            ['Cuentas de correo', $this->email_accounts_limit, fn ($v) => $v.' '.($v === 1 ? 'cuenta' : 'cuentas')],
            ['Espacio en disco', $this->disk_limit_mb, fn ($v) => Hosting::formatMegabytes($v)],
            ['Transferencia', $this->bandwidth_limit_mb, fn ($v) => Hosting::formatMegabytes($v).'/mes'],
            ['Sitios web', $this->websites_limit, fn ($v) => $v.' '.($v === 1 ? 'sitio' : 'sitios')],
            ['Bases de datos', $this->databases_limit, fn ($v) => (string) $v],
        ];

        $features = [];

        foreach ($quotas as [$label, $value, $format]) {
            if ($value === null) {
                continue;
            }

            $features[] = ['label' => $label, 'value' => $value === 0 ? 'Ilimitado' : $format($value)];
        }

        foreach ($this->specs ?? [] as $spec) {
            if (! empty($spec['label'])) {
                $features[] = ['label' => $spec['label'], 'value' => $spec['value'] ?? '✓'];
            }
        }

        return $features;
    }

    /**
     * Cliente dueño del plan cuando es a medida. Un plan comercial no tiene.
     */
    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function isCustom(): bool
    {
        return $this->client_id !== null;
    }

    /**
     * Planes comerciales: los que se ofrecen a cualquiera.
     */
    public function scopeCommercial(Builder $query): Builder
    {
        return $query->whereNull('client_id');
    }

    /**
     * Lo que se le puede contratar a un cliente: los planes comerciales y
     * los armados para él. Los de otros clientes nunca aparecen.
     */
    public function scopeAvailableFor(Builder $query, ?int $clientId): Builder
    {
        return $query->where(fn (Builder $q) => $q
            ->whereNull('client_id')
            ->when($clientId, fn (Builder $q) => $q->orWhere('client_id', $clientId)));
    }

    /**
     * Ciclos en los que se vende el plan, con su precio: el principal más
     * los alternativos que tengan un importe cargado.
     *
     * @return array<string, float>
     */
    public function cyclePriceTable(): array
    {
        $table = [$this->billing_cycle => (float) $this->price];

        // Se guarda como filas [{cycle, price}], que es como lo edita el
        // formulario.
        foreach ($this->cycle_prices ?? [] as $row) {
            $cycle = $row['cycle'] ?? null;
            $price = $row['price'] ?? null;

            if ($cycle !== $this->billing_cycle && is_numeric($price) && array_key_exists($cycle, BillingCycle::MONTHS)) {
                $table[$cycle] = (float) $price;
            }
        }

        return $table;
    }

    /**
     * Precio del plan para un ciclo.
     *
     * Si el plan no tiene ese ciclo en su tabla se calcula en proporción al
     * precio principal: un plan de S/ 20 al mes sale S/ 60 al trimestre. El
     * pago único y el ciclo a medida no se pueden deducir: devuelven el
     * precio principal para que el administrador lo ajuste a mano.
     */
    public function priceFor(?string $cycle, ?int $customMonths = null): float
    {
        $table = $this->cyclePriceTable();

        if ($cycle === null || array_key_exists($cycle, $table) && $cycle !== BillingCycle::CUSTOM) {
            return $table[$cycle ?? $this->billing_cycle] ?? (float) $this->price;
        }

        $baseMonths = BillingCycle::months($this->billing_cycle, $this->cycle_months);
        $targetMonths = BillingCycle::months($cycle, $customMonths);

        if ($baseMonths === null || $targetMonths === null) {
            return (float) $this->price;
        }

        return round((float) $this->price / $baseMonths * $targetMonths, 2);
    }

    public function cycleLabel(): string
    {
        return BillingCycle::label($this->billing_cycle, $this->cycle_months);
    }

    public function cycleSuffix(): string
    {
        return BillingCycle::suffix($this->billing_cycle, $this->cycle_months);
    }

    public function services(): HasMany
    {
        return $this->hasMany(Service::class);
    }

    public function licenses(): HasMany
    {
        return $this->hasMany(License::class);
    }
}

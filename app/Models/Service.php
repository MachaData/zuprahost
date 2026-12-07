<?php

namespace App\Models;

use App\Support\BillingCycle;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Service extends Model
{
    protected $fillable = [
        'client_id', 'product_id', 'domain_id', 'name', 'price',
        'billing_cycle', 'cycle_months', 'starts_at', 'ends_at', 'next_renewal_at',
        'status', 'auto_renew', 'notes', 'allows_invoice_request', 'payment_link',
        'discount_type', 'discount_value', 'discount_reason', 'discount_ends_at',
        'special_terms', 'renewal_requested_at',
    ];

    /** Estados en los que el servicio sigue vivo y se le puede cobrar. */
    public const BILLABLE_STATUSES = ['activo', 'vencido', 'suspendido'];

    protected $casts = [
        'price' => 'decimal:2',
        'starts_at' => 'date',
        'ends_at' => 'date',
        'next_renewal_at' => 'date',
        'auto_renew' => 'boolean',
        'allows_invoice_request' => 'boolean',
        'cycle_months' => 'integer',
        'discount_value' => 'decimal:2',
        'discount_ends_at' => 'date',
        'renewal_requested_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        // "Próxima renovación" y "vencimiento" son la misma fecha. Eran dos
        // campos que el formulario dejaba llenar distinto; ahora el segundo
        // sigue siempre al primero.
        static::saving(function (Service $service) {
            if ($service->isDirty('ends_at')) {
                $service->next_renewal_at = $service->ends_at;
            }
        });
    }

    public function cycleMonths(): ?int
    {
        return BillingCycle::months($this->billing_cycle, $this->cycle_months);
    }

    public function cycleLabel(): string
    {
        return BillingCycle::label($this->billing_cycle, $this->cycle_months);
    }

    public function cycleSuffix(): string
    {
        return BillingCycle::suffix($this->billing_cycle, $this->cycle_months);
    }

    public function isRecurring(): bool
    {
        return BillingCycle::isRecurring($this->billing_cycle);
    }

    /**
     * ¿El descuento del servicio sigue vigente en esa fecha?
     */
    public function hasActiveDiscount(?Carbon $on = null): bool
    {
        if (! $this->discount_type || (float) $this->discount_value <= 0) {
            return false;
        }

        return $this->discount_ends_at === null
            || $this->discount_ends_at->endOfDay()->gte($on ?? now());
    }

    /**
     * Importe que se descuenta del precio pactado. Nunca más que el precio:
     * un descuento mal tecleado no puede dejar una factura en negativo.
     */
    public function discountAmount(?Carbon $on = null): float
    {
        if (! $this->hasActiveDiscount($on)) {
            return 0.0;
        }

        $price = (float) $this->price;

        $amount = $this->discount_type === 'percent'
            ? $price * min(100, (float) $this->discount_value) / 100
            : (float) $this->discount_value;

        return round(min($price, max(0, $amount)), 2);
    }

    /**
     * Lo que se cobra por periodo: el precio pactado menos su descuento. Es
     * el único importe que usan la facturación y los indicadores.
     */
    public function effectivePrice(?Carbon $on = null): float
    {
        return round((float) $this->price - $this->discountAmount($on), 2);
    }

    /**
     * El descuento en una frase, para la factura y el portal: "10 % de
     * descuento · cliente antiguo".
     */
    public function discountLabel(?Carbon $on = null): ?string
    {
        if (! $this->hasActiveDiscount($on)) {
            return null;
        }

        $label = $this->discount_type === 'percent'
            ? rtrim(rtrim(number_format((float) $this->discount_value, 2), '0'), '.').' % de descuento'
            : 'S/ '.number_format((float) $this->discount_value, 2).' de descuento';

        return $this->discount_reason ? "{$label} · {$this->discount_reason}" : $label;
    }

    /**
     * ¿Se aparta de la tarifa del plan? Precio distinto, descuento, ciclo a
     * medida o condiciones escritas: es lo que el administrador necesita
     * distinguir de un vistazo en el listado.
     */
    public function hasNegotiatedTerms(): bool
    {
        if ($this->hasActiveDiscount() || filled($this->special_terms) || $this->billing_cycle === BillingCycle::CUSTOM) {
            return true;
        }

        if (! $this->product) {
            return false;
        }

        return abs((float) $this->price - $this->product->priceFor($this->billing_cycle, $this->cycle_months)) > 0.009;
    }

    /**
     * Aporte al ingreso recurrente mensual.
     */
    public function monthlyValue(): float
    {
        return BillingCycle::monthlyValue($this->effectivePrice(), $this->billing_cycle, $this->cycle_months);
    }

    /**
     * Fin del periodo siguiente al vigente.
     */
    public function nextPeriodEnd(?Carbon $from = null): Carbon
    {
        return BillingCycle::advance($from ?? $this->ends_at ?? today(), $this->billing_cycle, $this->cycle_months);
    }

    /**
     * Servicios que se siguen cobrando periodo a periodo.
     */
    public function scopeRecurring(Builder $query): Builder
    {
        return $query->where('billing_cycle', '!=', BillingCycle::ONE_TIME);
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function domain(): BelongsTo
    {
        return $this->belongsTo(Domain::class);
    }

    public function renewals(): HasMany
    {
        return $this->hasMany(ServiceRenewal::class);
    }

    /**
     * Datos de alojamiento del servicio (servidor, IP, usuario de panel…).
     * Es lo que el cliente ve como "accesos" en el detalle del servicio.
     */
    public function hosting(): HasOne
    {
        return $this->hasOne(Hosting::class);
    }

    /**
     * Enlaces de acceso del servicio (panel, webmail, consola del VPS…).
     */
    public function accesses(): HasMany
    {
        return $this->hasMany(ServiceAccess::class)->orderBy('sort')->orderBy('id');
    }

    /**
     * Solo los que el cliente puede ver en su portal.
     */
    public function visibleAccesses(): HasMany
    {
        return $this->accesses()->where('is_visible', true);
    }

    public function invoiceItems(): HasMany
    {
        return $this->hasMany(InvoiceItem::class);
    }
}

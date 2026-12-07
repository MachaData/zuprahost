<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * Un aviso de vencimiento que ya salió.
 */
class ReminderLog extends Model
{
    protected $fillable = [
        'client_id', 'subject_type', 'subject_id', 'kind', 'subject_name',
        'offset_days', 'due_date', 'channels', 'recipient',
    ];

    protected $casts = [
        'due_date' => 'date',
        'offset_days' => 'integer',
    ];

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function subject(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * "10 días antes", "El mismo día", "3 días después".
     */
    public function momentLabel(): string
    {
        return match (true) {
            $this->offset_days > 1 => "{$this->offset_days} días antes",
            $this->offset_days === 1 => '1 día antes',
            $this->offset_days === 0 => 'El mismo día',
            $this->offset_days === -1 => '1 día después',
            default => abs($this->offset_days).' días después',
        };
    }
}

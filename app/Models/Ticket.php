<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Ticket extends Model
{
    protected $fillable = [
        'client_id', 'user_id', 'assigned_to', 'code', 'subject',
        'category', 'priority', 'status',
    ];

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    public function replies(): HasMany
    {
        return $this->hasMany(TicketReply::class);
    }

    /**
     * Siguiente código libre del día. Se parte del número más alto usado y
     * no de cuántos tickets hay: contando, borrar un ticket hacía que el
     * siguiente repitiera un código y el alta fallara.
     */
    public static function generateCode(): string
    {
        $prefix = 'TK-'.now()->format('Ymd').'-';

        $last = static::query()
            ->where('code', 'like', $prefix.'%')
            ->pluck('code')
            ->map(fn (string $code) => (int) substr($code, strlen($prefix)))
            ->max() ?? 0;

        do {
            $code = $prefix.str_pad((string) ++$last, 4, '0', STR_PAD_LEFT);
        } while (static::where('code', $code)->exists());

        return $code;
    }
}

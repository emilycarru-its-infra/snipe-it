<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One device to check in person. The rules live in
 * App\Services\Deployments\InventoryReconciliation.
 *
 * @property string $kind
 * @property array<string, mixed>|null $details
 * @property array<string, mixed>|null $undo
 * @property Carbon|null $location_confirmed_at
 * @property Carbon|null $status_confirmed_at
 * @property Carbon|null $last_reported_at
 * @property Carbon|null $completed_at
 * @property-read Asset|null $asset
 */
class InventoryCheck extends Model
{
    public const STORAGE = 'storage';

    public const DISPLAY = 'display';

    public const KINDS = [self::STORAGE, self::DISPLAY];

    protected $fillable = [
        'kind',
        'round',
        'asset_id',
        'location_id',
        'location_confirmed_at',
        'location_confirmed_by',
        'status_id',
        'status_confirmed_at',
        'status_confirmed_by',
        'serial',
        'details',
        'undo',
        'last_reported_at',
        'notes',
        'completed_at',
        'completed_by',
    ];

    protected $casts = [
        'location_id' => 'integer',
        'status_id' => 'integer',
        'details' => 'array',
        'undo' => 'array',
        'location_confirmed_at' => 'datetime',
        'status_confirmed_at' => 'datetime',
        'last_reported_at' => 'datetime',
        'completed_at' => 'datetime',
    ];

    /** @return BelongsTo<Asset, $this> */
    public function asset(): BelongsTo
    {
        return $this->belongsTo(Asset::class)->withTrashed();
    }

    /** @return BelongsTo<User, $this> */
    public function locationConfirmer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'location_confirmed_by')->withTrashed();
    }

    /** @return BelongsTo<User, $this> */
    public function statusConfirmer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'status_confirmed_by')->withTrashed();
    }

    /** @return BelongsTo<User, $this> */
    public function completer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'completed_by')->withTrashed();
    }

    public function scopePending(Builder $query): Builder
    {
        return $query->whereNull('completed_at');
    }

    public function scopeDone(Builder $query): Builder
    {
        return $query->whereNotNull('completed_at');
    }

    public function isDone(): bool
    {
        return $this->completed_at !== null;
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Carbon;

/**
 * One recycling or donation pickup. The rules live in
 * App\Services\Deployments\DisposalRuns.
 *
 * @property string $status
 * @property Carbon|null $scheduled_date
 * @property Carbon|null $picked_up_at
 */
class DisposalRun extends Model
{
    /** Still waiting to leave. */
    public const OPEN_STATUSES = ['open', 'scheduled'];

    protected $fillable = [
        'status',
        'collector',
        'reference',
        'scheduled_date',
        'scheduled_window',
        'picked_up_at',
        'picked_up_by',
        'notes',
        'created_by',
    ];

    protected $attributes = [
        'status' => 'open',
    ];

    protected $casts = [
        'scheduled_date' => 'date:Y-m-d',
        'picked_up_at' => 'date:Y-m-d',
    ];

    /** @return BelongsToMany<Asset, $this> */
    public function assets(): BelongsToMany
    {
        return $this->belongsToMany(Asset::class, 'disposal_run_assets')
            ->withTrashed()
            ->withPivot('picked_up')
            ->withTimestamps();
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by')->withTrashed();
    }

    /** @return BelongsTo<User, $this> */
    public function picker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'picked_up_by')->withTrashed();
    }

    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereIn('status', self::OPEN_STATUSES);
    }

    /** Whether a device loaded through assets() went; null until the run is picked up. */
    public static function wentOn(Asset $asset): ?bool
    {
        $went = $asset->getRelationValue('pivot')?->getAttribute('picked_up');

        return $went === null ? null : (bool) $went;
    }

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN_STATUSES, true);
    }
}

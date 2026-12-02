<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;

/**
 * One recycling or donation pickup. The rules live in
 * App\Services\Deployments\DisposalRuns.
 *
 * @property string $status
 * @property Carbon|null $scheduled_date
 * @property Carbon|null $picked_up_at
 * @property Carbon|null $receiving_notified_at
 * @property string|null $receiving_notified_for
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
        'receiving_notified_at' => 'datetime',
    ];

    /**
     * A run has no company of its own; its devices do. With company support
     * on, someone sees a run only when they can see every device on it, so
     * nobody reads, changes or closes a run holding another company's. One
     * with no devices left belongs to whoever started it. A purged device
     * belongs to no company, so it hides nothing.
     */
    protected static function booted(): void
    {
        static::addGlobalScope('company', function (Builder $query) {
            if (! Auth::hasUser() || Company::isCurrentUserAuthorized()) {
                return;
            }

            $devices = fn ($sub) => $sub->selectRaw('1')
                ->from('disposal_run_assets')
                ->join('assets', 'assets.id', '=', 'disposal_run_assets.asset_id')
                ->whereColumn('disposal_run_assets.disposal_run_id', 'disposal_runs.id');

            $query
                ->whereNotExists(fn ($sub) => $devices($sub)
                    ->whereNotIn('assets.id', Asset::withTrashed()->select('assets.id')))
                ->where(fn (Builder $q) => $q
                    ->whereExists($devices)
                    ->orWhere('disposal_runs.created_by', Auth::id()));
        });
    }

    /** @return BelongsToMany<Asset, $this> */
    public function assets(): BelongsToMany
    {
        return $this->belongsToMany(Asset::class, 'disposal_run_assets')
            ->withTrashed()
            ->withPivot('picked_up', 'previous_status_id')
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

    /**
     * A fingerprint of what Receiving needs to know: the date, time,
     * collector and reference. Null until there is a date.
     */
    public function receivingBooking(): ?string
    {
        if (! $this->scheduled_date) {
            return null;
        }

        return hash('sha256', (string) json_encode([
            $this->scheduled_date->toDateString(),
            (string) $this->scheduled_window,
            (string) $this->collector,
            (string) $this->reference,
        ]));
    }

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN_STATUSES, true);
    }
}

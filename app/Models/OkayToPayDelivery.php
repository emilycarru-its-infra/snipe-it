<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A unique reservation retained even when the transport outcome is unknown.
 *
 * @property string|null $flow null when claimed by a build that did not save it
 * @property int|null $lessor_id 0 for a purchase, or a lease whose lessor is unknown
 */
class OkayToPayDelivery extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected $casts = ['lessor_id' => 'integer', 'claimed_at' => 'datetime', 'completed_at' => 'datetime'];
}

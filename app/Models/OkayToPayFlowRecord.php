<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Which flow first handled an invoice, kept by row and by vendor identity so
 * reclassifying, renumbering, deleting or re-importing it cannot move it to
 * the other payer.
 */
class OkayToPayFlowRecord extends Model
{
    protected $table = 'okay_to_pay_flows';

    public $timestamps = false;

    protected $guarded = ['id'];

    protected $casts = ['created_at' => 'datetime'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new \LogicException('Payment flow records are immutable.'));
        static::deleting(fn () => throw new \LogicException('Payment flow records are retained.'));
    }
}

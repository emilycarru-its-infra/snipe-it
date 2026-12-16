<?php

namespace App\Services\Leasing;

use RuntimeException;

/** Without the row every claim locks, nothing may be claimed or approved. */
class ClaimLockMissing extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('The OK to pay claim lock is missing. Run the migrations.');
    }
}

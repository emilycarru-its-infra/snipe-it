<?php

namespace App\Console\Commands;

use App\Services\Leasing\ClaimLockMissing;
use App\Services\Leasing\OkayToPay;
use Illuminate\Console\Command;

/**
 * The scheduled half of OkayToPay: send queued lessor sign-offs whose review
 * window has ended (or that someone approved), hold the ones someone
 * disputed, and post the day-before reminder. A no-op while the feature is
 * off, and safe to run as often as the scheduler likes.
 */
class SendOkayToPay extends Command
{
    protected $signature = 'snipeit:okay-to-pay';

    protected $description = 'Send due OK-to-pay sign-offs to the lessor and post their Teams reminders.';

    public function handle(OkayToPay $okayToPay): int
    {
        try {
            $counts = $okayToPay->dispatchDue();
        } catch (ClaimLockMissing $e) {
            $this->error($e->getMessage().' Nothing was sent.');

            return self::FAILURE;
        }

        $this->info(sprintf('mode=%s sent=%d held=%d reminded=%d failed=%d stuck=%d', $okayToPay->mode(),
            $counts['sent'], $counts['held'], $counts['reminded'], $counts['failed'], $counts['stuck']));

        // The rest still ran. The scheduler reports this and runs the next pass as usual.
        return $counts['failed'] ? self::FAILURE : self::SUCCESS;
    }
}

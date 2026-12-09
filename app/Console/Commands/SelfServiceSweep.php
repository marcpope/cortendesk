<?php

namespace App\Console\Commands;

use App\Services\SelfService;
use Illuminate\Console\Command;

/**
 * Self-service remote (/my): end sessions whose page stopped pinging or that
 * ran past their maximum length, and ask their devices to close the
 * connections. A security control, not hygiene: a browser that keeps the
 * remote connection open without pinging (its Access session ended, or it
 * ignores the page's own checks) is cut here. Runs even with the feature
 * off, so turning it off also ends what was open.
 */
class SelfServiceSweep extends Command
{
    protected $signature = 'cortendesk:self-service-sweep';

    protected $description = 'End self-service remote sessions that stopped pinging or expired';

    public function handle(): int
    {
        $ended = SelfService::sweep();
        if ($ended > 0) {
            $this->info("Ended $ended self-service session(s).");
        }

        return self::SUCCESS;
    }
}

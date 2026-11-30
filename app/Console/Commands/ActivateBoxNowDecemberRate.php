<?php

namespace App\Console\Commands;

use App\Services\Shipping\BoxNowDecemberRate;
use Illuminate\Console\Command;

class ActivateBoxNowDecemberRate extends Command
{
    protected $signature = 'shipping:boxnow-december-rate
                            {--arm : Register the one-time change for this shop}
                            {--wait : Wait for the cutover when started within two minutes of it}';

    protected $description = 'Activate the scheduled BOX NOW delivery rate of 1.99 EUR';

    public function handle(): int
    {
        if ($this->option('arm')) {
            BoxNowDecemberRate::arm();
        }

        $start = BoxNowDecemberRate::startsAt()->getTimestamp();
        $remaining = $start - microtime(true);

        if ($this->option('wait') && $remaining > 0 && $remaining <= 120) {
            time_sleep_until($start);
        }

        $status = BoxNowDecemberRate::applyIfDue();
        $this->info('BOX NOW 1,99 € · '.BoxNowDecemberRate::startsAt()->toIso8601String().' · '.$status);

        return $status === 'not_armed' ? 1 : 0;
    }
}

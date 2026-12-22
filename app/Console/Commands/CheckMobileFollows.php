<?php

namespace App\Console\Commands;

use App\Models\MobileWatch;
use App\Services\Mobile\WatchMatches;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;
use Throwable;

final class CheckMobileFollows extends Command
{
    protected $signature = 'mobile:check-follows';

    protected $description = 'Check saved searches and followed books without re-sending existing matches';

    public function handle(WatchMatches $matches): int
    {
        if (! Schema::hasTable('mobile_watches')) {
            return 0;
        }

        $failed = 0;
        MobileWatch::query()->where('notify', true)->distinct()->select('user_id')->toBase()
            ->chunkById(100, static function ($users) use ($matches, &$failed) {
                foreach ($users as $user) {
                    try {
                        $matches->refresh((int) $user->user_id);
                    } catch (Throwable $e) {
                        ++$failed;
                    }
                }
            }, 'user_id');

        if ($failed) {
            $this->error("Unprocessed accounts: $failed");

            return 1;
        }

        return 0;
    }
}

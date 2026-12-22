<?php

namespace App\Console\Commands;

use App\Http\Middleware\MobileAuth;
use App\Services\Mobile\MobilePush;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

final class CheckMobileOrders extends Command
{
    protected $signature = 'mobile:check-orders';

    protected $description = 'Simulate notifications for changed orders on authorized mobile devices';

    public function handle(MobilePush $push): int
    {
        if (! Schema::hasTable('mobile_devices')) {
            return 0;
        }

        DB::table('personal_access_tokens')->where('name', MobileAuth::TOKEN_NAME)
            ->where('created_at', '<=', now()->subDays(MobileAuth::TOKEN_DAYS))->delete();

        $failed = 0;
        $push->activeDevices()->select('devices.user_id')->distinct()
            ->chunkById(100, static function ($users) use ($push, &$failed) {
                foreach ($users as $user) {
                    try {
                        $push->checkOrders((int) $user->user_id);
                    } catch (Throwable $e) {
                        ++$failed;
                    }
                }
            }, 'devices.user_id', 'user_id');

        if ($failed) {
            $this->error("Unprocessed accounts: $failed");

            return 1;
        }

        return 0;
    }
}

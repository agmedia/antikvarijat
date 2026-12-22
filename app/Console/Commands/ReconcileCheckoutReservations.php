<?php

namespace App\Console\Commands;

use App\Models\Back\Orders\Order;
use App\Services\Mobile\CorvusPayments;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

class ReconcileCheckoutReservations extends Command
{
    protected $signature = 'checkout:reconcile {--limit=25}';
    protected $description = 'Provjeri CorvusPay prije oslobađanja rezervacija weba i aplikacije';

    public function handle(CorvusPayments $payments): int
    {
        if (!Schema::hasTable('checkout_reservations')) {
            return 0;
        }
        $ids = DB::table('checkout_reservations as r')->join('orders as o', 'o.id', '=', 'r.order_id')
            ->where(fn ($query) => $query->where('o.source', 'ios')->orWhere('r.expires_at', '<=', now()))
            ->groupBy('r.order_id')->selectRaw('r.order_id, MIN(r.checked_at) AS last_checked')
            ->orderBy('last_checked')->orderBy('r.order_id')->limit(max(1, (int) $this->option('limit')))
            ->pluck('order_id');

        foreach (Order::whereKey($ids)->get() as $order) {
            DB::table('checkout_reservations')->where('order_id', $order->id)->update(['checked_at' => now()]);
            try {
                $payments->reconcile($order);
            } catch (Throwable $e) {
                Log::warning('Checkout reconciliation deferred', ['order_id' => $order->id, 'exception' => get_class($e)]);
            }
        }

        $overdue = DB::table('checkout_reservations')->where('expires_at', '<', now()->subMinutes(30))
            ->distinct()->orderBy('order_id')->limit(50)->pluck('order_id');
        if ($overdue->isNotEmpty()) {
            $this->warn('Provjerite nerazriješene rezervacije narudžbi (do 50) #'.$overdue->implode(', #'));
            Log::warning('Unresolved checkout reservations', ['order_ids' => $overdue->all()]);
        }

        return 0;
    }
}

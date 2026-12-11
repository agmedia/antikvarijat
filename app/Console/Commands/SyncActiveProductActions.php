<?php

namespace App\Console\Commands;

use App\Models\Back\Catalog\Product\Product;
use App\Services\ActiveProductAction;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class SyncActiveProductActions extends Command
{
    protected $signature = 'actions:sync-products';

    protected $description = 'Apply active catalogue promotions to new/imported products missing a discount';

    public function handle(ActiveProductAction $service): int
    {
        $actions = $service->actions();
        $count = 0;
        if ($actions->isNotEmpty()) {
            DB::table('products')->where('price', '>', 0)
                ->where(function ($query) {
                    $query->where('action_id', 0)->orWhereNull('action_id')
                        ->orWhereNull('special')->orWhere('special', '<=', 0);
                })->orderBy('id')->chunkById(500, function ($rows) use ($service, $actions, &$count) {
                    foreach ($rows as $row) {
                        $product = (new Product())->newFromBuilder((array) $row);
                        $service->apply($product, $actions);
                        if ($product->isDirty()) {
                            DB::table('products')->where('id', $row->id)->update($product->getDirty());
                            $count++;
                        }
                    }
                });
        }

        $this->info('Updated products: ' . $count);

        return 0;
    }
}

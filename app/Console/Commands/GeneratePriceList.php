<?php

namespace App\Console\Commands;

use App\Services\PriceLists\PriceListService;
use Illuminate\Console\Command;

class GeneratePriceList extends Command
{
    protected $signature = 'price-lists:generate
        {--initialize-only : Capture current anchor prices without generating XML}
        {--until-complete : Continue bounded passes until initialization or publication finishes}';
    protected $description = 'Run one bounded, resumable anchor-price / daily XML batch';

    public function handle(PriceListService $service): int
    {
        for ($pass = 0; $pass < 1000; $pass++) {
            $result = $service->tick((bool) $this->option('initialize-only'));
            $this->line(json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            if ($result['status'] === 'busy') {
                $this->error('Another price-list worker is running. Retry after it finishes.');
                return 1;
            }
            if (! $this->option('until-complete') || ! in_array($result['status'], ['initializing', 'processing'], true)) {
                return 0;
            }
            usleep(250000);
        }
        $this->error('Pass limit reached; run the command again to resume.');
        return 1;
    }
}

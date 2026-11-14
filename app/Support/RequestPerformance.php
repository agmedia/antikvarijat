<?php

namespace App\Support;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

class RequestPerformance
{
    private bool $active = false;
    private int $queryCount = 0;
    private float $sqlMs = 0;
    private float $maxSqlMs = 0;
    private array $slowQueries = [];

    public function begin(): void
    {
        $this->queryCount = 0;
        $this->sqlMs = 0;
        $this->maxSqlMs = 0;
        $this->slowQueries = [];
        $this->active = true;
    }

    public function query(QueryExecuted $query): void
    {
        if (! $this->active) {
            return;
        }

        $ms = max(0, (float) $query->time);
        $this->queryCount++;
        $this->sqlMs += $ms;
        $this->maxSqlMs = max($this->maxSqlMs, $ms);

        // Bound memory even if a slow request executes thousands of queries.
        if ($ms >= (float) config('storefront_performance.query_ms', 200)) {
            $detail = ['ms' => round($ms, 2), 'fingerprint' => hash('sha256', $query->sql)];
            foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 60) as $frame) {
                $file = $frame['file'] ?? '';
                if (strpos($file, app_path().DIRECTORY_SEPARATOR) === 0
                    && $file !== __FILE__
                    && $file !== app_path('Providers/StorefrontPerformanceServiceProvider.php')) {
                    $detail['source'] = substr($file, strlen(base_path()) + 1).':'.($frame['line'] ?? 0);
                    break;
                }
            }
            $this->slowQueries[] = $detail;
            usort($this->slowQueries, fn ($a, $b) => $b['ms'] <=> $a['ms']);
            $this->slowQueries = array_slice($this->slowQueries, 0, 5);
        }
    }

    public function finish(Request $request, int $status, float $elapsedMs): void
    {
        $this->active = false;
        if ($elapsedMs < (float) config('storefront_performance.request_ms', 1500)
            && $this->sqlMs < (float) config('storefront_performance.total_sql_ms', 500)
            && $this->maxSqlMs < (float) config('storefront_performance.query_ms', 200)) {
            return;
        }

        try {
            $route = $request->route();
            Log::channel('performance')->warning('slow_http_request', [
                'method' => $request->method(),
                // Route templates contain no customer IDs, tokens or query strings.
                'route' => $route instanceof \Illuminate\Routing\Route ? $route->uri() : 'unresolved',
                'status' => $status,
                'application_ms' => round($elapsedMs, 2),
                'sql_ms' => round($this->sqlMs, 2),
                'non_sql_ms' => round(max(0, $elapsedMs - $this->sqlMs), 2),
                'query_count' => $this->queryCount,
                'max_query_ms' => round($this->maxSqlMs, 2),
                'slow_queries' => $this->slowQueries,
                'memory_peak_mb' => round(memory_get_peak_usage(true) / 1048576, 2),
            ]);
        } catch (Throwable $exception) {
            // A full disk or unavailable logger must never break the storefront.
        }
    }
}

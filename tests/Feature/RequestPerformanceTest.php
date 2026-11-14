<?php

namespace Tests\Feature;

use App\Http\Middleware\MeasureRequestPerformance;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class RequestPerformanceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['storefront_performance.enabled' => true]);
    }

    public function test_slow_sql_is_measured_without_logging_sql_bindings_urls_or_customer_data(): void
    {
        $request = Request::create('/orders/private-order?token=secret-token', 'POST', ['email' => 'private@example.test']);
        $route = new Route(['POST'], 'orders/{order}', fn () => null);
        $request->setRouteResolver(fn () => $route);
        $logged = null;
        $logger = Mockery::mock();
        Log::shouldReceive('channel')->once()->with('performance')->andReturn($logger);
        $logger->shouldReceive('warning')->once()->with('slow_http_request', Mockery::on(function ($context) use (&$logged) {
            $logged = $context;
            return true;
        }));

        $response = app(MeasureRequestPerformance::class)->handle($request, function () {
            // One actual query exercises the DB listener installed by the provider.
            DB::select('select ? as example', ['private@example.test']);
            foreach (range(1, 8) as $number) {
                event(new QueryExecuted('select secret_literal from orders where email = ?', ['private@example.test'], 210 + $number, DB::connection()));
            }
            return response('ok');
        });

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('orders/{order}', $logged['route']);
        $this->assertSame(9, $logged['query_count']);
        $this->assertGreaterThanOrEqual(1716, $logged['sql_ms']);
        $this->assertSame(218.0, $logged['max_query_ms']);
        $this->assertCount(5, $logged['slow_queries']);
        foreach (['private-order', 'secret-token', 'private@example.test', 'secret_literal', 'select '] as $secret) {
            $this->assertStringNotContainsString($secret, json_encode($logged));
        }
    }

    public function test_many_small_queries_trigger_the_cumulative_sql_threshold(): void
    {
        $logger = Mockery::mock();
        Log::shouldReceive('channel')->once()->andReturn($logger);
        $logger->shouldReceive('warning')->once()->with('slow_http_request', Mockery::on(function ($context) {
            return $context['query_count'] === 6 && $context['sql_ms'] === 600.0 && $context['slow_queries'] === [];
        }));
        $middleware = app(MeasureRequestPerformance::class);
        $middleware->handle(Request::create('/'), function () {
            foreach (range(1, 6) as $number) {
                event(new QueryExecuted('select 1', [], 100, DB::connection()));
            }
            return response('ok');
        });
        // A second request in the same application must not inherit SQL totals.
        $middleware->handle(Request::create('/'), fn () => response('next request'));
    }

    public function test_time_outside_sql_is_reported_and_state_is_reset_for_the_next_request(): void
    {
        config(['storefront_performance.request_ms' => 0]);
        $logger = Mockery::mock();
        Log::shouldReceive('channel')->once()->andReturn($logger);
        $logger->shouldReceive('warning')->once()->with('slow_http_request', Mockery::on(function ($context) {
            return $context['query_count'] === 0 && $context['application_ms'] === $context['non_sql_ms'];
        }));
        $middleware = app(MeasureRequestPerformance::class);
        $middleware->handle(Request::create('/'), fn () => response('ok'));
        config(['storefront_performance.request_ms' => 1500]);
        $middleware->handle(Request::create('/'), fn () => response('also ok'));
    }

    public function test_logger_failure_preserves_the_original_exception(): void
    {
        config(['storefront_performance.request_ms' => 0]);
        Log::shouldReceive('channel')->once()->andThrow(new RuntimeException('Log disk full'));
        $this->expectExceptionMessage('Original application error');
        app(MeasureRequestPerformance::class)->handle(Request::create('/'), function () {
            throw new RuntimeException('Original application error');
        });
    }

    public function test_fast_and_disabled_requests_do_not_write_logs(): void
    {
        Log::shouldReceive('channel')->never();
        $middleware = app(MeasureRequestPerformance::class);
        $middleware->handle(Request::create('/'), fn () => response('ok'));
        config(['storefront_performance.enabled' => false, 'storefront_performance.request_ms' => 0]);
        $middleware->handle(Request::create('/'), fn () => response('disabled'));
    }
}

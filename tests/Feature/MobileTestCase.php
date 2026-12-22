<?php

namespace Tests\Feature;

use Illuminate\Cache\RateLimiter;
use Tests\TestCase;

abstract class MobileTestCase extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Symfony simulates an English browser by default. Exercise the app without a preference.
        $this->withHeader('Accept-Language', '');

        // RouteServiceProvider resolves the limiter during boot, before test config is applied.
        config(['cache.default' => 'array']);
        $this->app->instance(RateLimiter::class, new RateLimiter($this->app['cache']->store('array')));
    }
}

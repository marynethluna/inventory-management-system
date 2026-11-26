<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Cache;

abstract class TestCase extends BaseTestCase
{
    /**
     * Flush the limiter cache between tests so rate limiting added to auth
     * routes never leaks counters from one feature test into the next.
     */
    protected function tearDown(): void
    {
        Cache::store((string) config('cache.limiter', config('cache.default')))->flush();

        parent::tearDown();
    }
}

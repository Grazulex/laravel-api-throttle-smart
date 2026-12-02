<?php

declare(strict_types=1);

use Grazulex\ThrottleSmart\Drivers\CacheDriver;
use Grazulex\ThrottleSmart\Events\QuotaExceeded;
use Grazulex\ThrottleSmart\Events\RateLimitExceeded;
use Grazulex\ThrottleSmart\Http\Middleware\ThrottleSmartMiddleware;
use Grazulex\ThrottleSmart\ThrottleSmartManager;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;

beforeEach(function (): void {
    $this->cacheDriver = new CacheDriver(app('cache'), ['prefix' => 'test:', 'store' => 'array']);

    $this->makeMiddleware = fn (array $plan): ThrottleSmartMiddleware => new ThrottleSmartMiddleware(
        new ThrottleSmartManager($this->cacheDriver, [
            'default_plan' => 'free',
            'plans' => ['free' => $plan],
            'driver' => 'cache',
            'drivers' => ['cache' => ['prefix' => 'throttle:']],
            'bypass' => ['ips' => []],
        ])
    );

    $this->makeRequest = function (): Request {
        $request = Request::create('/api/users', 'GET', server: ['REMOTE_ADDR' => '10.0.0.3']);
        app()->instance('request', $request);

        return $request;
    };

    $this->next = fn (): Response => new Response('ok');

    // Spy on the log manager instead of mocking it strictly: the framework may
    // log unrelated entries (for example PHP deprecations through the
    // "deprecations" channel), which must not break the shadow mode assertions.
    Log::spy();
    Log::shouldReceive('channel')->andReturnSelf();
});

it('still returns 429 in the default enforce mode', function (): void {
    $middleware = ($this->makeMiddleware)(['requests_per_minute' => 1]);

    expect($middleware->handle(($this->makeRequest)(), $this->next)->getStatusCode())->toBe(200)
        ->and($middleware->handle(($this->makeRequest)(), $this->next)->getStatusCode())->toBe(429);

    Log::shouldNotHaveReceived('log');
});

it('serves rate limited requests and logs them in shadow mode', function (): void {
    config()->set('throttle-smart.mode', 'shadow');
    Event::fake([RateLimitExceeded::class]);

    $middleware = ($this->makeMiddleware)(['requests_per_minute' => 1]);

    $middleware->handle(($this->makeRequest)(), $this->next);
    $response = $middleware->handle(($this->makeRequest)(), $this->next);

    expect($response->getStatusCode())->toBe(200)
        ->and($response->getContent())->toBe('ok')
        ->and($response->headers->get('X-RateLimit-Remaining'))->toBe('0');

    Event::assertNotDispatched(RateLimitExceeded::class);

    Log::shouldHaveReceived('channel')->with(null)->once();
    Log::shouldHaveReceived('log')
        ->withArgs(fn (string $level, string $message, array $context): bool => $level === 'warning'
            && str_contains($message, 'shadow mode')
            && $context['type'] === 'rate_limit'
            && $context['limit_type'] === 'minute'
            && $context['limit'] === 1
            && $context['key'] === 'ip:10.0.0.3'
            && $context['plan'] === 'free'
            && $context['method'] === 'GET'
            && $context['path'] === '/api/users')
        ->once();
});

it('does not log requests within the limits in shadow mode', function (): void {
    config()->set('throttle-smart.mode', 'shadow');

    $middleware = ($this->makeMiddleware)(['requests_per_minute' => 10]);

    expect($middleware->handle(($this->makeRequest)(), $this->next)->getStatusCode())->toBe(200);

    Log::shouldNotHaveReceived('log');
});

it('uses the configured log channel and level', function (): void {
    config()->set('throttle-smart.mode', 'SHADOW');
    config()->set('throttle-smart.shadow.log_channel', 'throttle');
    config()->set('throttle-smart.shadow.log_level', 'info');

    $middleware = ($this->makeMiddleware)(['requests_per_minute' => 1]);
    $middleware->handle(($this->makeRequest)(), $this->next);

    expect($middleware->handle(($this->makeRequest)(), $this->next)->getStatusCode())->toBe(200);

    Log::shouldHaveReceived('channel')->with('throttle')->once();
    Log::shouldHaveReceived('log')->withArgs(fn (string $level): bool => $level === 'info')->once();
});

it('falls back to the warning level when the configured level is invalid', function (): void {
    config()->set('throttle-smart.mode', 'shadow');
    config()->set('throttle-smart.shadow.log_level', 'loud');

    $middleware = ($this->makeMiddleware)(['requests_per_minute' => 1]);
    $middleware->handle(($this->makeRequest)(), $this->next);

    expect($middleware->handle(($this->makeRequest)(), $this->next)->getStatusCode())->toBe(200);

    Log::shouldHaveReceived('channel')->with(null)->once();
    Log::shouldHaveReceived('log')->withArgs(fn (string $level): bool => $level === 'warning')->once();
});

it('serves requests over the concurrent limit and logs them in shadow mode', function (): void {
    config()->set('throttle-smart.mode', 'shadow');

    $middleware = ($this->makeMiddleware)(['requests_per_minute' => 100, 'concurrent_requests' => 1]);

    $first = ($this->makeRequest)();
    expect($middleware->handle($first, $this->next)->getStatusCode())->toBe(200);

    $second = ($this->makeRequest)();
    expect($middleware->handle($second, $this->next)->getStatusCode())->toBe(200)
        ->and($second->attributes->has(ThrottleSmartMiddleware::CONCURRENCY_ATTRIBUTE))->toBeFalse();

    $middleware->terminate($second, new Response('ok'));
    $middleware->terminate($first, new Response('ok'));

    expect($this->cacheDriver->getConcurrentCount('throttle:ip:10.0.0.3:concurrent'))->toBe(0);

    Log::shouldHaveReceived('channel')->with(null)->once();
    Log::shouldHaveReceived('log')
        ->withArgs(fn (string $level, string $message, array $context): bool => $context['type'] === 'concurrent'
            && $context['limit'] === 1)
        ->once();
});

it('serves requests over the daily bandwidth and logs them in shadow mode', function (): void {
    config()->set('throttle-smart.mode', 'shadow');
    Event::fake([QuotaExceeded::class]);

    $middleware = ($this->makeMiddleware)(['requests_per_minute' => 100, 'bandwidth_per_day_mb' => 1]);

    $first = ($this->makeRequest)();
    $middleware->handle($first, $this->next);
    $middleware->terminate($first, new Response(str_repeat('a', ThrottleSmartManager::BYTES_PER_MB)));

    expect($middleware->handle(($this->makeRequest)(), $this->next)->getStatusCode())->toBe(200);

    Event::assertNotDispatched(QuotaExceeded::class);

    Log::shouldHaveReceived('channel')->with(null)->once();
    Log::shouldHaveReceived('log')
        ->withArgs(fn (string $level, string $message, array $context): bool => $context['type'] === 'bandwidth'
            && $context['limit'] === ThrottleSmartManager::BYTES_PER_MB)
        ->once();
});

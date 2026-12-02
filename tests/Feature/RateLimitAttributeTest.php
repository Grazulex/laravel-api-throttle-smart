<?php

declare(strict_types=1);

use Grazulex\ThrottleSmart\Attributes\RateLimit;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Route;

class AttributeLimitedController extends Controller
{
    #[RateLimit(perMinute: 2)]
    public function limited(): string
    {
        return 'limited';
    }

    public function plain(): string
    {
        return 'plain';
    }

    #[RateLimit(perMinute: 1, scope: 'ip')]
    public function perIp(): string
    {
        return 'per-ip';
    }
}

#[RateLimit(perMinute: 1)]
class AttributeLimitedInvokableController extends Controller
{
    public function __invoke(): string
    {
        return 'invokable';
    }
}

beforeEach(function (): void {
    config()->set('throttle-smart.bypass.ips', []);
    config()->set('throttle-smart.endpoints', []);
    config()->set('throttle-smart.default_plan', 'free');
    config()->set('throttle-smart.plans', ['free' => ['requests_per_minute' => 60]]);

    Route::middleware('throttle.smart')->group(function (): void {
        Route::get('/api/limited', [AttributeLimitedController::class, 'limited']);
        Route::get('/api/plain', [AttributeLimitedController::class, 'plain']);
        Route::get('/api/per-ip', [AttributeLimitedController::class, 'perIp']);
        Route::get('/api/invokable', AttributeLimitedInvokableController::class);
        Route::get('/api/closure', fn (): string => 'closure');
    });

    $this->client = fn (string $ip = '203.0.113.9') => $this->withServerVariables(['REMOTE_ADDR' => $ip]);
});

it('applies the limits of a #[RateLimit] method attribute', function (): void {
    ($this->client)()->get('/api/limited')->assertOk()->assertHeader('X-RateLimit-Limit', '2');
    ($this->client)()->get('/api/limited')->assertOk();
    ($this->client)()->get('/api/limited')->assertStatus(429)->assertJsonPath('error.code', 'RATE_LIMIT_EXCEEDED');
});

it('keeps the plan limits on methods without the attribute', function (): void {
    ($this->client)()->get('/api/limited')->assertOk();
    ($this->client)()->get('/api/limited')->assertOk();

    ($this->client)()->get('/api/plain')->assertOk()->assertHeader('X-RateLimit-Limit', '60');
});

it('applies a class level #[RateLimit] attribute to an invokable controller', function (): void {
    ($this->client)()->get('/api/invokable')->assertOk();
    ($this->client)()->get('/api/invokable')->assertStatus(429);
});

it('honours the attribute scope', function (): void {
    ($this->client)('198.51.100.1')->get('/api/per-ip')->assertOk();
    ($this->client)('198.51.100.1')->get('/api/per-ip')->assertStatus(429);
    ($this->client)('198.51.100.2')->get('/api/per-ip')->assertOk();
});

it('ignores closure routes', function (): void {
    ($this->client)()->get('/api/closure')->assertOk()->assertHeader('X-RateLimit-Limit', '60');
});

it('gives precedence to a matching config endpoint override', function (): void {
    config()->set('throttle-smart.endpoints', ['GET /api/limited' => ['requests_per_minute' => 5]]);

    for ($i = 0; $i < 5; $i++) {
        ($this->client)()->get('/api/limited')->assertOk();
    }

    ($this->client)()->get('/api/limited')->assertStatus(429);
});

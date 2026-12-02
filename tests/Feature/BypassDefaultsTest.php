<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;

beforeEach(function (): void {
    config()->set('throttle-smart.default_plan', 'free');
    config()->set('throttle-smart.plans', ['free' => ['requests_per_minute' => 2]]);

    Route::get('/api/ping', fn (): string => 'pong')->middleware('throttle.smart');
});

it('does not bypass loopback requests by default', function (): void {
    $proxied = fn () => $this->withServerVariables([
        'REMOTE_ADDR' => '127.0.0.1',
        'HTTP_X_FORWARDED_FOR' => '198.51.100.10',
    ]);

    $proxied()->get('/api/ping')->assertOk();
    $proxied()->get('/api/ping')->assertOk();
    $proxied()->get('/api/ping')->assertStatus(429);
});

it('still bypasses explicitly configured IPs', function (): void {
    config()->set('throttle-smart.bypass.ips', ['127.0.0.1']);

    for ($i = 0; $i < 5; $i++) {
        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])->get('/api/ping')->assertOk();
    }
});

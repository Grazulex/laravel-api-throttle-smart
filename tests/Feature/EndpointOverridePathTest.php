<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;

beforeEach(function (): void {
    config()->set('throttle-smart.bypass.ips', []);
    config()->set('throttle-smart.default_plan', 'free');
    config()->set('throttle-smart.plans', ['free' => ['requests_per_minute' => 60]]);
    config()->set('throttle-smart.endpoints', [
        'POST /api/*/login' => ['requests_per_minute' => 2, 'scope' => 'ip'],
    ]);

    Route::post('/api/v1/login', fn (): string => 'login')->middleware('throttle.smart');
});

it('applies the endpoint override to a percent-encoded path of the same route', function (string $path): void {
    $client = fn () => $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.5']);

    $client()->post($path)->assertOk()->assertSee('login');
    $client()->post($path)->assertOk();
    $client()->post($path)->assertStatus(429);
})->with([
    'plain' => '/api/v1/login',
    'encoded letter' => '/api/v1/logi%6E',
    'encoded path' => '/%61pi/%76%31/%6C%6F%67%69%6E',
    'trailing slash' => '/api/v1/login/',
]);

it('shares the endpoint counter between encoded and plain spellings', function (): void {
    $client = fn () => $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.6']);

    $client()->post('/api/v1/login')->assertOk();
    $client()->post('/api/v1/logi%6E')->assertOk();
    $client()->post('/api/v1/l%6Fgin')->assertStatus(429);
});

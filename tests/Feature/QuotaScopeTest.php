<?php

declare(strict_types=1);

use Grazulex\ThrottleSmart\Drivers\CacheDriver;
use Grazulex\ThrottleSmart\Facades\ThrottleSmart;
use Grazulex\ThrottleSmart\ThrottleSmartManager;
use Illuminate\Support\Facades\Route;

beforeEach(function (): void {
    config()->set('throttle-smart.bypass.ips', []);
    config()->set('throttle-smart.default_plan', 'free');
    config()->set('throttle-smart.plans', ['free' => ['requests_per_minute' => 100, 'requests_per_month' => 3]]);

    Route::get('/api/search', function (): string {
        ThrottleSmart::consume();

        return 'results';
    })->middleware('throttle.smart');
});

it('gives each unauthenticated client its own quota counter', function (): void {
    $attacker = fn () => $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.66']);
    $other = fn () => $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.44']);

    for ($i = 0; $i < 3; $i++) {
        $attacker()->get('/api/search')->assertOk();
    }

    $attacker()->get('/api/search')->assertStatus(429)->assertJsonPath('error.code', 'QUOTA_EXCEEDED');
    $other()->get('/api/search')->assertOk()->assertHeader('X-Quota-Remaining', '3');
});

it('scopes the quota of unauthenticated requests with the custom key resolver', function (): void {
    ThrottleSmart::resolveKeyUsing(fn ($request): string => 'api-key:'.$request->header('X-Api-Key'));

    for ($i = 0; $i < 3; $i++) {
        $this->withHeaders(['X-Api-Key' => 'tenant-a'])->get('/api/search')->assertOk();
    }

    $this->withHeaders(['X-Api-Key' => 'tenant-a'])->get('/api/search')->assertStatus(429);
    $this->withHeaders(['X-Api-Key' => 'tenant-b'])->get('/api/search')->assertOk();
});

it('keeps the per user quota key of authenticated users', function (): void {
    $user = new class
    {
        public int $id = 5;

        public string $plan = 'free';
    };

    $manager = app(ThrottleSmartManager::class);
    $manager->forUser($user)->consume(2);

    expect($manager->getQuota($user)->monthly['used'])->toBe(2)
        ->and((new CacheDriver(app('cache'), ['prefix' => 'throttle:', 'store' => 'default']))->getQuota('throttle:quota:5:month'))->toBe(2);
});

<?php

declare(strict_types=1);

use Grazulex\ThrottleSmart\Drivers\CacheDriver;
use Grazulex\ThrottleSmart\ThrottleSmartManager;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Array store with an atomic add() (like the shared stores) that runs a
 * callback right after the first read or add, to interleave a concurrent
 * request in the middle of a counter update.
 */
class InterleavingArrayStore extends ArrayStore
{
    /** @var (Closure(): void)|null */
    public ?Closure $onFirstAccess = null;

    public function get($key): mixed
    {
        $value = parent::get($key);
        $this->interleave();

        return $value;
    }

    public function add(string $key, mixed $value, int $seconds): bool
    {
        $added = parent::get($key) === null && $this->put($key, $value, $seconds);
        $this->interleave();

        return $added;
    }

    protected function interleave(): void
    {
        if ($this->onFirstAccess !== null) {
            $callback = $this->onFirstAccess;
            $this->onFirstAccess = null;
            $callback();
        }
    }
}

/**
 * Array store returning numbers as numeric strings, like the Redis store.
 */
class NumericStringArrayStore extends ArrayStore
{
    public function get($key): mixed
    {
        $value = parent::get($key);

        return is_int($value) ? (string) $value : $value;
    }
}

function useDatabaseCacheStore(): void
{
    Schema::create('cache', function (Blueprint $table): void {
        $table->string('key')->primary();
        $table->mediumText('value');
        $table->integer('expiration');
    });

    config()->set('cache.stores.database', ['driver' => 'database', 'table' => 'cache', 'connection' => null]);
}

it('counts requests with a store that cannot increment a missing key', function (): void {
    useDatabaseCacheStore();
    $driver = new CacheDriver(app('cache'), ['prefix' => 'throttle:', 'store' => 'database']);

    expect($driver->increment('user:1:minute', 60)['count'])->toBe(1)
        ->and($driver->increment('user:1:minute', 60)['count'])->toBe(2)
        ->and($driver->increment('user:1:minute', 60)['count'])->toBe(3)
        ->and($driver->get('user:1:minute'))->toBe(3);

    $expiration = DB::table('cache')->where('key', 'like', '%throttle:user:1:minute')->value('expiration');

    expect((int) $expiration)->toBeGreaterThan(time())
        ->and((int) $expiration)->toBeLessThanOrEqual(time() + 60);
});

it('enforces plan limits with the database cache store', function (): void {
    useDatabaseCacheStore();
    config()->set('cache.default', 'database');

    $manager = new ThrottleSmartManager(
        new CacheDriver(app('cache'), ['prefix' => 'throttle:', 'store' => 'default']),
        ['default_plan' => 'free', 'plans' => ['free' => ['requests_per_minute' => 2]]],
    );

    $user = (object) ['id' => 7];

    expect($manager->getLimits($user)->isLimited)->toBeFalse()
        ->and($manager->getLimits($user)->isLimited)->toBeFalse()
        ->and($manager->getLimits($user)->isLimited)->toBeTrue();
});

it('counts quota with a store that cannot increment a missing key', function (): void {
    useDatabaseCacheStore();
    $driver = new CacheDriver(app('cache'), ['prefix' => 'throttle:', 'store' => 'database']);

    expect($driver->incrementQuota('quota:1:month', 3))->toBe(3)
        ->and($driver->incrementQuota('quota:1:month', 2))->toBe(5)
        ->and($driver->getQuota('quota:1:month'))->toBe(5);
});

it('does not lose concurrent rate limit increments', function (): void {
    $store = new InterleavingArrayStore;
    Cache::extend('interleaving', fn () => new Repository($store));
    config()->set('cache.stores.interleaving', ['driver' => 'interleaving']);

    $driver = new CacheDriver(app('cache'), ['prefix' => 'throttle:', 'store' => 'interleaving']);
    $store->onFirstAccess = function () use ($driver): void {
        $driver->increment('ip:10.0.0.1:minute', 60);
    };

    $driver->increment('ip:10.0.0.1:minute', 60);

    expect($driver->get('ip:10.0.0.1:minute'))->toBe(2);
});

it('does not lose concurrent quota consumption', function (): void {
    $store = new InterleavingArrayStore;
    Cache::extend('interleaving', fn () => new Repository($store));
    config()->set('cache.stores.interleaving', ['driver' => 'interleaving']);

    $driver = new CacheDriver(app('cache'), ['prefix' => 'throttle:', 'store' => 'interleaving']);
    $store->onFirstAccess = function () use ($driver): void {
        $driver->incrementQuota('quota:1:month', 1);
    };

    $driver->incrementQuota('quota:1:month', 1);

    expect($driver->getQuota('quota:1:month'))->toBe(2);
});

it('reads numeric strings returned by the store as integers', function (): void {
    Cache::extend('numeric-strings', fn () => new Repository(new NumericStringArrayStore));
    config()->set('cache.stores.numeric-strings', ['driver' => 'numeric-strings']);

    $driver = new CacheDriver(app('cache'), ['prefix' => 'throttle:', 'store' => 'numeric-strings']);
    $driver->increment('user:1:minute', 60);
    $driver->incrementQuota('bandwidth:user:1', 2048);

    expect($driver->get('user:1:minute'))->toBe(1)
        ->and($driver->getQuota('bandwidth:user:1'))->toBe(2048);
});

it('keeps counting counters written by previous versions', function (): void {
    $driver = new CacheDriver(app('cache'), ['prefix' => 'throttle:', 'store' => 'array']);
    Cache::store('array')->put('throttle:quota:quota:1:month', 40, 3600);

    expect($driver->incrementQuota('quota:1:month', 2))->toBe(42);
});

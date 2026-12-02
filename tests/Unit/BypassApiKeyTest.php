<?php

declare(strict_types=1);

use Grazulex\ThrottleSmart\Contracts\StorageDriverInterface;
use Grazulex\ThrottleSmart\ThrottleSmartManager;
use Illuminate\Http\Request;

beforeEach(function (): void {
    $this->manager = new ThrottleSmartManager(Mockery::mock(StorageDriverInterface::class), [
        'bypass' => ['ips' => [], 'api_keys' => ['', 123, 'internal-secret-key', 'second-key']],
    ]);

    $this->request = function (array $headers): Request {
        $server = ['REMOTE_ADDR' => '203.0.113.1'];
        foreach ($headers as $name => $value) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
        }

        return Request::create('/api/users', 'GET', server: $server);
    };
});

it('bypasses a request carrying a configured API key', function (array $headers): void {
    expect($this->manager->isBypassed(($this->request)($headers)))->toBeTrue();
})->with([
    'X-API-Key' => [['X-API-Key' => 'internal-secret-key']],
    'second key' => [['X-API-Key' => 'second-key']],
    'Authorization fallback' => [['Authorization' => 'internal-secret-key']],
]);

it('does not bypass other API keys', function (array $headers): void {
    expect($this->manager->isBypassed(($this->request)($headers)))->toBeFalse();
})->with([
    'unknown key' => [['X-API-Key' => 'nope']],
    'prefix' => [['X-API-Key' => 'internal-secret']],
    'longer' => [['X-API-Key' => 'internal-secret-key-2']],
    'numeric' => [['X-API-Key' => '123']],
    'no header' => [[]],
]);

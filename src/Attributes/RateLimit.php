<?php

declare(strict_types=1);

namespace Grazulex\ThrottleSmart\Attributes;

use Attribute;

/**
 * Per-endpoint limits for a controller method or a whole controller.
 *
 * The middleware applies these limits (on dedicated counters) to the routes
 * of the method or class, unless a config "endpoints" pattern matches first.
 * Windows left to null keep the plan limit. "scope" is "ip", "user" or null
 * (the plan key). "bypass" is reserved and currently has no effect.
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD)]
class RateLimit
{
    public function __construct(
        public ?int $perSecond = null,
        public ?int $perMinute = null,
        public ?int $perHour = null,
        public ?int $perDay = null,
        public ?string $scope = null,
        public bool $bypass = false,
    ) {}
}

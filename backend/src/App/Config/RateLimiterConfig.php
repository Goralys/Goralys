<?php

/*
 * Copyright (C) 2026 Sami Saubion
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Goralys\App\Config;

use Goralys\App\Config\Data\RateLimit;
use Goralys\App\Config\Data\RateLimitTimeMethod;
use Goralys\App\RateLimiter\RateLimiter;

/**
 * Configuration for the rate limiter.
 * Defines the general fallback limits as well as per-endpoint rules.
 */
final class RateLimiterConfig
{
    public const array GENERAL = [50, 60];

    /**
     * @return array<string, RateLimit>
     */
    public static function getRateLimits(): array
    {
        return [
            RateLimiter::ISSUANCE_NAME => new RateLimit(
                250,
                60,
                RateLimitTimeMethod::CONSTANT,
                penaltySeconds: 600,
                pureMultiplier: 1
            ),

            // this is always behind a shared proxy, hence the high pure multiplier
            'get-role' => new RateLimit(60, 60, RateLimitTimeMethod::CONSTANT, penaltySeconds: 120, pureMultiplier: 75),

            'login' => new RateLimit(3, 60, RateLimitTimeMethod::EXPONENTIAL, 5, pureMultiplier: 15),
            'register' => new RateLimit(5, 180, RateLimitTimeMethod::LINEAR, 3, pureMultiplier: 20),
            'flash-toast' => new RateLimit(100, 60, RateLimitTimeMethod::CONSTANT, pureMultiplier: 10),
            'csrf-create' => new RateLimit(75, 60, RateLimitTimeMethod::CONSTANT, pureMultiplier: 10),
            'subject-update' => new RateLimit(25, 60, RateLimitTimeMethod::CONSTANT, pureMultiplier: 10),

            'export-subjects' => new RateLimit(1, 90, RateLimitTimeMethod::CONSTANT),
            'delete-topics' => new RateLimit(1, 300, RateLimitTimeMethod::CONSTANT, pureMultiplier: 3),
            'import-topics' => new RateLimit(1, 300, RateLimitTimeMethod::CONSTANT, pureMultiplier: 3),
            'delete-users' => new RateLimit(1, 300, RateLimitTimeMethod::CONSTANT, pureMultiplier: 3),

            'admin-panel' => new RateLimit(5, 60, RateLimitTimeMethod::LINEAR, 2, pureMultiplier: 3),
            'admin-fetch' => new RateLimit(30, 60, RateLimitTimeMethod::CONSTANT)
        ];
    }
}

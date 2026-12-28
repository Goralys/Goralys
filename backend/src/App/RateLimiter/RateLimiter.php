<?php

/*
 * Copyright (C) 2026 Sami Saubion
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Goralys\App\RateLimiter;

use Goralys\App\Config\Data\RateLimit;
use Goralys\App\Config\Data\RateLimitTimeMethod;
use Goralys\App\Config\RateLimiterConfig;
use Goralys\App\Context\Data\CurrentSchool;
use Goralys\App\Cookies\Cookies;
use Goralys\App\RateLimiter\Data\ClientToken;
use Goralys\Core\RateLimiter\Repository\Interfaces\RateLimiterRepositoryInterface;
use Goralys\Platform\Logger\Data\Enums\LoggerInitiator;
use Goralys\Platform\Logger\Interfaces\LoggerInterface;
use Goralys\Shared\Config\GoralysConfig as Config;
use Random\RandomException;

/**
 * DB-backed rate limiter that tracks request count for both specific client and shared IPs.
 * Supports constant, linear, and exponential back-off penalty windows.
 */
final class RateLimiter
{
    private const string ALGO = "sha256";
    public const string ISSUANCE_NAME = "token-issue";

    private static bool $IS_ACCOUNTED = true;
    private LoggerInterface $logger;
    private RateLimiterRepositoryInterface $repo;
    private bool $disabled = false;

    /**
     * @param LoggerInterface $logger The injected logger.
     * @param RateLimiterRepositoryInterface $repo The injected repository.
     */
    public function __construct(LoggerInterface $logger, RateLimiterRepositoryInterface $repo)
    {
        $this->logger = $logger;
        $this->repo = $repo;
    }

    /**
     * Disables the rate limiter for the current request.
     * @return void
     */
    public function disable(): void
    {
        $this->disabled = true;
    }

    /**
     * Purges every limit exceeding a given lifetime.
     * @param int $lifetime The maximum lifetime.
     * @return void
     */
    public function purge(int $lifetime): void
    {
        $this->repo->purge($lifetime);
    }

    /**
     * This function makes the current request unaccounted for rate limiting.
     * @return void
     */
    public static function unaccounted(): void
    {
        self::$IS_ACCOUNTED = false;
    }

    /**
     * Checks whether the current request from the client's IP is within the rate limit for the given endpoint.
     * Increments the counter and updates the penalty window on each call.
     * Falls back to the general limit defined in {@see RateLimiterConfig::GENERAL} if no per-endpoint rule exists.
     * @param string $endpoint The name of the endpoint to check
     * (must match a key in {@see RateLimiterConfig::getRateLimits()}).
     * @return bool True if the request is allowed, false if the rate limit has been exceeded.
     */
    public function forwardRequest(string $endpoint): bool
    {
        if ($this->disabled) {
            return true;
        }

        $rate = RateLimiterConfig::getRateLimits()[$endpoint] ?? new RateLimit(...RateLimiterConfig::GENERAL);

        // we check for the full length token only for requests with a token, for token less ones, we only check it
        // against the ip bucket limit
        $ip = $this->resolveToken(true);
        if (!$this->forwardToken($ip, $endpoint, $rate)) {
            return false;
        }

        $token = $this->resolveToken();
        return $this->forwardToken($token, $endpoint, $rate);
    }

    /**
     * Checks if a given token should be forwarded for the current request.
     * @param ?ClientToken $token The token to check.
     * @param string $endpoint The endpoint of the current request.
     * @param RateLimit $rate The limit for the current endpoint.
     * @return bool Wether the check was sucessful.
     */
    private function forwardToken(?ClientToken $token, string $endpoint, RateLimit $rate): bool
    {
        if (!$token) {
            return false;
        }

        if (!self::checkToken($token)) {
            return false;
        }

        $limit = $rate->maxRequests * ($token->isPure ? $rate->pureMultiplier : 1);
        $period = $rate->timeWindowSeconds;

        $this->repo->select($token->token, $endpoint);
        $this->repo->increment();

        $info = $this->repo->getInfo();
        $count = $info->count;
        $failures = (int) floor($info->count / $limit);

        if ($info->banFor > 0) {
            // do not count requests during a ban
            $this->repo->increment(-1);
            return false;
        }

        if ($info->sinceLastZero > $period) {
            $count = 1 + max(0, $failures - 1) * $limit;
            $failures = max(0, $failures - 1);
            $this->repo->set($count, refreshZero: true);
        }

        register_shutdown_function(function () use ($token, $endpoint, $count, $limit, $rate, $period, $failures) {
            // We only write the new data if the request should be accounted for rate limiting.
            // For example, a successful login request is not accounted for.
            $this->repo->select($token->token, $endpoint);
            if (!($endpoint === self::ISSUANCE_NAME || self::$IS_ACCOUNTED)) {
                $this->repo->increment(-1);
            } else {
                if ($count % $limit === 0 && $count > 0) {
                    $n = min($rate->maxLevels, $failures);
                    $penalty = match ($rate->timeMethod) {
                        RateLimitTimeMethod::CONSTANT => $rate->penaltySeconds ?: $period,
                        RateLimitTimeMethod::LINEAR => $period * $n,
                        RateLimitTimeMethod::EXPONENTIAL => min($period * (2 ** ($n - 1)), 3600), // 1 hour max
                    };

                    $this->logger->debug(
                        LoggerInitiator::APP,
                        "Penalty for $endpoint(max: $rate->maxLevels): $penalty"
                    );
                    $this->repo->ban($penalty);
                }
            }
        });

        return true;
    }

    /**
     * Resolves a unique token for rate limiting. This includes the generation of a unique rate limiting token,
     * if the random generation fails, the system falls back to ip only.
     * @param bool $forcePure Wether to return only the pure token (ip only).
     * @return ?ClientToken The token that identifies the current client.
     */
    private function resolveToken(bool $forcePure = false): ?ClientToken
    {
        try {
            $ip = $_SERVER['REMOTE_ADDR'] ?? '';
            if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_IPV6)) {
                $this->logger->warning(LoggerInitiator::APP, "Invalid IP address encountered: $ip");
                return null;
            }
            $ik = self::ipKey($ip);

            $pure = new ClientToken("ip>>" . $ik, $ip, true);
            if ($forcePure) {
                return $pure;
            }

            $token = $_COOKIE[Config::COOKIES::RATE_LIMITER_TOKEN] ?? null;
            if (!$token || !self::checkToken(new ClientToken("$ik>>$token", $ip, false))) {
                // issuance check
                $issue = $pure;
                if (
                    !$this->forwardToken(
                        $issue,
                        self::ISSUANCE_NAME,
                        RateLimiterConfig::getRateLimits()[self::ISSUANCE_NAME]
                    )
                ) {
                    return null; // budget exceeded, try again later I guess...
                }

                $base = bin2hex(random_bytes(4));
                $token = hash_hmac(self::ALGO, CurrentSchool::$CODE . $base, CurrentSchool::$SECRET) . ">>$base";
                Cookies::set(Config::COOKIES::RATE_LIMITER_TOKEN, $token, 3600 * 24 * 30);
            }

            return new ClientToken("$ik>>$token", $ip, false);
        } catch (RandomException) {
            return !!$ip ? ($pure ?? null) : null;
        }
    }

    /**
     * Checks if a given token is valid.
     * @param ClientToken $ct The token to check.
     * @return bool If the token is valid.
     */
    private static function checkToken(ClientToken $ct): bool
    {
        if ($ct->isPure) {
            return true;
        }

        $t = $ct->token;
        // extract token (format: ip>>token>>id)
        $data = explode(">>", $t);
        if (count($data) !== 3) {
            return false;
        }

        [, $hash, $id] = $data;
        $check = hash_hmac(self::ALGO, CurrentSchool::$CODE . $id, CurrentSchool::$SECRET);
        return hash_equals($check, $hash);
    }


    /**
     * Gives a fixed length key for each ip. It automatically truncates IPv6 by grouping them by /64
     * @param string $ip The full length ip.
     * @return ?string The fixed length key, null if the ip was not valid.
     */
    private static function ipKey(string $ip): ?string
    {
        $bin = inet_pton($ip);
        if ($bin === false) {
            return null;
        }
        if (strlen($bin) === 16) {
            $bin = substr($bin, 0, 8);   // IPv6: group by /64
        }
        return bin2hex($bin);   // fixed length
    }
}

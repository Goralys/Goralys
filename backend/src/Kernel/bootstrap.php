<?php

/*
 * Copyright (C) 2026 Sami Saubion
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

use Goralys\Kernel\Data\Enums\KernelType;
use Goralys\Kernel\GoralysKernel;
use Goralys\Platform\Loader\Services\EnvService;
use Goralys\Platform\Loader\Services\HighSchoolsService;
use Goralys\Shared\Config\GoralysConfig;
use Goralys\Shared\Exception\GoralysRuntimeException;

function isPublic(string $uri): bool
{
    $publicPrefixes = ['/highschools'];
    return array_any($publicPrefixes, fn($prefix) => str_starts_with($uri, $prefix));
}

// loads the .env file into the environment before the kernel is initialized
function loadPreBootEnv(): EnvService
{
    $envPath = __DIR__ . "/../../";
    $envService = new EnvService();
    $success = $envService->load($envPath);

    error_log("ENV - load success=" . ($success ? 'true' : 'false') . ", path=" . $envPath);
    error_log("ENV - GORALYS_ENVIRONMENT after load: " . ($_ENV['GORALYS_ENVIRONMENT'] ?? 'STILL UNDEFINED'));

    return $envService;
}

// ----------- API bootstrap method ---------- //

/**
 * Sets basic headers to strengthen overall security
 * @return void
 */
function setSecurityHeaders(): void
{
    header_remove('X-Powered-By'); // avoid exposing php version
    header("X-Content-Type-Options: nosniff");
    header("Referrer-Policy: no-referrer");
    header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'");
    header("Cache-Control: no-store");
    header("Strict-Transport-Security: max-age=86400");
}

/**
 * Checks whether a given origin is allowed to talk to the API.
 * Relies solely on MASTER_DOMAIN (and the ALLOWED_DOMAINS fallback) — never on the
 * high-school-token, since preflight (OPTIONS) requests never carry it.
 * @param string $origin The Origin header sent by the browser.
 * @param EnvService $env The loaded environment variables.
 * @return bool
 */
function isAllowedOrigin(string $origin, EnvService $env): bool
{
    if ($origin === '') {
        return false;
    }

    $masterDomain = $env->getByKey("MASTER_DOMAIN") ?: '';

    if ($masterDomain !== '') {
        $escapedDomain = preg_quote($masterDomain, '/');

        // http(s)://[sub-domain.]master-domain[:port]
        $isDev = $env->getByKey("GORALYS_ENVIRONMENT") === "dev";
        $pattern = '/^https?:\/\/([a-z0-9]+\.)?' . $escapedDomain . '(:\d+)?\z/i';
        if (!$isDev) {
            $pattern = '/^https:\/\/([a-z0-9]+\.)?' . $escapedDomain . '\z/i';
        }

        if (preg_match($pattern, $origin)) {
            return true;
        }
    }

    // Fallback
    $extra = array_map('trim', explode(",", $env->getByKey("ALLOWED_DOMAINS") ?: ''));
    return in_array($origin, $extra, true);
}

/**
 * Sets CORS headers based on the request Origin.
 * Must run before any token/kernel resolution, so that preflight (OPTIONS) requests —
 * which never carry the high-school-token — still get a valid CORS response.
 * @param EnvService $env The loaded environment variables.
 * @return void
 */
function setCorsHeaders(EnvService $env): void
{
    $origin = $_SERVER['HTTP_ORIGIN'] ?? ($_SERVER['HTTP_X_FORWARDED_ORIGIN'] ?? '');

    error_log("CORS - 1: request origin=" . ($origin !== '' ? $origin : 'none'));

    header('Vary: Origin');
    if (isAllowedOrigin($origin, $env)) {
        error_log("CORS - 2: origin ALLOWED");
        header("Access-Control-Allow-Origin: $origin");
        header('Access-Control-Allow-Credentials: true');
    } else {
        error_log("CORS - 2: origin REJECTED");
    }

    header('Access-Control-Allow-Methods: GET, POST, OPTIONS, DELETE, PATCH, PUT, BREW, WHEN');
    header('Access-Control-Max-Age: 86400'); // 1 day
    header('Access-Control-Allow-Headers: Content-Type, Accept, Authorization, Cache-Control, Pragma, Expires,'
            . 'X-Requested-With, X-HTTP-Method-Override, X-High-School-Token, X-Goralys-Client');

    error_log("CORS - 3: headers set (unconditional Allow-Methods/Allow-Headers included)");
}

/**
 * Short-circuits OPTIONS preflight requests with a 204.
 * Must run AFTER setCorsHeaders(), so the preflight response actually carries the CORS headers.
 * @return void
 */
function handlePreflight(): void
{
    if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
        error_log("CORS - 4: OPTIONS preflight, responding 204");
        http_response_code(204); // No content, but OK
        exit;
    }
}

/**
 * Reads the high-school-token from either the X-High-School-Token header (used by fetch-based
 * calls) or the high-school-token query param (fallback for native form navigations, which
 * cannot set custom headers).
 * @return ?string
 */
function getHighSchoolToken(): ?string
{
    $token = $_SERVER['HTTP_X_HIGH_SCHOOL_TOKEN'] ?? $_GET['high-school-token'] ?? null;
    error_log("KERNEL - 1: token=" . ($token ?? 'none'));
    return $token;
}

/**
 * Resolves the origin domain (front URL) for a given high-school-token.
 * Lightweight: only reads the lycees.ini file, no DB connection.
 * @param ?string $token
 * @return ?string
 */
function resolveOriginDomain(?string $token): ?string
{
    if ($token === null) {
        error_log("KERNEL - 2: no token provided, origin resolution skipped");
        return null;
    }

    $schools = new HighSchoolsService();
    $domain = $schools->getDomainForSchool($token);

    error_log("KERNEL - 3: resolved domain=" . ($domain ?? 'null (unknown token)'));

    return $domain;
}

/**
 * Validates the session user-agent and triggers session ID regeneration every 15 minutes for
 * active sessions. CORS is handled earlier, in bootKernel(), before the kernel is constructed.
 * @param GoralysKernel $kernel The initialized application kernel.
 * @return void
 */
function bootstrapAPI(GoralysKernel $kernel): void
{
    if (isset($_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE'])) {
        $_SERVER['REQUEST_METHOD'] = $_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE'];
    }

    error_log("BOOTSTRAP - 1: " . $_SERVER['REQUEST_METHOD'] . " " . $_SERVER['REQUEST_URI']);

    if (isset($_SESSION[GoralysConfig::SESSION::ID])) {
        error_log("BOOTSTRAP - 2: Regen check "
            . (!isset($_SESSION['regen_time']) || time() - $_SESSION['regen_time'] > $kernel->getSessionLifetime()
            ? 'true' : 'false'));
        if (!isset($_SESSION['regen_time']) || time() - $_SESSION['regen_time'] > $kernel->getSessionLifetime()) {
            session_regenerate_id(true);
            $_SESSION['regen_time'] = time();
        }
    }

    error_log("BOOTSTRAP - 3: Done");
}

// --------------- Kernel Init --------------- //
/**
 * Creates, configures, and bootstraps the application kernel.
 * @return GoralysKernel The fully initialized kernel.
 * @throws GoralysRuntimeException
 */
function bootKernel(): GoralysKernel
{
    setSecurityHeaders();
    $env = loadPreBootEnv();
    $uri = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);

    error_log("KERNEL - 0: bootKernel start, method=" . ($_SERVER['REQUEST_METHOD'] ?? 'unknown')
        . ", uri=" . ($_SERVER['REQUEST_URI'] ?? 'unknown'));

    if (isPublic($uri)) {
        error_log("KERNEL - 1: public resource, skipping token checks");
        setCorsHeaders($env);
        handlePreflight();
        $kernel = makeKernel(skipHighSchoolToken: true);
        bootstrapAPI($kernel);
        return $kernel;
    }

    setCorsHeaders($env);
    handlePreflight();

    $token = getHighSchoolToken();
    $resolvedOrigin = resolveOriginDomain($token);

    if ($resolvedOrigin === null) {
        error_log("KERNEL - 4: aborting, missing or invalid token");
        http_response_code(400);
        echo json_encode(["success" => false, "error" => "Missing or invalid high-school-token"]);
        exit;
    }

    error_log("KERNEL - 5: constructing GoralysKernel");
    $kernel = makeKernel();
    bootstrapAPI($kernel);
    error_log("KERNEL - 6: boot complete");
    return $kernel;
}

/**
 * Creates a kernel without a heavy bootstrap overhead. This method is particularly useful for cron jobs but is not
 * intended for API use.
 * @param KernelType $type The type of the kernel to create, by default, the kernel is created for the API.
 * @return GoralysKernel The newly created kernel.
 * @throws GoralysRuntimeException
 */
function makeKernel(KernelType $type = KernelType::API, bool $skipHighSchoolToken = false): GoralysKernel
{
    date_default_timezone_set('Europe/Paris');  // change if you are not french
    $kernel = new GoralysKernel(__DIR__ . "/../../", skipHighSchoolToken: $skipHighSchoolToken, type: $type);
    $kernel->setHandlers();
    return $kernel;
}

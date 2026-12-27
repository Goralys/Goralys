<?php

/*
 * Copyright (C) 2026 Sami Saubion
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Goralys\App\User\Data;

use Goralys\App\Config\AppConfig;
use Goralys\App\Context\Context;
use Goralys\App\Context\Data\CurrentSchool;
use Goralys\Core\User\Data\Enums\UserRole;
use Goralys\Shared\Config\GoralysConfig as Config;
use Goralys\Shared\Exception\User\GoralysUserException;
use Goralys\Shared\Lib\GoralysLib as Lib;
use Goralys\Shared\Lib\String\StringCase;
use Goralys\Shared\User\Data\FullNameDTO;

final class UsernameTable
{
    private const string NAME_KEY = "name";
    private const string ADMIN_KEY = "isAdmin";
    /** @var array<string, string> */
    private static array $table = [];
    /** @var array<string, array{name: string, isAdmin: bool}> */
    private static array $reverse = [];
    private static bool $forceCacheUse = false;
    private static bool $dirty = false;

    public function __construct()
    {
        $this->reloadCache();
    }

    /**
     * Resets the table's local cache and reads from the pool file.
     * @return void
     */
    public function reloadCache(): void
    {
        if (Context::$CURRENT->app->isPublic && !self::$forceCacheUse) {
            return;
        }

        self::$table = [];
        self::$reverse = [];
        $filePath = Config::USER::USERNAME_LIST_PATH . "." . CurrentSchool::$CODE;

        if (!file_exists($filePath)) {
            mkdir(dirname($filePath), recursive: true);
            file_put_contents($filePath, "");
            return;
        }

        $raw = file_get_contents($filePath);
        self::$reverse = json_decode($raw, true) ?? [];
        foreach (self::$reverse as $username => $info) {
            self::$table[
                    $info[self::NAME_KEY] . ($info[self::ADMIN_KEY] ? Config::USER::ADMIN_SUFFIX : "")
            ] = $username;
        }
    }

    /**
     * Returns the username for a full name, generating and caching it if needed.
     * @param string $fullName The fullname of the user
     * @param UserRole $role The user's role. This is only specified when creating admin to add a special suffix.
     * @return string The username
     * @throws GoralysUserException If the generation fails.
     */
    public function resolve(string $fullName, UserRole $role = UserRole::UNKNOWN): string
    {
        $suffix = $role === UserRole::ADMIN ? Config::USER::ADMIN_SUFFIX : "";
        if (isset(self::$table[$fullName . $suffix])) {
            return self::$table[$fullName . $suffix];
        }
        [$firstNameParts, $lastNameParts] = Lib::STRING::separateNames($fullName, true);

        $firstName = implode("", $firstNameParts);
        $lastName = "";
        for ($i = 0; $i < count($lastNameParts); $i++) {
            $lastName .= $lastNameParts[$i];
            if (!in_array($lastNameParts[$i], AppConfig::NAME_PARTICULES)) {
                break;
            }
        }

        $firstName = Lib::STRING::sanitize($firstName, StringCase::LOWER);
        $lastName = str_replace(["'"], [""], Lib::STRING::sanitize(
            explode("-", $lastName)[0],
            StringCase::LOWER,
        ));
        $base = Lib::STRING::sanitize(
            substr($firstName, 0, 1) . "." . $lastName . $suffix,
            StringCase::LOWER,
        );
        $number = rand(0, 9);

        // Test all 10 possibilities.
        $found = false;
        for ($i = 0; $i < 10; $i++) {
            if (!isset(self::$reverse[$base . (($number + $i) % 10)])) {
                $number = ($number + $i) % 10;
                $found = true;
                break;
            }
        }
        if (!$found) {
            throw new GoralysUserException("To many users with username base: $base");
        }
        $username = $base . $number;
        self::$reverse[$username] = [
                self::NAME_KEY => $fullName,
                self::ADMIN_KEY => $role === UserRole::ADMIN
        ];

        self::$dirty = true;
        return self::$table[$fullName . $suffix] = $username;
    }

    /**
     * Retrieves a user's full name from the cache.
     * @param string $username The username of the target user.
     * @return ?FullNameDTO The full name of the user, or null if the username does not exist in cache.
     */
    public function fullName(string $username): ?FullNameDTO
    {
        if (!$name = (self::$reverse[$username]['name'] ?? null)) {
            return null;
        }

        return new FullNameDTO(...Lib::STRING::separateNames($name));
    }

    public function remove(string $username): bool
    {
        if (!isset(self::$reverse[$username])) {
            return false;
        }

        $fullName = self::$reverse[$username][self::NAME_KEY];
        unset(self::$table[$fullName]);
        unset(self::$reverse[$username]);

        self::$dirty = true;
        return true;
    }

    /**
     * @return array<string, string>
     */
    public function all(): array
    {
        return self::$table;
    }

    /**
     * Writes the provided usernames and names couples to the pool (username list file).
     * @param array<string, string> $contents The usernames associated with the full name of the user
     * (username = key and fullname = value).
     * @return bool Wether the write as successful or not.
     */
    public function writePool(array $contents): bool
    {
        if (!self::$dirty) {
            return true;
        }

        if (Context::$CURRENT->app->isPublic && !self::$forceCacheUse) {
            return true;
        }

        $filePath = Config::USER::USERNAME_LIST_PATH . "." . CurrentSchool::$CODE;
        array_walk(
            $contents,
            fn(&$fulName, $username) => $fulName = [
                    self::NAME_KEY => (string)$fulName,
                    self::ADMIN_KEY => str_contains($username, Config::USER::ADMIN_SUFFIX)
            ]
        );

        // pretty print the data to make it human-readable and thus make debugging easier.
        $result = file_put_contents($filePath, json_encode($contents, JSON_PRETTY_PRINT), LOCK_EX);
        self::$dirty = false;
        return $result;
    }

    /**
     * Forces the use of disk cache.
     * @return void
     */
    public static function forceCacheUse(): void
    {
        self::$forceCacheUse = true;
    }

    public function __destruct()
    {
        $this->writePool(array_map(fn($info) => $info[self::NAME_KEY], self::$reverse));
    }
}

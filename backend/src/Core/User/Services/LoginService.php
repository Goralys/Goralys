<?php

/*
 * Copyright (C) 2026 Sami Saubion
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Goralys\Core\User\Services;

use Goralys\Core\User\Data\UserLoginDTO;
use Goralys\Core\User\Repository\Interfaces\UserRepositoryInterface;
use Goralys\Platform\Logger\Data\Enums\LoggerInitiator;
use Goralys\Platform\Logger\Interfaces\LoggerInterface;
use Goralys\Shared\Exception\DB\GoralysDBException;
use Goralys\Shared\Exception\User\UserNotFoundException;

/**
 * Service responsible for authenticating a user against stored credentials.
 */
final class LoginService
{
    /**
     * Last updated on: 12/6/2026 with PHP 8.5 (default = 2y)
     * Note: hashed pwd = "dummy"
     */
    public const string DUMMY_HASH = "$2y$12$.C6h357uXIfCqHv9t2jwFu/jugS5BDEr.GLpGRqK7PINMzjPwwlMK";

    private LoggerInterface $logger;
    private UserRepositoryInterface $repo;

    /**
     * Initializes the logger and the user repository used by the service.
     * @param LoggerInterface $logger The injected logger.
     * @param UserRepositoryInterface $repo The injected user repository.
     */
    public function __construct(
        LoggerInterface $logger,
        UserRepositoryInterface $repo,
    ) {
        $this->logger = $logger;
        $this->repo = $repo;
    }

    /**
     * Logs in a user by using its password and username.
     * @param UserLoginDTO $userData The necessary credentials to log the user in.
     * @return bool If the login was successful or not.
     * @throws UserNotFoundException If the user is not found.
     */
    public function login(UserLoginDTO $userData): bool
    {
        if (!$this->checkPassword($userData)) {
            $this->logger->error(
                LoggerInitiator::CORE,
                "Failed to connect user, invalid password " . " for user : " . $userData->username,
            );
            return false;
        }

        $this->logger->info(
            LoggerInitiator::CORE,
            "New user logged in : " . $userData->username,
        );
        return true;
    }

    /**
     * Checks if a password needs a rehash, if it does, it updates the password inside the database.
     * @param UserLoginDTO $userData The data of the targeted user. The password from this DTO is considered valid and
     * it is not verified.
     * @param string $hash The currently used hash.
     * @return bool Wether the rehash was successful, if no rehash is needed, it just returns true.
     */
    private function rehashPassword(UserLoginDTO $userData, string $hash): bool
    {
        if (!password_needs_rehash($hash, PASSWORD_DEFAULT)) {
            return true;
        }

        try {
            return $this->repo->updatePassword(
                $userData->username,
                password_hash($userData->password, PASSWORD_DEFAULT)
            );
        } catch (GoralysDBException $e) {
            $this->logger->warning(LoggerInitiator::CORE, "Exception during password update: " . $e->getMessage());
            return false; // signals the failed rehash without blocking the login
        }
    }

    /**
     * Checks if a given password is correct for a specific user.
     * @param UserLoginDTO $userData The necessary credentials to log the user in.
     * @return bool Whether the password is correct.
     * @throws UserNotFoundException If the user is invalid (does not exist).
     */
    public function checkPassword(UserLoginDTO $userData): bool
    {
        $login = $this->repo->getLoginDTO($userData->username);

        if ($login === null) {
            password_verify($userData->password, self::DUMMY_HASH);
            throw new UserNotFoundException("No such user : " . $userData->username);
        }

        $passwordHash = $login->password;

        if (!password_verify($userData->password, $passwordHash)) {
            return false;
        }

        if (!$this->rehashPassword($userData, $passwordHash)) {
            $this->logger->warning(LoggerInitiator::CORE, "Failed to rehash password for: " . $userData->username);
        }
        return true;
    }
}

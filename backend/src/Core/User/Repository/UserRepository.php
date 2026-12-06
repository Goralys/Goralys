<?php

/*
 * Copyright (C) 2026 Sami Saubion
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Goralys\Core\User\Repository;

use DateMalformedStringException;
use DateTime;
use Exception;
use Goralys\Core\User\Data\Enums\UserRole;
use Goralys\Core\User\Data\UserCreateDTO;
use Goralys\Core\User\Data\UserFullDTO;
use Goralys\Core\User\Data\UserLoginDTO;
use Goralys\Core\User\Data\VirtualUserDTO;
use Goralys\Core\User\Repository\Interfaces\UserRepositoryInterface;
use Goralys\Platform\DB\Interfaces\DbContainerInterface;
use Goralys\Platform\Logger\Data\Enums\LoggerInitiator;
use Goralys\Platform\Logger\Interfaces\LoggerInterface;
use Goralys\Shared\Exception\DB\GoralysDBException;
use Goralys\Shared\Exception\GoralysRuntimeException;
use Goralys\Shared\Exception\User\UserNotFoundException;
use Goralys\Shared\User\Data\FullNameDTO;
use mysqli_result;

/**
 * The repository used to get user's info from the database.
 */
final class UserRepository implements UserRepositoryInterface
{
    private LoggerInterface $logger;
    private DbContainerInterface $db;

    /**
     * Initializes the logger and the database container for the repository.
     * @param LoggerInterface $logger The injected logger.
     * @param DbContainerInterface $db The injected database container.
     */
    public function __construct(
        LoggerInterface $logger,
        DbContainerInterface $db,
    ) {
        $this->logger = $logger;
        $this->db = $db;
    }

    /**
     * Get a user's info with its username.
     * @param string $username The user's username.
     * @return UserFullDTO The user's info.
     * @throws UserNotFoundException|DateMalformedStringException If the user is invalid.
     */
    public function getByUsername(string $username): UserFullDTO
    {
        $result = $this->db->fetch(
            "select id, u.username, role, firstname, lastname, email, created_at from users u
                   left join emails e on u.username = e.username
                   right outer join users_info ui on ui.username = u.username
                   where u.username = ?",
            "s",
            $username,
        );

        return $this->buildUserFromResult($result);
    }

    /**
     * This helper is used to build a user DTO containing all the user's info (full) from a database request's result,
     * it is in charge of the logging process.
     * @param mysqli_result $result The result from the database.
     * @return UserFullDTO All the user's info.
     * @throws UserNotFoundException|DateMalformedStringException If the user is invalid.
     */
    private function buildUserFromResult(mysqli_result $result): UserFullDTO
    {
        if ($result->num_rows === 0) {
            $this->logger->error(
                LoggerInitiator::CORE,
                "Failed to fetch the user's data from the database.",
            );
            throw new UserNotFoundException("Invalid user provided.");
        }

        return $this->buildUserFromRow($result->fetch_assoc());
    }

    /**
     * This helper is used to build a user DTO containing all the user's info (full) from a database row.
     * It is in charge of the logging process.
     * @param array $row The row from the database result.
     * @return UserFullDTO All the user's info.
     * @throws DateMalformedStringException If the user's creation date could not be parsed correctly.
     */
    private function buildUserFromRow(array $row): UserFullDTO
    {
        $this->logger->info(
            LoggerInitiator::CORE,
            "User's data were successfully fetched for user : " . $row['username'] . " - Data:\n" . print_r(
                $row,
                true
            ),
        );
        return new UserFullDTO(
            (int)$row['id'],
            $row['username'],
            $this->getPublicIdForUsername($row['username']) ?? "",
            UserRole::fromString($row['role']),
            new FullNameDTO($row['firstname'], $row['lastname']),
            $row['email'] ?? "",
            new DateTime($row['created_at'])
        );
    }

    /**
     * Retrieves the public id of a user from its username.
     * @param string $username The username of the user.
     * @return ?string The public id on success, `null` on failure.
     */
    public function getPublicIdForUsername(string $username): ?string
    {
        return $this->db->fetch(
            "select public_id from public_ids where username = ?",
            "s",
            $username,
        )->fetch_assoc()['public_id'] ?? null;
    }

    /**
     * Saves a new user to the database.
     * @param UserCreateDTO $userData The necessary data to save the user.
     * @return bool If the save was successful or not.
     */
    public function save(UserCreateDTO $userData): bool
    {
        return $this->db->run(
            "insert into users (username, password_hash, role) values (?, ?, ?)",
            "sss",
            $userData->username,
            $userData->passwordHash,
            $userData->role->toString(),
        );
    }

    /**
     * Checks if a user exists inside the database.
     * @param string $username The user's username.
     * @return bool If the user exits or not.
     */
    public function exists(string $username): bool
    {
        return $this->db->fetch(
            "select 1 from users where username = ? limit 1",
            "s",
            $username,
        )->num_rows != 0;
    }

    /**
     * Checks if a username is valid.
     * @param string $username The user's username.
     * @return bool If the username is valid or not.
     */
    public function isUsernameValid(string $username): bool
    {
        return $this->db->fetch(
            "select 1 from users_info where username = ? limit 1",
            "s",
            $username,
        )->num_rows != 0;
    }

    /**
     * Checks if a user exits with a given username.
     * If it exists, it returns a new login DTO.
     * @param string $username
     * @return UserLoginDTO|null
     */
    public function getLoginDTO(string $username): ?UserLoginDTO
    {
        $result = $this->db->fetch(
            "select password_hash from users where username = ?",
            "s",
            $username,
        );

        if ($result->num_rows === 0) {
            $this->logger->warning(
                LoggerInitiator::CORE,
                "Failed to connect user, invalid username : " . $username,
            );
            return null;
        }

        $row = $result->fetch_assoc();

        return new UserLoginDTO($username, $row['password_hash']);
    }

    /**
     * Gets the role of a user.
     * @param string $username The user's username.
     * @return ?UserRole The user's role.
     */
    public function getRoleForUsername(string $username): ?UserRole
    {
        $result = $this->db->fetch(
            "select username, role from (
            select student_username as username, 'student' as role
            from student_topics
            union all
            select teacher_username as username, 'teacher' as role
            from topic_teachers
            union all
            select username as username, 'admin' as role
            from admins_list
            ) as all_ids
            where username = ?
            limit 1",
            "s",
            $username,
        );

        if ($result->num_rows === 0) {
            $this->logger->error(
                LoggerInitiator::CORE,
                "No such user : " . $username,
            );
            return null;
        }

        $role = $result->fetch_assoc()['role'];
        return UserRole::fromString($role);
    }

    /**
     * Gets the full name of a user.
     * @param string $username The user's username.
     * @return ?FullNameDTO The user's full name or null if the user does not exist.
     */
    public function getFullNameForUsername(string $username): ?FullNameDTO
    {
        $result = $this->db->fetch(
            "select firstname, lastname from users_info where username = ?
            limit 1",
            "s",
            $username,
        );

        if ($result->num_rows === 0) {
            $this->logger->error(
                LoggerInitiator::CORE,
                "No such user : " . $username,
            );
            return null;
        }
        $row = $result->fetch_assoc();
        return new FullNameDTO($row['firstname'], $row['lastname']);
    }

    /**
     * Deletes all users (except admins) from the database.
     * @return bool If the deletion was successful.
     */
    public function clearAll(): bool
    {
        $this->db->beginTransaction();
        try {
            $this->db->runNoArgs(
                "delete from public_ids where username not in (
                       select username from users where role = 'admin'
                       union
                       select username from admins_list)",
            );
            $this->db->runNoArgs(
                "delete from users_info where username not in (
                       select username from users where role = 'admin'
                       union
                       select username from admins_list)",
            );
            $this->db->runNoArgs("delete from users where role <> 'admin'");
            $this->db->commit();
            return true;
        } catch (Exception) {
            $this->db->rollback();
            return false;
        }
    }

    /**
     * Get a user's info with its public id.
     * @param string $uuid The public id of the user.
     * @return UserFullDTO The info of the user.
     * @throws UserNotFoundException|DateMalformedStringException If the user does not exist in the DB.
     */
    public function getByPublicId(string $uuid): UserFullDTO
    {
        $result = $this->db->fetch(
            "select u.id, u.username, u.role, u.created_at, ui.firstname, ui.lastname, e.email 
                   from users u
                   join users_info ui on ui.username = u.username
                   join public_ids pi on u.username = pi.username
                   left join emails e on u.username = e.username
                   where pi.public_id = ?",
            "s",
            $uuid,
        );

        return $this->buildUserFromResult($result);
    }

    /**
     * This function is used to get a non-created user's ("virtual" user) info.
     * However, as the user is not created yet, it cannot retrieve the complete info.
     * Thus, it uses some defaults for values that cannot be retrieved.
     * The rule are the following:
     * - int: -1
     * - string: ""
     * These rules are then used by the frontend to inform the user that some data is not available on the requested
     * user.
     * @param string $uuid The user's public UUID.
     * @return UserFullDTO The full user record.
     * @throws UserNotFoundException | DateMalformedStringException If the user does not exist.
     */
    public function getVirtualByPublicId(string $uuid): UserFullDTO
    {
        $result = $this->db->fetch(
            "select -1 as id, ui.username, ui.firstname, ui.lastname, '' as email, date('1970-01-01') as created_at,
                   case
                       when exists (select 1 from student_topics st where st.student_username = pi.username)
                           then 'student'
                       when exists (select 1 from topic_teachers tt where tt.teacher_username = pi.username)
                           then 'teacher'
                       when exists (select 1 from admins_list al where al.username = pi.username)
                           then 'admin'
                       else 'unknown'
                   end as role
                   from public_ids pi
                   join users_info ui on ui.username = pi.username
                   where pi.public_id = ?",
            "s",
            $uuid
        );

        return $this->buildUserFromResult($result);
    }

    /**
     * Get if a public id belongs to a valid user.
     * @param string $uuid The public id.
     * @return bool If the public id is valid or not.
     */
    public function isPublicIdValid(string $uuid): bool
    {
        return $this->db->fetch(
            "select 0 from public_ids where public_id = ?",
            "s",
            $uuid,
        )->num_rows !== 0;
    }

    /**
     * @param string $publicId The user's public id.
     * @return ?string The user's username, or null if the user does not exist.
     */
    public function getUsernameForPublicId(string $publicId): ?string
    {
        return $this->db->fetch(
            "select username from public_ids where public_id = ?",
            "s",
            $publicId,
        )->fetch_assoc()['username'] ?? null;
    }

    /**
     * Updates a given user's username inside the database.
     * @param string $target The targeted user's username.
     * @param string $new The new username for the user.
     * @return bool Whether the operation was successful.
     */
    public function setUsername(string $target, string $new): bool
    {
        // propagates via fk cascades
        return $this->db->run("update users_info set username = ? where username = ?", "ss", $new, $target);
    }

    /**
     * Updates a given user's full name inside the database.
     * @param string $target The targeted user's username.
     * @param FullNameDTO $new The new fullname for the user.
     * @return bool Whether the operation was successful.
     */
    public function setFullName(string $target, FullNameDTO $new): bool
    {
        return $this->db->run(
            "update users_info set firstname = ?, lastname = ? where username = ?",
            "sss",
            $new->first,
            $new->last,
            $target
        );
    }

    /**
     * Returns all the users inside the database.
     * @return UserFullDTO[] The users.
     * @throws DateMalformedStringException
     */
    public function getAll(): array
    {
        $result = $this->db->fetchNoArgs(
            "select id, u.username, firstname, lastname, role, u.created_at 
                   from users u
                   join users_info ui on ui.username = u.username
                   where role <> 'admin'"
        );
        return $this->buildUsersFromResult($result);
    }

    /**
     * This helper is used to build multiple users DTO containing all the users' info (full) from a database request's
     * result, it is in charge of the logging process.
     * @param mysqli_result $result The result from the database.
     * @return UserFullDTO[] All the users' info.
     * @throws DateMalformedStringException
     */
    private function buildUsersFromResult(mysqli_result $result): array
    {
        $users = [];
        while ($row = $result->fetch_assoc()) {
            $users[] = $this->buildUserFromRow($row);
        }
        return $users;
    }

    /**
     * Unlike {@see UserRepository::hardDelete()}, this deletes a user only from the `users` table.
     * This is used to reset the user's password.
     * @param string $username The user's username.
     * @return bool Whether the deletion was successful.
     */
    public function softDelete(string $username): bool
    {
        return $this->db->run(
            "delete from users where username = ?",
            "s",
            $username,
        );
    }

    /**
     * Unlike {@see UserRepository::softDelete()}, this deletes a user from all the database's tables.
     * This is used to completely remove a user and its associated subjects (students) and topics (teachers).
     * @param string $username The user's username.
     * @return bool Whether the deletion was successful.
     */
    public function hardDelete(string $username): bool
    {
        $this->db->beginTransaction();
        try {
            // Check the README.md at the project's root to have a better understanding of the cascading effects
            // mentioned bellow. Or, if you hate yourself, you can check the raw schema at backend/data_structure.sql

            // cascades to student_topics and topic_teachers, ignore topics shared by multiple teachers
            $this->db->runIgnoreNoOps(
                "delete from topics where id in (
                select topic_id from topic_teachers where teacher_username = ?
                and topic_id not in (
                    select topic_id from topic_teachers where teacher_username <> ?
                )
            )",
                "ss",
                $username,
                $username,
            );

            // cascades to all other tables
            if (!$this->db->run("delete from users_info where username= ?", "s", $username)) {
                $this->db->rollback();
                return false;
            }

            $this->db->commit();
            return true;
        } catch (GoralysDBException $e) {
            $this->db->rollback();
            $this->logger->error(LoggerInitiator::CORE, "Failed to hard-delete user $username: " . $e->getMessage());
            return false;
        }
    }

    /**
     * Replaces a teacher inside the database, the new teacher's username will replace the old one, and all the subjects
     * will remain linked correctly to that new teacher.
     * @param string $old The old teacher's username.
     * @param string $new The new teacher's username.
     * @return bool Whether the replacement is successful.
     */
    public function replaceTeacher(string $old, string $new): bool
    {
        $this->db->beginTransaction();
        try {
            $this->db->run(
                "update topic_teachers set teacher_username = ? where teacher_username = ?",
                "ss",
                $new,
                $old
            );
            $this->db->run(
                "update public_ids set username = ?, public_id = uuid() where username = ?",
                "ss",
                $new,
                $old
            );

            $this->db->commit();
            return true;
        } catch (Exception) {
            $this->db->rollback();
            return false;
        }
    }

    /**
     * Returns all uncreated users from the database.
     * @return VirtualUserDTO[] The virtual users.
     */
    public function getVirtual(): array
    {
        $result = $this->db->fetchNoArgs(
            "select distinct ui.firstname, ui.lastname, all_ids.username, all_ids.role from (
                   select student_username as username, 'student' as role from student_topics
                   union
                   select teacher_username as username, 'teacher' as role from topic_teachers
                   ) as all_ids
                     join users_info ui on ui.username = all_ids.username
                     where all_ids.username not in (select username from users)",
        );

        return $this->buildVirtualUsersFromResult($result);
    }

    /**
     * This helper is used to build multiple virtual user DTOs from a database request's result,
     * it is in charge of the logging process.
     * @param mysqli_result $result The result from the database.
     * @return VirtualUserDTO[] All the virtual users' info.
     */
    private function buildVirtualUsersFromResult(mysqli_result $result): array
    {
        $users = [];
        while ($row = $result->fetch_assoc()) {
            $users[] = $this->buildVirtualUserFromRow($row);
        }
        return $users;
    }

    /**
     * This helper is used to build a virtual user DTO from a database row.
     * @param array $row The row from the database result.
     * @return VirtualUserDTO The virtual user's info.
     */
    private function buildVirtualUserFromRow(array $row): VirtualUserDTO
    {
        $this->logger->info(
            LoggerInitiator::CORE,
            "Virtual user's data were successfully fetched for user : " . $row['username'],
        );
        return new VirtualUserDTO(
            $row['username'],
            UserRole::fromString($row['role']),
            new FullNameDTO($row['firstname'], $row['lastname'])
        );
    }

    /**
     * Returns a map of all users' public ids indexed by their username.
     * @return array<string, string> A username => public_id map.
     */
    public function getPublicIds(): array
    {
        $result = $this->db->fetchNoArgs("select username, public_id from public_ids");
        $map = [];
        while ($row = $result->fetch_assoc()) {
            $map[$row['username']] = $row['public_id'];
        }
        return $map;
    }

    /**
     * Returns all admins from the database.
     * @return UserFullDTO[] The admins.
     * @throws DateMalformedStringException
     */
    public function getAdmins(): array
    {
        $result = $this->db->fetchNoArgs(
            "select id, u.username, firstname, lastname, role , u.created_at
                   from users u
                   join users_info ui on ui.username = u.username
                   where role = 'admin'"
        );
        return $this->buildUsersFromResult($result);
    }

    /**
     * Returns all uncreated admins from the database.
     * These are users present in admins_list but not yet in the user table.
     * @return VirtualUserDTO[] The virtual admins.
     */
    public function getVirtualAdmins(): array
    {
        $result = $this->db->fetchNoArgs(
            "select al.username, ui.firstname, ui.lastname, 'admin' as role from admins_list al
                                 join users_info ui on al.username = ui.username
                where al.username not in (select username from users)",
        );
        return $this->buildVirtualUsersFromResult($result);
    }

    /**
     * Creates a new potential admin in the database.
     * @param string $username The new admin's username.
     * @return bool Whether the creation was successful.
     */
    public function addAdmin(string $username): bool
    {
        $this->db->beginTransaction();
        try {
            $this->db->run("insert into admins_list (username) values (?)", "s", $username);

            $this->db->commit();
            return true;
        } catch (Exception) {
            $this->db->rollback();
            return false;
        }
    }

    /**
     * Creates a new teacher in the database.
     * @param string $username The new teacher's username.
     * @param string ...$topics The teacher's assigned topics.
     * @return bool Whether the creation was successful.
     * @throws GoralysRuntimeException If the teacher has no topics.
     */
    public function addTeacher(string $username, string ...$topics): bool
    {
        if (count($topics) === 0) {
            throw new GoralysRuntimeException("Teachers must have at least one subject");
        }

        $query = "insert into topic_teachers (topic_id, teacher_username) values (?, ?)";
        $query .= str_repeat(", (?, ?)", count($topics) - 1);
        $params = array_map(fn($t) => [$t, $username], $topics);
        return $this->db->run($query, str_repeat("s", count($topics) * 2), $params);
    }

    /**
     * Creates a new student in the database.
     * @param string $username The new student's username.
     * @param string ...$topics The topics stutied by the student.
     * @return bool Whether the creation was successful.
     * @throws GoralysRuntimeException If the student has no topics.
     */
    public function addStudent(string $username, string ...$topics): bool
    {
        if (count($topics) === 0) {
            throw new GoralysRuntimeException("Students must have at least one subject");
        }

        $query = "insert into student_topics 
                  (student_username, topic_id, subject, subject_status, last_rejected, teacher_comment, draft_path)
                  values (?, ?, null, 0, null, null, null)";
        $query .= str_repeat(", (?, ?, null, 0, null, null, null)", count($topics) - 1);
        $params = array_map(fn($s) => [$username, $s], $topics);
        return $this->db->run($query, str_repeat("s", count($topics) * 2), $params);
    }

    /**
     * Deletes an admin in the database.
     * @param string $username The new admin's username.
     * @return bool Whether the deletion was successful.
     */
    public function revokeAdmin(string $username): bool
    {
        $this->db->beginTransaction();
        try {
            $this->db->run("delete from public_ids where username = ?", "s", $username);
            $this->db->run("delete from admins_list where username = ?", "s", $username);
            $this->db->run("delete from users where username = ?", "s", $username);

            $this->db->commit();
            return true;
        } catch (Exception) {
            $this->db->rollback();
            return false;
        }
    }

    /**
     * Gets a user's email from the database.
     * @param string $username The username of the user.
     * @return ?string The email of the user (or `null` if it has no email).
     */
    public function getEmail(string $username): ?string
    {
        $result = $this->db->fetch(
            "select email from emails where username = ?",
            "s",
            $username
        );
        return $result->fetch_assoc()['email'] ?? null;
    }

    /**
     * Sets a user's email address inside the database.
     * @param string $username The username of the user.
     * @param string $email The new email for this user
     * @return bool Whether the update was successful.
     */
    public function setEmail(string $username, string $email): bool
    {
        return $this->db->runIgnoreNoOps(
            "insert into emails (username, email) values (?, ?)
                   on duplicate key update email = values(email)",
            "ss",
            $username,
            $email,
        );
    }

    /**
     * Deletes a user's email address inside the database.
     * @param string $username The username of the user.
     * @return bool Whether the deletion was successful.
     */
    public function removeEmail(string $username): bool
    {
        return $this->db->run(
            "delete from emails where username = ?",
            "s",
            $username,
        );
    }

    /**
     * Whitelists a user by inserting it inside a temporary table (`users_info`).
     * The user can then be created via the {@see UserRepositoryInterface::save()} method.
     * @param string $username The username of the user to whitelist.
     * @param FullNameDTO $fullName The fullname of the user to whitelist.
     * @return bool If the operation was successful or not.
     */
    public function whitelist(string $username, FullNameDTO $fullName): bool
    {
        return $this->db->runIgnoreNoOps(
            "insert ignore into users_info (username, firstname, lastname) values (?, ?, ?)",
            "sss",
            $username,
            $fullName->first,
            $fullName->last
        );
    }

    /**
     * Returns all usernames in the database associated with the user's full name.
     * @return array<FullNameDTO, string>
     */
    public function getUsernames(): array
    {
        $result = $this->db->fetchNoArgs(
            "select username, firstname, lastname from users_info"
        );

        $arr = [];
        while ($value = $result->fetch_assoc()) {
            $arr[$value["username"]] = new FullNameDTO($value["firstname"], $value["lastname"]);
        }

        return $arr;
    }

    /**
     * Updates a given user's password inside the database.
     * @param string $username The username of the target user.
     * @param string $password The new password.
     * @return bool Wether the update was successful.
     */
    public function updatePassword(string $username, string $password): bool
    {
        return $this->db->runIgnoreNoOps(
            "update users set password_hash = ? where username = ?",
            "ss",
            $password,
            $username
        );
    }
}

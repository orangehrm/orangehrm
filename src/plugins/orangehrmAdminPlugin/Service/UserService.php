<?php

/**
 * OrangeHRM is a comprehensive Human Resource Management (HRM) System that captures
 * all the essential functionalities required for any enterprise.
 * Copyright (C) 2006 OrangeHRM Inc., http://www.orangehrm.com
 *
 * OrangeHRM is free software: you can redistribute it and/or modify it under the terms of
 * the GNU General Public License as published by the Free Software Foundation, either
 * version 3 of the License, or (at your option) any later version.
 *
 * OrangeHRM is distributed in the hope that it will be useful, but WITHOUT ANY WARRANTY;
 * without even the implied warranty of MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.
 * See the GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License along with OrangeHRM.
 * If not, see <https://www.gnu.org/licenses/>.
 */

namespace OrangeHRM\Admin\Service;

use OrangeHRM\Admin\Dao\UserDao;
use OrangeHRM\Admin\Dto\UserSearchFilterParams;
use OrangeHRM\Authentication\Dto\UserCredential;
use OrangeHRM\Config\Config;
use OrangeHRM\Core\Traits\UserRoleManagerTrait;
use OrangeHRM\Core\Utility\PasswordHash;
use OrangeHRM\Entity\Employee;
use OrangeHRM\Entity\User;
use OrangeHRM\Entity\UserRole;
use OrangeHRM\OAuth\Dao\OAuthTokenDao;

class UserService
{
    use UserRoleManagerTrait;

    public const USERNAME_MIN_LENGTH = 5;
    public const USERNAME_MAX_LENGTH = 40;

    private UserDao $userDao;
    private PasswordHash $passwordHasher;
    private ?OAuthTokenDao $oauthTokenDao = null;

    /**
     * @return UserDao
     */
    public function geUserDao(): UserDao
    {
        return $this->userDao ??= new UserDao();
    }

    /**
     * @param UserDao $userDao
     */
    public function setUserDao(UserDao $userDao): void
    {
        $this->userDao = $userDao;
    }

    /**
     * @return PasswordHash
     */
    public function getPasswordHasher(): PasswordHash
    {
        return $this->passwordHasher ??= new PasswordHash();
    }

    /**
     * @param PasswordHash $passwordHasher
     */
    public function setPasswordHasher(PasswordHash $passwordHasher): void
    {
        $this->passwordHasher = $passwordHasher;
    }

    /**
     * @param User $user
     * @return User|null
     */
    public function saveSystemUser(User $user): ?User
    {
        return $this->saveUser($user, true);
    }

    /**
     * @return OAuthTokenDao
     */
    public function getOAuthTokenDao(): OAuthTokenDao
    {
        return $this->oauthTokenDao ??= new OAuthTokenDao();
    }

    /**
     * @param OAuthTokenDao $oauthTokenDao
     */
    public function setOAuthTokenDao(OAuthTokenDao $oauthTokenDao): void
    {
        $this->oauthTokenDao = $oauthTokenDao;
    }

    /**
     * Saves the user and ends the OAuth tokens that should not outlive the
     * change: a new password, a disabled account or a deleted one. A token is
     * a way of acting as the user without the password, so it has to go when
     * the password does.
     *
     * @param bool $passwordChangeRevokes false when the password is only being
     *                                    stored again under a newer hash
     */
    private function saveUser(User $user, bool $passwordChangeRevokes): ?User
    {
        if ((Config::PRODUCT_MODE === Config::MODE_DEMO && is_null($user->getCreatedBy()))) {
            return $user;
        }
        $passwordChanged = !is_null($user->getDecorator()->getNonHashedPassword());
        $isNew = $this->isNewUser($user);
        if ($passwordChanged) {
            $user->setUserPassword(
                $user->getDecorator()->getNonHashedPassword() !==  "" ?
                    $this->hashPassword($user->getDecorator()->getNonHashedPassword()) :
                    null
            );
            $user->getDecorator()->setNonHashedPassword(null);
        }

        $saved = $this->geUserDao()->saveSystemUser($user);

        if (
            !$isNew
            && (($passwordChanged && $passwordChangeRevokes) || !$saved->getStatus() || $saved->isDeleted())
        ) {
            $this->getOAuthTokenDao()->revokeTokensOfUsers([$saved->getId()]);
        }

        return $saved;
    }

    /**
     * A user that has never been saved has no id yet, and no tokens either.
     */
    private function isNewUser(User $user): bool
    {
        try {
            return $user->getId() <= 0;
        } catch (\Error $e) {
            return true;
        }
    }

    /**
     * Get System User for given User Id
     * @param int $userId
     * @return User|null
     */
    public function getSystemUser(int $userId): ?User
    {
        return $this->geUserDao()->getSystemUser($userId);
    }

    /**
     * Soft Delete System Users
     * @param array $deletedIds
     * @return int
     */
    public function deleteSystemUsers(array $deletedIds): int
    {
        $deleted = $this->geUserDao()->deleteSystemUsers($deletedIds);
        $this->getOAuthTokenDao()->revokeTokensOfUsers($deletedIds);
        return $deleted;
    }

    /**
     * Get User role with given name
     * @param string $roleName
     * @return UserRole|null
     */
    public function getUserRole(string $roleName): ?UserRole
    {
        return $this->geUserDao()->getUserRole($roleName);
    }

    /**
     * IDs of roles that may be selected when creating or editing users via Admin (matches `UserRole.isAssignable`).
     *
     * @return int[]
     */
    public function getAssignableUserRoleIds(): array
    {
        $roles = $this->geUserDao()->getAssignableUserRoles();
        return array_map(
            static fn (UserRole $role) => $role->getId(),
            $roles
        );
    }

    /**
     * @param UserSearchFilterParams $userSearchParamHolder
     * @return int
     */
    public function getSearchSystemUsersCount(UserSearchFilterParams $userSearchParamHolder): int
    {
        return $this->geUserDao()->getSearchSystemUsersCount($userSearchParamHolder);
    }

    /**
     * @param UserSearchFilterParams $userSearchParamHolder
     * @return User[]
     */
    public function searchSystemUsers(UserSearchFilterParams $userSearchParamHolder): array
    {
        return $this->geUserDao()->searchSystemUsers($userSearchParamHolder);
    }

    /**
     * @param int $userId
     * @param string $password
     * @return bool
     */
    public function isCurrentPassword(int $userId, string $password): bool
    {
        $user = $this->geUserDao()->getSystemUser($userId);

        if (!$user instanceof User || $user->getUserPassword() === null) {
            return false;
        }

        $hash = $user->getUserPassword();
        if ($this->checkPasswordHash($password, $hash)) {
            return true;
        } elseif ($this->checkForOldHash($password, $hash)) {
            return true;
        }

        return false;
    }

    /**
     * @param string $roleName
     * @param bool $includeInactive
     * @param bool $includeTerminated
     * @return Employee[]
     */
    public function getEmployeesByUserRole(
        string $roleName,
        bool $includeInactive = false,
        bool $includeTerminated = false
    ): array {
        return $this->geUserDao()->getEmployeesByUserRole($roleName, $includeInactive, $includeTerminated);
    }

    /**
     * @param UserCredential $credentials
     * @return User|null
     */
    public function getCredentials(UserCredential $credentials): ?User
    {
        $user = $this->geUserDao()->isExistingSystemUser($credentials);
        if ($user instanceof User) {
            $hash = $user->getUserPassword();
            if ($this->checkPasswordHash($credentials->getPassword(), $hash)) {
                return $user;
            } elseif ($this->checkForOldHash($credentials->getPassword(), $hash)) {
                // password matches, but in old format. Need to update hash
                $user->getDecorator()->setNonHashedPassword($credentials->getPassword());
                // The same password under a newer hash: nothing was changed,
                // so the user's tokens stay.
                return $this->saveUser($user, false);
            }
        }

        return null;
    }

    /**
     * Hash password for storage
     * @param string $password
     * @return string hashed password
     */
    private function hashPassword(string $password): string
    {
        return $this->getPasswordHasher()->hash($password);
    }

    /**
     * Checks if the password hash matches the password.
     * @param string $password
     * @param string $hash
     * @return bool
     */
    private function checkPasswordHash(string $password, string $hash): bool
    {
        return $this->getPasswordHasher()->verify($password, $hash);
    }

    /**
     * Check if password matches hash for hashes stored using older hash methods.
     *
     * @param string $password
     * @param string $hash
     * @return bool
     */
    private function checkForOldHash(string $password, string $hash): bool
    {
        return $hash == md5($password);
    }

    /**
     * @return int[]
     */
    public function getUndeletableUserIds(): array
    {
        $undeletableIds = [];
        $user = $this->getUserRoleManager()->getUser();
        if ($user instanceof User) {
            $undeletableIds[] = $user->getId();
        }
        if (Config::PRODUCT_MODE === Config::MODE_DEMO &&
            ($defaultAdminUser = $this->geUserDao()->getDefaultAdminUser()) instanceof User) {
            $undeletableIds[] = $defaultAdminUser->getId();
        }

        return $undeletableIds;
    }
}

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

namespace OrangeHRM\OAuth\Service;

use League\OAuth2\Server\Exception\OAuthServerException;
use OrangeHRM\Admin\Traits\Service\UserServiceTrait;
use OrangeHRM\Core\Traits\ServiceContainerTrait;
use OrangeHRM\Entity\EmployeeTerminationRecord;
use OrangeHRM\Entity\User;
use OrangeHRM\Framework\Services;
use OrangeHRM\OAuth\Scope\ScopeGatekeeperInterface;
use OrangeHRM\OAuth\Scope\ScopePolicy;

/**
 * Asked before a token is issued: is the person it would act as still entitled
 * to one, with these scopes?
 *
 * The client and the code or refresh token are the library's to check. Nothing
 * there looks at the person, so a disabled user's refresh token kept producing
 * access tokens, and a person the MCP settings exclude was still given a token
 * (OHRM5X-2698).
 */
class TokenGrantGuard
{
    use UserServiceTrait;
    use ServiceContainerTrait;

    /**
     * @param int $userId the person the token would act as
     * @param string[] $scopes the scopes the token would carry
     * @throws OAuthServerException when no token may be issued
     */
    public function assertMayReceive(int $userId, array $scopes): void
    {
        $user = $this->getUserService()->getSystemUser($userId);
        if (!self::isActive($user)) {
            throw OAuthServerException::invalidGrant('The user account is not active');
        }
        if ($this->refusesScopes($user->getId(), $user->getUserRole()->getId(), $scopes)) {
            throw OAuthServerException::accessDenied('The user may not be granted the requested scope');
        }
    }

    /**
     * Whether the feature that owns a requested scope turns this person away.
     * Asked on its own at the authorize step, where the person is signed in and
     * so known to be active.
     *
     * @param string[] $scopes
     */
    public function refusesScopes(?int $userId, ?int $userRoleId, array $scopes): bool
    {
        if (!ScopePolicy::grantsMcp($scopes)) {
            return false;
        }
        if ($userId === null || $userRoleId === null) {
            return true;
        }
        $gatekeeper = $this->getContainer()->has(Services::OAUTH_SCOPE_GATEKEEPER)
            ? $this->getContainer()->get(Services::OAUTH_SCOPE_GATEKEEPER)
            : null;

        return !$gatekeeper instanceof ScopeGatekeeperInterface
            || !$gatekeeper->permits(ScopePolicy::MCP_READ, $userId, $userRoleId);
    }

    /**
     * The same conditions a login must meet: the account exists, is enabled,
     * and belongs to an employee who has not been terminated.
     */
    private static function isActive(?User $user): bool
    {
        if (!$user instanceof User || $user->isDeleted() || !$user->getStatus()) {
            return false;
        }
        if ($user->getEmpNumber() === null) {
            return false;
        }
        return !$user->getEmployee()->getEmployeeTerminationRecord() instanceof EmployeeTerminationRecord;
    }
}

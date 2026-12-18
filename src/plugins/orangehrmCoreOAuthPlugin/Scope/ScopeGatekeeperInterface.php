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

namespace OrangeHRM\OAuth\Scope;

/**
 * Decides whether a person may be granted a scope at all.
 *
 * The OAuth server knows scopes and clients; it does not know the rules of the
 * feature a scope belongs to. The plugin that owns a scope registers one of
 * these under Services::OAUTH_SCOPE_GATEKEEPER, and the server asks it before
 * it shows consent and again before it issues a token.
 *
 * With no gatekeeper registered a guarded scope is refused, so a scope cannot
 * be handed out on an instance where nothing is there to answer for it.
 */
interface ScopeGatekeeperInterface
{
    /**
     * @param string $scope the scope asked for
     * @param int $userId the person the token would act as
     * @param int $userRoleId that person's user role
     */
    public function permits(string $scope, int $userId, int $userRoleId): bool;
}

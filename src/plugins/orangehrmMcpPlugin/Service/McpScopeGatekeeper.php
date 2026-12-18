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

namespace OrangeHRM\Mcp\Service;

use OrangeHRM\Mcp\Traits\Service\McpConfigPolicyTrait;
use OrangeHRM\OAuth\Scope\ScopeGatekeeperInterface;
use OrangeHRM\OAuth\Scope\ScopePolicy;

/**
 * Answers the OAuth server when it asks whether a person may be granted
 * mcp:read: only while MCP is switched on, and only for a user role the MCP
 * Configuration screen allows.
 *
 * The MCP endpoint asks the same question on every call. Asking it here as
 * well means a person it would turn away is never shown consent or handed a
 * token in the first place (OHRM5X-2698).
 */
class McpScopeGatekeeper implements ScopeGatekeeperInterface
{
    use McpConfigPolicyTrait;

    /**
     * @inheritDoc
     */
    public function permits(string $scope, int $userId, int $userRoleId): bool
    {
        return $scope === ScopePolicy::MCP_READ
            && $this->getMcpConfigPolicy()->mayConnect($userId, $userRoleId);
    }
}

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

namespace OrangeHRM\OAuth\Repository;

use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Entities\ScopeEntityInterface;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\Repositories\ScopeRepositoryInterface;
use OrangeHRM\OAuth\Dto\Entity\ClientEntity;
use OrangeHRM\OAuth\Dto\Entity\ScopeEntity;
use OrangeHRM\OAuth\Scope\ScopePolicy;
use OrangeHRM\OAuth\Service\TokenGrantGuard;

class ScopeRepository implements ScopeRepositoryInterface
{
    private ?TokenGrantGuard $grantGuard = null;

    public function setGrantGuard(TokenGrantGuard $grantGuard): void
    {
        $this->grantGuard = $grantGuard;
    }

    public function getScopeEntityByIdentifier($identifier): ?ScopeEntityInterface
    {
        if (!in_array($identifier, ScopePolicy::known(), true)) {
            return null;
        }
        return new ScopeEntity($identifier);
    }

    /**
     * Grants only the scopes the server knows. A scope that was not requested is
     * not added, so a client that asks for nothing receives a token with none,
     * which keeps its access as it was.
     *
     * mcp:read is granted to AI-assistant clients only. The authorize step refuses
     * the request first; this covers a client whose flag was turned off after its
     * code was issued.
     *
     * The person is looked at as well: an account disabled since consent gets no
     * token, and neither does one the feature that owns a scope turns away.
     *
     * @throws OAuthServerException when the client or the person may not have the token
     */
    public function finalizeScopes(
        array $scopes,
        $grantType,
        ClientEntityInterface $clientEntity,
        $userIdentifier = null
    ): array {
        $granted = array_values(array_filter(
            $scopes,
            static function (ScopeEntityInterface $scope): bool {
                return in_array($scope->getIdentifier(), ScopePolicy::known(), true);
            }
        ));

        $identifiers = array_map(
            static function (ScopeEntityInterface $scope): string {
                return $scope->getIdentifier();
            },
            $granted
        );
        $mcpAssistant = $clientEntity instanceof ClientEntity && $clientEntity->isMcpAssistant();
        if (ScopePolicy::withholdsMcp($mcpAssistant, $identifiers)) {
            throw OAuthServerException::invalidScope(ScopePolicy::MCP_READ);
        }
        if ($userIdentifier !== null) {
            ($this->grantGuard ??= new TokenGrantGuard())->assertMayReceive((int) $userIdentifier, $identifiers);
        }

        return $granted;
    }
}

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

namespace OrangeHRM\Tests\OAuth\Repository;

use League\OAuth2\Server\Entities\ClientEntityInterface;
use OrangeHRM\OAuth\Dto\Entity\ScopeEntity;
use OrangeHRM\OAuth\Repository\ScopeRepository;
use OrangeHRM\OAuth\Scope\ScopePolicy;
use OrangeHRM\Tests\Util\TestCase;

/**
 * @group OAuth
 * @group Repository
 */
class ScopeRepositoryGrantTest extends TestCase
{
    public function testTheKnownScopeIsRecognised(): void
    {
        $scope = (new ScopeRepository())->getScopeEntityByIdentifier(ScopePolicy::MCP_READ);

        $this->assertInstanceOf(ScopeEntity::class, $scope);
        $this->assertSame(ScopePolicy::MCP_READ, $scope->getIdentifier());
    }

    public function testAnUnknownScopeIsRejected(): void
    {
        $this->assertNull((new ScopeRepository())->getScopeEntityByIdentifier('admin:everything'));
    }

    /**
     * Only scopes the server knows are granted, so a client cannot ask its way
     * to a scope that does not exist.
     */
    public function testFinalizeGrantsOnlyTheKnownScopes(): void
    {
        $client = $this->getMockBuilder(ClientEntityInterface::class)->getMock();

        $granted = (new ScopeRepository())->finalizeScopes(
            [new ScopeEntity(ScopePolicy::MCP_READ), new ScopeEntity('admin:everything')],
            'authorization_code',
            $client
        );

        $this->assertSame([ScopePolicy::MCP_READ], array_map(
            static function (ScopeEntity $scope): string {
                return $scope->getIdentifier();
            },
            $granted
        ));
    }
}

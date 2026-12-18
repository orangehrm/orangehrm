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

use League\OAuth2\Server\Exception\OAuthServerException;
use OrangeHRM\OAuth\Dto\Entity\ClientEntity;
use OrangeHRM\OAuth\Dto\Entity\ScopeEntity;
use OrangeHRM\OAuth\Repository\ScopeRepository;
use OrangeHRM\OAuth\Scope\ScopePolicy;
use OrangeHRM\OAuth\Service\TokenGrantGuard;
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
        $client = $this->client(true);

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

    /**
     * A client whose AI-assistant flag is off gets no mcp:read token, even with
     * a code issued while the flag was still on (OHRM5X-2698).
     */
    public function testFinalizeRefusesMcpReadForAnOrdinaryClient(): void
    {
        try {
            (new ScopeRepository())->finalizeScopes(
                [new ScopeEntity(ScopePolicy::MCP_READ)],
                'authorization_code',
                $this->client(false)
            );
            $this->fail('mcp:read was granted to a client that is not an AI assistant');
        } catch (OAuthServerException $e) {
            $this->assertSame('invalid_scope', $e->getErrorType());
        }
    }

    public function testFinalizeLeavesAnOrdinaryClientWithoutScopesAlone(): void
    {
        $this->assertSame(
            [],
            (new ScopeRepository())->finalizeScopes([], 'authorization_code', $this->client(false))
        );
    }

    /**
     * At code exchange the person is known, so the guard is asked about them
     * with the scopes the token would carry. Its refusal stops the token.
     */
    public function testFinalizeAsksTheGuardAboutThePerson(): void
    {
        $guard = $this->getMockBuilder(TokenGrantGuard::class)->getMock();
        $guard->expects($this->once())
            ->method('assertMayReceive')
            ->with(9, [ScopePolicy::MCP_READ])
            ->willThrowException(OAuthServerException::accessDenied());

        $repository = new ScopeRepository();
        $repository->setGrantGuard($guard);

        $this->expectException(OAuthServerException::class);
        $repository->finalizeScopes(
            [new ScopeEntity(ScopePolicy::MCP_READ)],
            'authorization_code',
            $this->client(true),
            9
        );
    }

    private function client(bool $mcpAssistant): ClientEntity
    {
        $client = new ClientEntity(1, 'test_client', 'https://example.org/callback', false, 'Test client');
        $client->setMcpAssistant($mcpAssistant);
        return $client;
    }
}

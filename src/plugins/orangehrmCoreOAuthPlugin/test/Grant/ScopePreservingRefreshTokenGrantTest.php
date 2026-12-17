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

namespace OrangeHRM\Tests\OAuth\Grant;

use DateInterval;
use Defuse\Crypto\Crypto;
use League\OAuth2\Server\Entities\AccessTokenEntityInterface;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\Repositories\AccessTokenRepositoryInterface;
use League\OAuth2\Server\Repositories\ClientRepositoryInterface;
use League\OAuth2\Server\Repositories\RefreshTokenRepositoryInterface;
use League\OAuth2\Server\ResponseTypes\ResponseTypeInterface;
use OrangeHRM\OAuth\Dao\OAuthTokenDao;
use OrangeHRM\OAuth\Dto\CryptKey;
use OrangeHRM\OAuth\Dto\Entity\ClientEntity;
use OrangeHRM\OAuth\Grant\ScopePreservingRefreshTokenGrant;
use OrangeHRM\OAuth\Repository\ScopeRepository;
use OrangeHRM\OAuth\Scope\ScopePolicy;
use OrangeHRM\OAuth\Service\TokenGrantGuard;
use OrangeHRM\Tests\Util\TestCase;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Http\Message\ServerRequestInterface;

/**
 * @group OAuth
 * @group Grant
 */
class ScopePreservingRefreshTokenGrantTest extends TestCase
{
    private const ENCRYPTION_KEY = 'test-encryption-key';
    private const CLIENT_ROW_ID = 7;
    private const USER_ID = 1;

    /**
     * A client whose AI-assistant flag was turned off cannot refresh its way to
     * another mcp:read token. Nothing is issued and the old token is left alone
     * (OHRM5X-2698).
     */
    public function testAnOrdinaryClientCannotRefreshAnMcpReadToken(): void
    {
        $accessTokens = $this->getMockBuilder(AccessTokenRepositoryInterface::class)->getMock();
        $accessTokens->expects($this->never())->method('getNewToken');
        $accessTokens->expects($this->never())->method('revokeAccessToken');
        $response = $this->getMockBuilder(ResponseTypeInterface::class)->getMock();
        $response->expects($this->never())->method('setAccessToken');

        try {
            $this->grant(false, $accessTokens)->respondToAccessTokenRequest(
                $this->refreshRequest([ScopePolicy::MCP_READ]),
                $response,
                new DateInterval('PT30M')
            );
            $this->fail('mcp:read was refreshed for a client that is not an AI assistant');
        } catch (OAuthServerException $e) {
            $this->assertSame('invalid_scope', $e->getErrorType());
        }
    }

    public function testAnAssistantClientRefreshesItsMcpReadToken(): void
    {
        $response = $this->getMockBuilder(ResponseTypeInterface::class)->getMock();
        $response->expects($this->once())->method('setAccessToken');

        $this->grant(true, $this->issuingAccessTokens([ScopePolicy::MCP_READ]))->respondToAccessTokenRequest(
            $this->refreshRequest([ScopePolicy::MCP_READ]),
            $response,
            new DateInterval('PT30M')
        );
    }

    /**
     * The rule is about mcp:read only: a client that never had the scope
     * refreshes as before.
     */
    public function testAnOrdinaryClientRefreshesATokenWithNoScope(): void
    {
        $response = $this->getMockBuilder(ResponseTypeInterface::class)->getMock();
        $response->expects($this->once())->method('setAccessToken');

        $this->grant(false, $this->issuingAccessTokens([]))->respondToAccessTokenRequest(
            $this->refreshRequest([]),
            $response,
            new DateInterval('PT30M')
        );
    }

    /**
     * The person behind the token is asked about on every refresh, with the
     * scopes the new token would carry. When the guard refuses, nothing is
     * issued and the old token is left alone.
     */
    public function testARefreshIsRefusedWhenTheGuardTurnsThePersonAway(): void
    {
        $guard = $this->getMockBuilder(TokenGrantGuard::class)->getMock();
        $guard->expects($this->once())
            ->method('assertMayReceive')
            ->with(self::USER_ID, [ScopePolicy::MCP_READ])
            ->willThrowException(OAuthServerException::invalidGrant('The user account is not active'));

        $accessTokens = $this->getMockBuilder(AccessTokenRepositoryInterface::class)->getMock();
        $accessTokens->expects($this->never())->method('getNewToken');
        $accessTokens->expects($this->never())->method('revokeAccessToken');

        try {
            $this->grant(true, $accessTokens, $guard)->respondToAccessTokenRequest(
                $this->refreshRequest([ScopePolicy::MCP_READ]),
                $this->getMockBuilder(ResponseTypeInterface::class)->getMock(),
                new DateInterval('PT30M')
            );
            $this->fail('A token was refreshed for a person the guard refused');
        } catch (OAuthServerException $e) {
            $this->assertSame('invalid_grant', $e->getErrorType());
        }
    }

    /**
     * A refresh token is replaced each time it is used. One that comes back
     * after that is a copy, so the grant ends: every token this client holds
     * for this person is revoked, the ones issued since included.
     */
    public function testAReusedRefreshTokenEndsTheGrant(): void
    {
        $tokenDao = $this->getMockBuilder(OAuthTokenDao::class)->getMock();
        $tokenDao->expects($this->once())
            ->method('revokeTokensOfUsers')
            ->with([self::USER_ID], self::CLIENT_ROW_ID);

        $accessTokens = $this->getMockBuilder(AccessTokenRepositoryInterface::class)->getMock();
        $accessTokens->expects($this->never())->method('getNewToken');

        try {
            $this->grant(true, $accessTokens, null, true, $tokenDao)->respondToAccessTokenRequest(
                $this->refreshRequest([ScopePolicy::MCP_READ]),
                $this->getMockBuilder(ResponseTypeInterface::class)->getMock(),
                new DateInterval('PT30M')
            );
            $this->fail('A refresh token that had already been used was accepted');
        } catch (OAuthServerException $e) {
            $this->assertSame('invalid_request', $e->getErrorType());
        }
    }

    public function testAFreshRefreshTokenRevokesNothingElse(): void
    {
        $tokenDao = $this->getMockBuilder(OAuthTokenDao::class)->getMock();
        $tokenDao->expects($this->never())->method('revokeTokensOfUsers');

        $this->grant(true, $this->issuingAccessTokens([ScopePolicy::MCP_READ]), null, false, $tokenDao)
            ->respondToAccessTokenRequest(
                $this->refreshRequest([ScopePolicy::MCP_READ]),
                $this->getMockBuilder(ResponseTypeInterface::class)->getMock(),
                new DateInterval('PT30M')
            );
    }

    /**
     * @param string[] $expectedScopes scopes the new token must carry
     * @return AccessTokenRepositoryInterface&MockObject
     */
    private function issuingAccessTokens(array $expectedScopes): AccessTokenRepositoryInterface
    {
        $accessTokens = $this->getMockBuilder(AccessTokenRepositoryInterface::class)->getMock();
        $accessTokens->expects($this->once())
            ->method('getNewToken')
            ->with(
                $this->anything(),
                $this->callback(static function (array $scopes) use ($expectedScopes): bool {
                    $granted = [];
                    foreach ($scopes as $scope) {
                        $granted[] = $scope->getIdentifier();
                    }
                    return $granted === $expectedScopes;
                })
            )
            ->willReturn($this->getMockBuilder(AccessTokenEntityInterface::class)->getMock());
        return $accessTokens;
    }

    private function grant(
        bool $mcpAssistant,
        AccessTokenRepositoryInterface $accessTokens,
        ?TokenGrantGuard $guard = null,
        bool $refreshTokenAlreadyUsed = false,
        ?OAuthTokenDao $tokenDao = null
    ): ScopePreservingRefreshTokenGrant {
        $client = new ClientEntity(
            self::CLIENT_ROW_ID,
            'test_client',
            'https://example.org/callback',
            false,
            'Test client'
        );
        $client->setMcpAssistant($mcpAssistant);

        $clients = $this->getMockBuilder(ClientRepositoryInterface::class)->getMock();
        $clients->method('validateClient')->willReturn(true);
        $clients->method('getClientEntity')->willReturn($client);

        $refreshTokens = $this->getMockBuilder(RefreshTokenRepositoryInterface::class)->getMock();
        $refreshTokens->method('isRefreshTokenRevoked')->willReturn($refreshTokenAlreadyUsed);

        $grant = new ScopePreservingRefreshTokenGrant($refreshTokens);
        $grant->setClientRepository($clients);
        $grant->setAccessTokenRepository($accessTokens);
        $grant->setScopeRepository(new ScopeRepository());
        $grant->setEncryptionKey(self::ENCRYPTION_KEY);
        $grant->setPrivateKey(new CryptKey());
        // The person is the guard's to judge and has its own test; here it lets
        // everyone through unless a test says otherwise.
        $grant->setGrantGuard($guard ?? $this->getMockBuilder(TokenGrantGuard::class)->getMock());
        $grant->setTokenDao($tokenDao ?? $this->getMockBuilder(OAuthTokenDao::class)->getMock());
        return $grant;
    }

    /**
     * A refresh request that names no scope, so the old token's scopes apply.
     *
     * @param string[] $tokenScopes scopes of the token being refreshed
     */
    private function refreshRequest(array $tokenScopes): ServerRequestInterface
    {
        $refreshToken = Crypto::encryptWithPassword((string) json_encode([
            'client_id' => self::CLIENT_ROW_ID,
            'refresh_token_id' => 'refresh-token-id',
            'access_token_id' => 'access-token-id',
            'scopes' => $tokenScopes,
            'user_id' => self::USER_ID,
            'expire_time' => time() + 3600,
        ]), self::ENCRYPTION_KEY);

        $request = $this->getMockBuilder(ServerRequestInterface::class)->getMock();
        $request->method('getParsedBody')->willReturn([
            'grant_type' => 'refresh_token',
            'client_id' => 'test_client',
            'refresh_token' => $refreshToken,
        ]);
        return $request;
    }
}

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
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\Repositories\AccessTokenRepositoryInterface;
use League\OAuth2\Server\Repositories\AuthCodeRepositoryInterface;
use League\OAuth2\Server\Repositories\ClientRepositoryInterface;
use League\OAuth2\Server\Repositories\RefreshTokenRepositoryInterface;
use League\OAuth2\Server\ResponseTypes\ResponseTypeInterface;
use OrangeHRM\OAuth\Dao\OAuthTokenDao;
use OrangeHRM\OAuth\Dto\Entity\ClientEntity;
use OrangeHRM\OAuth\Grant\ReplayRevokingAuthCodeGrant;
use OrangeHRM\OAuth\Repository\ScopeRepository;
use OrangeHRM\Tests\Util\TestCase;
use Psr\Http\Message\ServerRequestInterface;

/**
 * @group OAuth
 * @group Grant
 */
class ReplayRevokingAuthCodeGrantTest extends TestCase
{
    private const ENCRYPTION_KEY = 'test-encryption-key';
    private const CLIENT_ROW_ID = 7;
    private const USER_ID = 3;

    /**
     * A code is redeemed once. A second attempt means a copy exists, so the
     * tokens the first attempt produced are revoked along with the refusal.
     */
    public function testARedeemedCodePresentedAgainEndsTheGrant(): void
    {
        $tokenDao = $this->getMockBuilder(OAuthTokenDao::class)->getMock();
        $tokenDao->expects($this->once())
            ->method('revokeTokensOfUsers')
            ->with([self::USER_ID], self::CLIENT_ROW_ID);

        try {
            $this->grant(true, $tokenDao)->respondToAccessTokenRequest(
                $this->codeRequest(),
                $this->getMockBuilder(ResponseTypeInterface::class)->getMock(),
                new DateInterval('PT30M')
            );
            $this->fail('A code that had already been redeemed was accepted');
        } catch (OAuthServerException $e) {
            $this->assertSame('Authorization code has been revoked', $e->getHint());
        }
    }

    /**
     * Any other refusal is just a refusal: a wrong verifier or a mistyped
     * redirect must not cost the person their working tokens.
     */
    public function testAnotherRefusalRevokesNothing(): void
    {
        $tokenDao = $this->getMockBuilder(OAuthTokenDao::class)->getMock();
        $tokenDao->expects($this->never())->method('revokeTokensOfUsers');

        $this->expectException(OAuthServerException::class);
        // The code is unused, and the request then fails for lack of the
        // redirect_uri the code was issued with.
        $this->grant(false, $tokenDao)->respondToAccessTokenRequest(
            $this->codeRequest(),
            $this->getMockBuilder(ResponseTypeInterface::class)->getMock(),
            new DateInterval('PT30M')
        );
    }

    private function grant(bool $codeAlreadyRedeemed, OAuthTokenDao $tokenDao): ReplayRevokingAuthCodeGrant
    {
        $client = new ClientEntity(
            self::CLIENT_ROW_ID,
            'test_client',
            'https://example.org/callback',
            false,
            'Test client'
        );
        $clients = $this->getMockBuilder(ClientRepositoryInterface::class)->getMock();
        $clients->method('getClientEntity')->willReturn($client);
        $clients->method('validateClient')->willReturn(true);

        $codes = $this->getMockBuilder(AuthCodeRepositoryInterface::class)->getMock();
        $codes->method('isAuthCodeRevoked')->willReturn($codeAlreadyRedeemed);

        $grant = new ReplayRevokingAuthCodeGrant(
            $codes,
            $this->getMockBuilder(RefreshTokenRepositoryInterface::class)->getMock(),
            new DateInterval('PT5M')
        );
        $grant->setClientRepository($clients);
        $grant->setAccessTokenRepository($this->getMockBuilder(AccessTokenRepositoryInterface::class)->getMock());
        $grant->setScopeRepository(new ScopeRepository());
        $grant->setEncryptionKey(self::ENCRYPTION_KEY);
        $grant->setTokenDao($tokenDao);
        return $grant;
    }

    private function codeRequest(): ServerRequestInterface
    {
        $code = Crypto::encryptWithPassword((string) json_encode([
            'client_id' => self::CLIENT_ROW_ID,
            'redirect_uri' => 'https://example.org/callback',
            'auth_code_id' => 'auth-code-id',
            'scopes' => [],
            'user_id' => self::USER_ID,
            'expire_time' => time() + 300,
            'code_challenge' => null,
            'code_challenge_method' => null,
        ]), self::ENCRYPTION_KEY);

        $request = $this->getMockBuilder(ServerRequestInterface::class)->getMock();
        $request->method('getParsedBody')->willReturn([
            'grant_type' => 'authorization_code',
            'client_id' => 'test_client',
            'code' => $code,
        ]);
        return $request;
    }
}

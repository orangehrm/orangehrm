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

namespace OrangeHRM\Tests\OAuth\Controller\OAuth2;

use Defuse\Crypto\Crypto;
use OrangeHRM\Config\Config;
use OrangeHRM\Core\Service\ConfigService;
use OrangeHRM\Entity\OAuthAccessToken;
use OrangeHRM\Entity\OAuthRefreshToken;
use OrangeHRM\Framework\Http\Request;
use OrangeHRM\Framework\Http\Response;
use OrangeHRM\Framework\Services;
use OrangeHRM\OAuth\Controller\OAuth2\RevokeController;
use OrangeHRM\OAuth\Dto\Entity\ClientEntity;
use OrangeHRM\OAuth\Repository\ClientRepository;
use OrangeHRM\Tests\Util\KernelTestCase;
use OrangeHRM\Tests\Util\TestDataService;

/**
 * Uses the token DAO's fixture: client 1 holds `access-user7-client1` and its
 * refresh token, client 2 holds `access-user7-client2`.
 *
 * @group OAuth
 * @group Controller
 */
class RevokeControllerTest extends KernelTestCase
{
    private const ENCRYPTION_KEY = '8kMlrMraTWsfTjZgGhBvdK6EAkR236X2JesFIMm/e1E=';
    private const TOKEN_ENCRYPTION_KEY = '9R8rdJTORQRWuSh3UbSAImWrFTU0Yd7RS+A4s+urPEM=';
    private const CLIENT_1 = 'a1b2c3d4e5f60718293a4b5c6d7e8f90';
    private const CLIENT_2 = '0f9e8d7c6b5a41322314a5b6c7d8e9f0';

    protected function setUp(): void
    {
        TestDataService::populate(
            Config::get(Config::PLUGINS_DIR) . '/orangehrmCoreOAuthPlugin/test/fixtures/OAuthTokenDaoTest.yaml'
        );
    }

    private function controller(): RevokeController
    {
        $configService = $this->getMockBuilder(ConfigService::class)->getMock();
        $configService->method('getOAuthEncryptionKey')->willReturn(self::ENCRYPTION_KEY);
        $configService->method('getOAuthTokenEncryptionKey')->willReturn(self::TOKEN_ENCRYPTION_KEY);
        $this->createKernelWithMockServices([Services::CONFIG_SERVICE => $configService]);

        return new RevokeController();
    }

    /**
     * @param array<string, string> $body
     */
    private function post(RevokeController $controller, array $body): Response
    {
        return $controller->handle(Request::create('/oauth2/revoke', 'POST', $body));
    }

    /** The access token as a client holds it. */
    private function accessToken(string $accessTokenId): string
    {
        return Crypto::encryptWithPassword($accessTokenId, self::TOKEN_ENCRYPTION_KEY);
    }

    /** The refresh token as a client holds it. */
    private function refreshToken(int $clientRowId, string $refreshTokenId, string $accessTokenId): string
    {
        return Crypto::encryptWithPassword((string) json_encode([
            'client_id' => $clientRowId,
            'refresh_token_id' => $refreshTokenId,
            'access_token_id' => $accessTokenId,
            'scopes' => [],
            'user_id' => 7,
            'expire_time' => time() + 3600,
        ]), self::ENCRYPTION_KEY);
    }

    /**
     * @return array{bool, bool} whether access token row and refresh token row are revoked
     */
    private function pairRevoked(int $rowId): array
    {
        $this->getEntityManager()->clear();
        return [
            TestDataService::fetchObject(OAuthAccessToken::class, $rowId)->isRevoked(),
            TestDataService::fetchObject(OAuthRefreshToken::class, $rowId)->isRevoked(),
        ];
    }

    /**
     * Handing back the refresh token ends the pair: it and the access token
     * issued with it. The person's tokens from another client are untouched.
     */
    public function testAClientRevokesItsRefreshToken(): void
    {
        $response = $this->post($this->controller(), [
            'client_id' => self::CLIENT_1,
            'token' => $this->refreshToken(1, 'refresh-user7-client1', 'access-user7-client1'),
            'token_type_hint' => 'refresh_token',
        ]);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('', (string) $response->getContent());
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertSame([true, true], $this->pairRevoked(1));
        $this->assertSame([false, false], $this->pairRevoked(2));
    }

    public function testAClientRevokesItsAccessToken(): void
    {
        $response = $this->post($this->controller(), [
            'client_id' => self::CLIENT_1,
            'token' => $this->accessToken('access-user7-client1'),
        ]);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame([true, true], $this->pairRevoked(1));
        $this->assertSame([false, false], $this->pairRevoked(2));
    }

    /**
     * A client cannot end another client's grant. It is told nothing either:
     * the answer is the same 200 a successful revocation gets.
     *
     * @dataProvider anotherClientsTokenProvider
     */
    public function testAClientCannotRevokeAnotherClientsToken(bool $asRefreshToken): void
    {
        $token = $asRefreshToken
            ? $this->refreshToken(2, 'refresh-user7-client2', 'access-user7-client2')
            : $this->accessToken('access-user7-client2');

        $response = $this->post($this->controller(), ['client_id' => self::CLIENT_1, 'token' => $token]);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame([false, false], $this->pairRevoked(2));
        $this->assertSame([false, false], $this->pairRevoked(1));
    }

    /**
     * @return array<string, array{bool}>
     */
    public function anotherClientsTokenProvider(): array
    {
        return ['refresh token' => [true], 'access token' => [false]];
    }

    public function testAnUnknownTokenIsAnsweredLikeARevokedOne(): void
    {
        $response = $this->post($this->controller(), ['client_id' => self::CLIENT_1, 'token' => 'not-a-token']);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame([false, false], $this->pairRevoked(1));
    }

    public function testAnUnknownClientIsRefused(): void
    {
        $response = $this->post($this->controller(), [
            'client_id' => 'no-such-client',
            'token' => $this->accessToken('access-user7-client1'),
        ]);

        $this->assertSame(401, $response->getStatusCode());
        $this->assertSame('invalid_client', json_decode((string) $response->getContent(), true)['error']);
        $this->assertSame([false, false], $this->pairRevoked(1));
    }

    public function testARequestWithNoClientIsRefused(): void
    {
        $response = $this->post($this->controller(), ['token' => $this->accessToken('access-user7-client1')]);

        $this->assertSame(401, $response->getStatusCode());
        $this->assertSame([false, false], $this->pairRevoked(1));
    }

    public function testARequestWithNoTokenIsRefused(): void
    {
        $response = $this->post($this->controller(), ['client_id' => self::CLIENT_1]);

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame('invalid_request', json_decode((string) $response->getContent(), true)['error']);
    }

    /**
     * A confidential client has a secret, so its id alone is not enough to
     * revoke on its behalf.
     *
     * @dataProvider confidentialClientProvider
     */
    public function testAConfidentialClientMustProveItself(bool $secretIsRight, int $status, bool $revoked): void
    {
        $controller = $this->controller();
        $clients = $this->getMockBuilder(ClientRepository::class)->getMock();
        $clients->method('getClientEntity')->willReturn(
            new ClientEntity(1, self::CLIENT_1, 'https://assistant.example.com/callback', true, 'Assistant')
        );
        $clients->method('validateClient')->with(self::CLIENT_1, 'the-secret', null)->willReturn($secretIsRight);
        $controller->setClientRepository($clients);

        $response = $this->post($controller, [
            'client_id' => self::CLIENT_1,
            'client_secret' => 'the-secret',
            'token' => $this->accessToken('access-user7-client1'),
        ]);

        $this->assertSame($status, $response->getStatusCode());
        $this->assertSame([$revoked, $revoked], $this->pairRevoked(1));
    }

    /**
     * @return array<string, array{bool, int, bool}>
     */
    public function confidentialClientProvider(): array
    {
        return [
            'right secret' => [true, 200, true],
            'wrong secret' => [false, 401, false],
        ];
    }
}

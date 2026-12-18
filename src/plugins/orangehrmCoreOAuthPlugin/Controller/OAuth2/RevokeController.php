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

namespace OrangeHRM\OAuth\Controller\OAuth2;

use Defuse\Crypto\Crypto;
use OrangeHRM\Core\Controller\AbstractController;
use OrangeHRM\Core\Controller\PublicControllerInterface;
use OrangeHRM\Core\Traits\Service\ConfigServiceTrait;
use OrangeHRM\Entity\OAuthAccessToken;
use OrangeHRM\Framework\Http\Request;
use OrangeHRM\Framework\Http\Response;
use OrangeHRM\OAuth\Dao\OAuthTokenDao;
use OrangeHRM\OAuth\Repository\ClientRepository;
use Throwable;

/**
 * Token revocation (RFC 7009): a client hands back a token it no longer wants,
 * for instance when the person disconnects the assistant.
 *
 * The client says which it is with `client_id`; a confidential client must also
 * prove it with its secret, in the body or as HTTP Basic. An access token or a
 * refresh token may be given. Either way the pair goes: the access token and the
 * refresh token issued with it.
 *
 * As the RFC asks, a token that is unknown, already dead or not this client's
 * gets the same 200 as one that was revoked, so the endpoint says nothing about
 * tokens the caller does not own.
 */
class RevokeController extends AbstractController implements PublicControllerInterface
{
    use ConfigServiceTrait;

    private ?OAuthTokenDao $tokenDao = null;
    private ?ClientRepository $clientRepository = null;

    public function setTokenDao(OAuthTokenDao $tokenDao): void
    {
        $this->tokenDao = $tokenDao;
    }

    public function setClientRepository(ClientRepository $clientRepository): void
    {
        $this->clientRepository = $clientRepository;
    }

    private function getTokenDao(): OAuthTokenDao
    {
        return $this->tokenDao ??= new OAuthTokenDao();
    }

    private function getClientRepository(): ClientRepository
    {
        return $this->clientRepository ??= new ClientRepository();
    }

    /**
     * @inheritDoc
     */
    public function handle(Request $request)
    {
        $clientId = (string) ($request->getUser() ?? $request->request->get('client_id', ''));
        $clientSecret = $request->getUser() !== null
            ? $request->getPassword()
            : $request->request->get('client_secret');

        $client = $clientId === '' ? null : $this->getClientRepository()->getClientEntity($clientId);
        if (
            $client === null
            || ($client->isConfidential()
                && !$this->getClientRepository()->validateClient($clientId, $clientSecret, null))
        ) {
            return $this->respond(Response::HTTP_UNAUTHORIZED, [
                'error' => 'invalid_client',
                'error_description' => 'Client authentication failed',
            ]);
        }

        $token = (string) $request->request->get('token', '');
        if ($token === '') {
            return $this->respond(Response::HTTP_BAD_REQUEST, [
                'error' => 'invalid_request',
                'error_description' => 'The `token` parameter is required',
            ]);
        }

        $accessTokenId = $this->accessTokenIdBehind($token, (int) $client->getIdentifier());
        if ($accessTokenId !== null) {
            $this->getTokenDao()->revokeAccessTokenAndItsRefreshTokens($accessTokenId);
        }

        return $this->respond(Response::HTTP_OK, null);
    }

    /**
     * Reads the token as a refresh token, then as an access token, and returns
     * the access token it stands for if it was issued to this client.
     */
    private function accessTokenIdBehind(string $token, int $clientRowId): ?string
    {
        try {
            $payload = json_decode(
                Crypto::decryptWithPassword($token, $this->getConfigService()->getOAuthEncryptionKey()),
                true
            );
            if (is_array($payload) && isset($payload['access_token_id'], $payload['client_id'])) {
                return (int) $payload['client_id'] === $clientRowId ? (string) $payload['access_token_id'] : null;
            }
        } catch (Throwable $e) {
            // Not a refresh token; it may be an access token.
        }

        try {
            $accessTokenId = Crypto::decryptWithPassword(
                $token,
                $this->getConfigService()->getOAuthTokenEncryptionKey()
            );
            $accessToken = $this->getTokenDao()->getAccessToken($accessTokenId);
            if ($accessToken instanceof OAuthAccessToken && $accessToken->getClientId() === $clientRowId) {
                return $accessTokenId;
            }
        } catch (Throwable $e) {
            // Not a token this server issued.
        }

        return null;
    }

    /**
     * @param array<string, string>|null $body
     */
    private function respond(int $status, ?array $body): Response
    {
        $response = $this->getResponse();
        $response->setStatusCode($status);
        $response->headers->set('Cache-Control', 'no-store');
        $response->headers->set('Pragma', 'no-cache');
        if ($body !== null) {
            $response->headers->set('Content-Type', 'application/json');
            $response->setContent((string) json_encode($body));
        }
        return $response;
    }
}

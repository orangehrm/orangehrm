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

namespace OrangeHRM\OAuth\Grant;

use DateInterval;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\Grant\RefreshTokenGrant;
use League\OAuth2\Server\ResponseTypes\ResponseTypeInterface;
use OrangeHRM\OAuth\Dao\OAuthTokenDao;
use OrangeHRM\OAuth\Dto\Entity\ClientEntity;
use OrangeHRM\OAuth\Scope\ScopePolicy;
use OrangeHRM\OAuth\Service\TokenGrantGuard;
use Psr\Http\Message\ServerRequestInterface;
use Throwable;

/**
 * The library's refresh grant, with one rule added: a token granted mcp:read
 * keeps it on refresh, even when the client asks for less (R-27).
 *
 * The library lets a refresh narrow scopes, and "no scope" means full access,
 * so a read-only token could otherwise be refreshed into an unrestricted one.
 * Here the requested scope is replaced with the original one whenever it would
 * drop mcp:read, and the library then applies its usual checks to that list.
 *
 * A second rule: mcp:read is refreshed for AI-assistant clients only, so turning
 * the flag off ends the client's read-only tokens at their next refresh.
 *
 * A third: the person behind the token is looked at again. A disabled or
 * terminated user gets no new token, and neither does one the feature that owns
 * the scope now turns away.
 *
 * A fourth: a refresh token presented after it was replaced ends the grant. Only
 * a copy is ever presented twice, so the tokens issued to that client for that
 * person are revoked, the newer ones included.
 */
class ScopePreservingRefreshTokenGrant extends RefreshTokenGrant
{
    /** The hint the library gives when a refresh token has already been used. */
    private const REUSED = 'Token has been revoked';

    private ?TokenGrantGuard $grantGuard = null;
    private ?OAuthTokenDao $tokenDao = null;

    public function setGrantGuard(TokenGrantGuard $grantGuard): void
    {
        $this->grantGuard = $grantGuard;
    }

    public function setTokenDao(OAuthTokenDao $tokenDao): void
    {
        $this->tokenDao = $tokenDao;
    }

    /**
     * @inheritDoc
     */
    public function respondToAccessTokenRequest(
        ServerRequestInterface $request,
        ResponseTypeInterface $responseType,
        DateInterval $accessTokenTTL
    ) {
        $client = $this->validateClient($request);
        $oldRefreshToken = $this->validateOldRefreshToken($request, $client->getIdentifier());

        $requested = (string) $this->getRequestParameter(
            'scope',
            $request,
            implode(' ', $oldRefreshToken['scopes'])
        );
        $requestedScopes = $requested === '' ? [] : explode(' ', $requested);
        $kept = ScopePolicy::preserveOnRefresh($oldRefreshToken['scopes'], $requestedScopes);

        $mcpAssistant = $client instanceof ClientEntity && $client->isMcpAssistant();
        if (ScopePolicy::withholdsMcp($mcpAssistant, $kept)) {
            throw OAuthServerException::invalidScope(ScopePolicy::MCP_READ);
        }

        ($this->grantGuard ??= new TokenGrantGuard())->assertMayReceive((int) $oldRefreshToken['user_id'], $kept);

        if ($kept !== $requestedScopes) {
            $body = (array) $request->getParsedBody();
            $body['scope'] = implode(' ', $kept);
            $request = $request->withParsedBody($body);
        }

        return parent::respondToAccessTokenRequest($request, $responseType, $accessTokenTTL);
    }

    /**
     * @inheritDoc
     */
    protected function validateOldRefreshToken(ServerRequestInterface $request, $clientId)
    {
        try {
            return parent::validateOldRefreshToken($request, $clientId);
        } catch (OAuthServerException $e) {
            if ($e->getHint() === self::REUSED) {
                $this->revokeGrantOf($request);
            }
            throw $e;
        }
    }

    private function revokeGrantOf(ServerRequestInterface $request): void
    {
        try {
            $payload = json_decode(
                $this->decrypt((string) $this->getRequestParameter('refresh_token', $request, '')),
                true
            );
            if (isset($payload['user_id'], $payload['client_id'])) {
                ($this->tokenDao ??= new OAuthTokenDao())
                    ->revokeTokensOfUsers([(int) $payload['user_id']], (int) $payload['client_id']);
            }
        } catch (Throwable $e) {
            // The refusal stands either way; a token that cannot be read names nobody.
        }
    }
}

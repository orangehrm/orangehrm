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
use OrangeHRM\OAuth\Dto\Entity\ClientEntity;
use OrangeHRM\OAuth\Scope\ScopePolicy;
use Psr\Http\Message\ServerRequestInterface;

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
 */
class ScopePreservingRefreshTokenGrant extends RefreshTokenGrant
{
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

        if ($kept !== $requestedScopes) {
            $body = (array) $request->getParsedBody();
            $body['scope'] = implode(' ', $kept);
            $request = $request->withParsedBody($body);
        }

        return parent::respondToAccessTokenRequest($request, $responseType, $accessTokenTTL);
    }
}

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
use League\OAuth2\Server\Grant\AuthCodeGrant;
use League\OAuth2\Server\ResponseTypes\ResponseTypeInterface;
use OrangeHRM\OAuth\Dao\OAuthTokenDao;
use Psr\Http\Message\ServerRequestInterface;
use Throwable;

/**
 * The library's authorization-code grant, with one rule added: a code presented
 * a second time ends the grant it started.
 *
 * The library refuses the second attempt but leaves the tokens from the first
 * in place. A code is only ever redeemed twice when someone else has a copy of
 * it, and there is no telling which of the two was the client, so the tokens
 * issued to that client for that person are revoked (RFC 6749, section 4.1.2).
 */
class ReplayRevokingAuthCodeGrant extends AuthCodeGrant
{
    /** The hint the library gives when a code has already been used. */
    private const REPLAYED = 'Authorization code has been revoked';

    private ?OAuthTokenDao $tokenDao = null;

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
        try {
            return parent::respondToAccessTokenRequest($request, $responseType, $accessTokenTTL);
        } catch (OAuthServerException $e) {
            if ($e->getHint() === self::REPLAYED) {
                $this->revokeGrantStartedBy($request);
            }
            throw $e;
        }
    }

    private function revokeGrantStartedBy(ServerRequestInterface $request): void
    {
        try {
            $payload = json_decode($this->decrypt((string) $this->getRequestParameter('code', $request, '')), true);
            if (isset($payload['user_id'], $payload['client_id'])) {
                ($this->tokenDao ??= new OAuthTokenDao())
                    ->revokeTokensOfUsers([(int) $payload['user_id']], (int) $payload['client_id']);
            }
        } catch (Throwable $e) {
            // The refusal stands either way; a code that cannot be read names nobody.
        }
    }
}

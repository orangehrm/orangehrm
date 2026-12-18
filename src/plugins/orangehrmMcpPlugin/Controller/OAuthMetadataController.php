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

namespace OrangeHRM\Mcp\Controller;

use OrangeHRM\Core\Controller\AbstractController;
use OrangeHRM\Core\Controller\PublicControllerInterface;
use OrangeHRM\Framework\Http\Request;
use OrangeHRM\Framework\Http\Response;
use OrangeHRM\OAuth\Scope\ScopePolicy;

/**
 * RFC 9728 protected-resource metadata and RFC 8414 authorization-server
 * metadata. Without these an MCP client cannot discover how to authenticate and
 * the connection fails before any JSON-RPC is exchanged.
 *
 * The issuer is the app origin: the host plus whatever path OrangeHRM is
 * mounted at (`https://host/web/index.php`). An issuer with a path gives an MCP
 * client three places to look for the authorization-server metadata, in this
 * order (MCP authorization spec, 2025-06-18 onwards):
 *
 *   1. https://host/.well-known/oauth-authorization-server/web/index.php
 *   2. https://host/.well-known/openid-configuration/web/index.php
 *   3. https://host/web/index.php/.well-known/openid-configuration
 *
 * The first two are on the host root, which OrangeHRM cannot answer when it is
 * mounted on a path. The third is inside the application, so openIdConfiguration()
 * serves it and no web-server rule is needed. An issuer at the bare host (the
 * earlier design) is only ever looked up on the host root.
 *
 * X-Forwarded-* is honoured so installs behind a reverse proxy advertise the
 * public URL rather than the internal one.
 *
 * Not cached anywhere (`no-store`). The URLs are built from the caller's own
 * forwarded headers, so a response genuinely varies by requester. A shared
 * cache stores it under a key that ignores those headers, which is how one
 * crafted request ends up telling every later client that the token endpoint
 * is on a host the attacker chose. `private` would keep it out of shared caches
 * but still relies on the browser cache being used only by its requester;
 * `no-store` removes that argument. Discovery is fetched once per connection,
 * so the cost is a few small requests.
 */
class OAuthMetadataController extends AbstractController implements PublicControllerInterface
{
    public const MCP_RESOURCE_PATH = '/api/mcp';
    public const PROTECTED_RESOURCE_PATH = '/.well-known/oauth-protected-resource';
    public const AUTHORIZATION_SERVER_PATH = '/.well-known/oauth-authorization-server';
    public const OPENID_CONFIGURATION_PATH = '/.well-known/openid-configuration';
    public const JWKS_PATH = '/.well-known/jwks';

    public function protectedResource(Request $request): Response
    {
        return $this->json([
            'resource' => self::getAppOrigin($request) . self::MCP_RESOURCE_PATH,
            'authorization_servers' => [self::getAppOrigin($request)],
            'bearer_methods_supported' => ['header'],
            'scopes_supported' => ScopePolicy::known(),
            'resource_name' => 'OrangeHRM MCP',
        ]);
    }

    public function authorizationServer(Request $request): Response
    {
        return $this->json($this->authorizationServerMetadata($request));
    }

    /**
     * The same metadata at the one discovery location a client can reach inside
     * the application (see the class comment).
     *
     * That location is defined by OpenID Connect Discovery, and clients validate
     * what they find there as an OpenID document, which has three required
     * fields beyond RFC 8414. OrangeHRM is not an OpenID provider and issues no
     * ID tokens, so they carry the values that say the least: an empty key set,
     * the one subject type, and the algorithm the OpenID specification requires
     * every provider to list.
     */
    public function openIdConfiguration(Request $request): Response
    {
        return $this->json($this->authorizationServerMetadata($request) + [
            'jwks_uri' => self::getAppOrigin($request) . self::JWKS_PATH,
            'subject_types_supported' => ['public'],
            'id_token_signing_alg_values_supported' => ['RS256'],
        ]);
    }

    /**
     * An empty key set, so `jwks_uri` names something that answers. No ID
     * tokens are signed, so there are no keys to publish.
     */
    public function jwks(): Response
    {
        return $this->json(['keys' => []]);
    }

    /**
     * @return array<string,mixed>
     */
    private function authorizationServerMetadata(Request $request): array
    {
        $appOrigin = self::getAppOrigin($request);

        return [
            // Must equal the value advertised in the protected-resource document:
            // a client derives the discovery URLs from it and compares the two.
            'issuer' => $appOrigin,
            'authorization_endpoint' => $appOrigin . '/oauth2/authorize',
            'token_endpoint' => $appOrigin . '/oauth2/token',
            'revocation_endpoint' => $appOrigin . '/oauth2/revoke',
            'revocation_endpoint_auth_methods_supported' => ['client_secret_basic', 'client_secret_post', 'none'],
            'response_types_supported' => ['code'],
            'scopes_supported' => ScopePolicy::known(),
            'response_modes_supported' => ['query'],
            'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'token_endpoint_auth_methods_supported' => ['client_secret_basic', 'client_secret_post', 'none'],
            'code_challenge_methods_supported' => ['S256'],
        ];
    }

    /**
     * Origin plus the subpath OrangeHRM is mounted at.
     */
    public static function getAppOrigin(Request $request): string
    {
        return rtrim(self::getHostOrigin($request) . $request->getBaseUrl(), '/');
    }

    /**
     * Scheme and host only, proxy headers honoured.
     */
    public static function getHostOrigin(Request $request): string
    {
        $forwardedProto = $request->headers->get('X-Forwarded-Proto');
        $scheme = $forwardedProto !== null && $forwardedProto !== ''
            ? trim(explode(',', $forwardedProto)[0])
            : $request->getScheme();

        $forwardedHost = $request->headers->get('X-Forwarded-Host');
        $host = $forwardedHost !== null && $forwardedHost !== ''
            ? trim(explode(',', $forwardedHost)[0])
            : $request->getHttpHost();

        return $scheme . '://' . $host;
    }

    private function json(array $data): Response
    {
        $response = $this->getResponse();
        $response->setStatusCode(Response::HTTP_OK);
        $response->headers->set('Content-Type', 'application/json');
        $response->headers->set('Cache-Control', 'no-store');
        $response->setContent(json_encode($data, JSON_UNESCAPED_SLASHES));
        return $response;
    }
}

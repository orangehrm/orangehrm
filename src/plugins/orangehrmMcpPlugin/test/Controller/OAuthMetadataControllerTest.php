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

namespace OrangeHRM\Tests\Mcp\Controller;

use OrangeHRM\Framework\Http\Request;
use OrangeHRM\Mcp\Controller\OAuthMetadataController;
use OrangeHRM\OAuth\Scope\ScopePolicy;
use OrangeHRM\Tests\Util\KernelTestCase;

/**
 * The two RFC documents an MCP client reads before it can authenticate at all.
 *
 * @group Mcp
 * @group Controller
 */
class OAuthMetadataControllerTest extends KernelTestCase
{
    protected function setUp(): void
    {
        $this->createKernelWithMockServices([]);
    }

    private function request(array $server = []): Request
    {
        return Request::create('/.well-known/oauth-authorization-server', 'GET', [], [], [], $server);
    }

    /**
     * These URLs are built from the caller's own forwarded headers, so the
     * response varies by requester. Nothing may store it: a shared cache keys
     * it without those headers, and `private` would still rely on the browser
     * cache being used only by its requester (M-05 / R-10).
     */
    public function testDiscoveryIsNotStoredAnywhere(): void
    {
        $header = (new OAuthMetadataController())
            ->authorizationServer($this->request())
            ->headers->get('Cache-Control');

        // The framework appends `private` to a header without `public`; no-store
        // is the directive that forbids storage, and it must be present.
        $this->assertStringContainsString('no-store', $header);
        $this->assertStringNotContainsString('public', $header);
    }

    public function testProtectedResourceDocumentIsNotStoredAnywhere(): void
    {
        $header = (new OAuthMetadataController())
            ->protectedResource($this->request())
            ->headers->get('Cache-Control');

        // The framework appends `private` to a header without `public`; no-store
        // is the directive that forbids storage, and it must be present.
        $this->assertStringContainsString('no-store', $header);
        $this->assertStringNotContainsString('public', $header);
    }

    /**
     * The behaviour that makes the header matter: the document is shaped by
     * headers the caller sets. Pinned so that if the origin ever becomes
     * request-independent, whoever makes that change sees this test and can
     * revisit the caching decision along with it.
     */
    public function testForwardedHeadersShapeTheAdvertisedEndpoints(): void
    {
        $response = (new OAuthMetadataController())->authorizationServer($this->request([
            'HTTP_X_FORWARDED_HOST' => 'elsewhere.example',
            'HTTP_X_FORWARDED_PROTO' => 'https',
        ]));

        $document = json_decode($response->getContent(), true);
        $this->assertSame('https://elsewhere.example', $document['issuer']);
        $this->assertStringStartsWith('https://elsewhere.example', $document['token_endpoint']);
    }

    /**
     * A request as it arrives at an instance mounted on a path, which is the
     * common hosted shape: https://hr.example.com/hr/web/index.php/...
     */
    private function subpathRequest(string $path): Request
    {
        return Request::create('/hr/web/index.php' . $path, 'GET', [], [], [], [
            'HTTP_HOST' => 'hr.example.com',
            'HTTPS' => 'on',
            'SERVER_PORT' => 443,
            'SCRIPT_NAME' => '/hr/web/index.php',
            'SCRIPT_FILENAME' => '/var/www/hr/web/index.php',
        ]);
    }

    /**
     * The issuer carries the application path. That is what gives a client a
     * discovery URL inside the application; an issuer at the bare host is only
     * ever looked up on the host root, which a subpath install cannot answer
     * without a web-server rule.
     */
    public function testTheAuthorizationServerIsTheApplicationNotTheBareHost(): void
    {
        $controller = new OAuthMetadataController();
        $app = 'https://hr.example.com/hr/web/index.php';

        $resource = json_decode(
            $controller->protectedResource($this->subpathRequest('/.well-known/oauth-protected-resource'))->getContent(),
            true
        );
        $metadata = json_decode(
            $controller->openIdConfiguration($this->subpathRequest('/.well-known/openid-configuration'))->getContent(),
            true
        );

        $this->assertSame([$app], $resource['authorization_servers']);
        $this->assertSame($app . '/api/mcp', $resource['resource']);
        // The client compares these two, so they must be the same string.
        $this->assertSame($resource['authorization_servers'][0], $metadata['issuer']);
        $this->assertSame($app . '/oauth2/authorize', $metadata['authorization_endpoint']);
        $this->assertSame($app . '/oauth2/token', $metadata['token_endpoint']);
        $this->assertSame($app . '/oauth2/revoke', $metadata['revocation_endpoint']);
    }

    /**
     * Clients validate what they find at the OpenID location as an OpenID
     * document, and refuse one without these fields or without S256.
     */
    public function testTheOpenIdDocumentCarriesTheFieldsAClientRequires(): void
    {
        $controller = new OAuthMetadataController();
        $document = json_decode(
            $controller->openIdConfiguration($this->subpathRequest('/.well-known/openid-configuration'))->getContent(),
            true
        );

        $this->assertSame('https://hr.example.com/hr/web/index.php/.well-known/jwks', $document['jwks_uri']);
        $this->assertSame(['public'], $document['subject_types_supported']);
        $this->assertSame(['RS256'], $document['id_token_signing_alg_values_supported']);
        $this->assertSame(['code'], $document['response_types_supported']);
        $this->assertContains('S256', $document['code_challenge_methods_supported']);
        $this->assertSame(
            json_decode($controller->authorizationServer($this->subpathRequest('/x'))->getContent(), true),
            array_diff_key($document, array_flip([
                'jwks_uri',
                'subject_types_supported',
                'id_token_signing_alg_values_supported',
            ]))
        );
    }

    /**
     * No ID tokens are signed, so the key set is empty -- but it has to be a
     * key set, because the OpenID document names it.
     */
    public function testTheKeySetIsEmpty(): void
    {
        $this->assertSame('{"keys":[]}', (new OAuthMetadataController())->jwks()->getContent());
    }

    /**
     * The published scopes are the ones the consent screen will actually grant.
     * A duplicated array key used to publish an empty list here.
     */
    public function testTheMetadataPublishesTheKnownScopes(): void
    {
        $document = json_decode(
            (new OAuthMetadataController())->authorizationServer($this->request())->getContent(),
            true
        );

        $this->assertSame(ScopePolicy::known(), $document['scopes_supported']);
        $this->assertNotEmpty($document['scopes_supported']);
    }
}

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

namespace OrangeHRM\Tests\Mcp\Service;

use OrangeHRM\Mcp\Service\McpHealthCheck;
use PHPUnit\Framework\TestCase;

/**
 * @group Mcp
 * @group Service
 */
class McpHealthCheckTest extends TestCase
{
    private function result(string $status): array
    {
        return ['name' => 'check', 'status' => $status, 'message' => ''];
    }

    public function testReadyWhenEverythingPasses(): void
    {
        $this->assertTrue(McpHealthCheck::isReady([
            $this->result(McpHealthCheck::STATUS_PASS),
            $this->result(McpHealthCheck::STATUS_PASS),
        ]));
    }

    /**
     * A skip is not a failure. The OpenAPI document is enrichment -- an
     * instance without one still serves every tool, with thinner descriptions
     * -- so telling an administrator they are not ready would be wrong.
     */
    public function testSkipsDoNotBlockReadiness(): void
    {
        $this->assertTrue(McpHealthCheck::isReady([
            $this->result(McpHealthCheck::STATUS_PASS),
            $this->result(McpHealthCheck::STATUS_SKIP),
        ]));
    }

    public function testOneFailureIsEnoughToBlock(): void
    {
        $this->assertFalse(McpHealthCheck::isReady([
            $this->result(McpHealthCheck::STATUS_PASS),
            $this->result(McpHealthCheck::STATUS_FAIL),
            $this->result(McpHealthCheck::STATUS_PASS),
        ]));
    }

    /**
     * Nothing to check means nothing is known to be broken, which is the same
     * answer the screen gives before its first load.
     */
    public function testEmptyResultsAreReady(): void
    {
        $this->assertTrue(McpHealthCheck::isReady([]));
    }

    private function documentsAt(array $responses): McpHealthCheck
    {
        return new McpHealthCheck(null, static function (string $url) use ($responses): ?array {
            return $responses[$url] ?? null;
        });
    }

    private const MCP_URL = 'https://hr.example.com/hr/web/index.php/api/mcp';
    private const APP = 'https://hr.example.com/hr/web/index.php';

    /**
     * What a subpath install serves by itself: the protected-resource document
     * beside the MCP endpoint, and the metadata under the application path.
     * Nothing answers on the host root.
     */
    private function goodDocuments(string $app = self::APP): array
    {
        return [
            $app . '/.well-known/oauth-protected-resource' => [
                'status' => 200,
                'body' => json_encode(['resource' => $app . '/api/mcp', 'authorization_servers' => [$app]]),
            ],
            $app . '/.well-known/openid-configuration' => [
                'status' => 200,
                'body' => json_encode(['authorization_endpoint' => $app . '/oauth2/authorize']),
            ],
        ];
    }

    /**
     * The point of the app-path issuer: a subpath install passes with nothing
     * at all on the host root, because the third place a client looks is
     * inside the application.
     */
    public function testDiscoveryPassesForASubpathInstallWithNothingOnTheHostRoot(): void
    {
        $result = $this->documentsAt($this->goodDocuments())->checkDiscovery(self::MCP_URL);

        $this->assertSame('pass', $result['status']);
        $this->assertStringContainsString(self::APP . '/.well-known/openid-configuration', $result['message']);
    }

    public function testDiscoveryPassesWhenTheHostRootAnswersInstead(): void
    {
        $responses = $this->goodDocuments();
        unset($responses[self::APP . '/.well-known/openid-configuration']);
        $responses['https://hr.example.com/.well-known/oauth-authorization-server/hr/web/index.php'] = [
            'status' => 200,
            'body' => json_encode(['authorization_endpoint' => self::APP . '/oauth2/authorize']),
        ];

        $this->assertSame('pass', $this->documentsAt($responses)->checkDiscovery(self::MCP_URL)['status']);
    }

    public function testDiscoveryPassesForAnInstallAtTheHostRoot(): void
    {
        $origin = 'https://hr.example.com';
        $responses = [
            $origin . '/.well-known/oauth-protected-resource' => [
                'status' => 200,
                'body' => json_encode(['authorization_servers' => [$origin]]),
            ],
            $origin . '/.well-known/oauth-authorization-server' => [
                'status' => 200,
                'body' => json_encode(['authorization_endpoint' => $origin . '/oauth2/authorize']),
            ],
        ];

        $this->assertSame('pass', $this->documentsAt($responses)->checkDiscovery($origin . '/api/mcp')['status']);
    }

    public function testDiscoveryFailsAndNamesTheProtectedResourceDocumentWhenItIsMissing(): void
    {
        $responses = $this->goodDocuments();
        unset($responses[self::APP . '/.well-known/oauth-protected-resource']);
        $result = $this->documentsAt($responses)->checkDiscovery(self::MCP_URL);

        $this->assertSame('fail', $result['status']);
        $this->assertStringContainsString(self::APP . '/.well-known/oauth-protected-resource', $result['message']);
        $this->assertStringContainsString('could not be reached', $result['message']);
    }

    public function testDiscoveryFailsAndListsEveryPlaceTriedForTheSignInDetails(): void
    {
        $responses = $this->goodDocuments();
        unset($responses[self::APP . '/.well-known/openid-configuration']);
        $result = $this->documentsAt($responses)->checkDiscovery(self::MCP_URL);

        $this->assertSame('fail', $result['status']);
        $this->assertStringContainsString(
            'https://hr.example.com/.well-known/oauth-authorization-server/hr/web/index.php',
            $result['message']
        );
        $this->assertStringContainsString(self::APP . '/.well-known/openid-configuration', $result['message']);
    }

    public function testDiscoveryRejectsAnHtmlPageThatIsNotADocument(): void
    {
        $responses = $this->goodDocuments();
        $responses[self::APP . '/.well-known/oauth-protected-resource'] = [
            'status' => 200,
            'body' => '<html>Welcome</html>',
        ];
        $result = $this->documentsAt($responses)->checkDiscovery(self::MCP_URL);

        $this->assertSame('fail', $result['status']);
        $this->assertStringContainsString('did not return a discovery document', $result['message']);
    }

    public function testDiscoveryReportsTheStatusCode(): void
    {
        $responses = $this->goodDocuments();
        $responses[self::APP . '/.well-known/oauth-protected-resource']['status'] = 404;
        $result = $this->documentsAt($responses)->checkDiscovery(self::MCP_URL);

        $this->assertSame('fail', $result['status']);
        $this->assertStringContainsString('returned HTTP 404', $result['message']);
    }

    /**
     * The check fetches what the document names, so a document naming another
     * host must stop it: OrangeHRM is its own authorization server, and the
     * check is not a way to make the server request an arbitrary URL.
     */
    public function testDiscoveryDoesNotFollowAnAuthorizationServerOnAnotherHost(): void
    {
        $fetched = [];
        $check = new McpHealthCheck(null, static function (string $url) use (&$fetched): ?array {
            $fetched[] = $url;
            return [
                'status' => 200,
                'body' => json_encode([
                    'authorization_servers' => ['https://elsewhere.example/x'],
                    'authorization_endpoint' => 'https://elsewhere.example/authorize',
                ]),
            ];
        });
        $result = $check->checkDiscovery(self::MCP_URL);

        $this->assertSame('fail', $result['status']);
        $this->assertSame([self::APP . '/.well-known/oauth-protected-resource'], $fetched);
    }

    public function testDiscoverySkipsWithoutAUrl(): void
    {
        $result = $this->documentsAt([])->checkDiscovery('localhost');

        $this->assertSame('skip', $result['status']);
    }

    public function testOriginKeepsThePortAndDropsThePath(): void
    {
        $this->assertSame(
            'https://hr.example.com:8443',
            McpHealthCheck::originOf('https://hr.example.com:8443/orangehrm/web/index.php/api/mcp')
        );
        $this->assertSame('http://localhost', McpHealthCheck::originOf('http://localhost/x'));
    }

    public function testAppBaseIsTheMcpUrlWithoutItsEndpoint(): void
    {
        $this->assertSame(self::APP, McpHealthCheck::appBaseOf(self::MCP_URL));
        $this->assertSame('https://hr.example.com', McpHealthCheck::appBaseOf('https://hr.example.com/api/mcp'));
        $this->assertSame('https://hr.example.com:8443', McpHealthCheck::appBaseOf('https://hr.example.com:8443'));
    }

    /**
     * The order is the specification's, and the last entry is the one this
     * plugin exists to serve.
     */
    public function testAnIssuerWithAPathIsLookedUpInThreePlacesEndingInsideTheApplication(): void
    {
        $this->assertSame(
            [
                'https://hr.example.com/.well-known/oauth-authorization-server/hr/web/index.php',
                'https://hr.example.com/.well-known/openid-configuration/hr/web/index.php',
                'https://hr.example.com/hr/web/index.php/.well-known/openid-configuration',
            ],
            McpHealthCheck::authorizationServerMetadataUrls(self::APP)
        );
    }

    public function testAnIssuerAtTheHostRootIsLookedUpOnlyThere(): void
    {
        $this->assertSame(
            [
                'https://hr.example.com/.well-known/oauth-authorization-server',
                'https://hr.example.com/.well-known/openid-configuration',
            ],
            McpHealthCheck::authorizationServerMetadataUrls('https://hr.example.com')
        );
    }
}

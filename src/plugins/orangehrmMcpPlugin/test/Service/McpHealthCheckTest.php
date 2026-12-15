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

    private function goodDocuments(string $origin): array
    {
        return [
            $origin . '/.well-known/oauth-protected-resource' => [
                'status' => 200,
                'body' => json_encode(['resource' => $origin . '/api/mcp']),
            ],
            $origin . '/.well-known/oauth-authorization-server' => [
                'status' => 200,
                'body' => json_encode(['authorization_endpoint' => $origin . '/oauth2/authorize']),
            ],
        ];
    }

    public function testDiscoveryPassesWhenBothDocumentsAnswer(): void
    {
        $check = $this->documentsAt($this->goodDocuments('https://hr.example.com'));
        $result = $check->checkDiscoveryAtHostRoot('https://hr.example.com/orangehrm/web/index.php/api/mcp');

        $this->assertSame('pass', $result['status']);
    }

    public function testDiscoveryFailsAndNamesTheDocumentThatIsMissing(): void
    {
        $responses = $this->goodDocuments('https://hr.example.com');
        unset($responses['https://hr.example.com/.well-known/oauth-protected-resource']);
        $result = $this->documentsAt($responses)
            ->checkDiscoveryAtHostRoot('https://hr.example.com/api/mcp');

        $this->assertSame('fail', $result['status']);
        $this->assertStringContainsString('https://hr.example.com/.well-known/oauth-protected-resource', $result['message']);
        $this->assertStringContainsString('could not be reached', $result['message']);
    }

    public function testDiscoveryRejectsAnHtmlPageThatIsNotADocument(): void
    {
        $responses = $this->goodDocuments('https://hr.example.com');
        $responses['https://hr.example.com/.well-known/oauth-authorization-server'] = [
            'status' => 200,
            'body' => '<html>Welcome</html>',
        ];
        $result = $this->documentsAt($responses)->checkDiscoveryAtHostRoot('https://hr.example.com');

        $this->assertSame('fail', $result['status']);
        $this->assertStringContainsString('did not return a discovery document', $result['message']);
    }

    public function testDiscoveryReportsTheStatusCode(): void
    {
        $responses = $this->goodDocuments('https://hr.example.com');
        $responses['https://hr.example.com/.well-known/oauth-protected-resource']['status'] = 404;
        $result = $this->documentsAt($responses)->checkDiscoveryAtHostRoot('https://hr.example.com');

        $this->assertSame('fail', $result['status']);
        $this->assertStringContainsString('returned HTTP 404', $result['message']);
    }

    public function testDiscoverySkipsWithoutAUrl(): void
    {
        $result = $this->documentsAt([])->checkDiscoveryAtHostRoot('localhost');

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

    public function testAppSubpathIsEmptyForARootInstall(): void
    {
        $this->assertSame('', McpHealthCheck::appSubpath('https://hr.example.com/api/mcp'));
        $this->assertSame('', McpHealthCheck::appSubpath('https://hr.example.com/web/index.php/api/mcp'));
    }

    public function testAppSubpathIsTheFolderBeforeTheApplication(): void
    {
        $this->assertSame(
            '/hr',
            McpHealthCheck::appSubpath('https://hr.example.com/hr/web/index.php/api/mcp')
        );
    }

    public function testAppSubpathIsNullWithoutAUrlOrForUnsafeCharacters(): void
    {
        $this->assertNull(McpHealthCheck::appSubpath('localhost'));
        $this->assertNull(McpHealthCheck::appSubpath('https://hr.example.com/a b/api/mcp'));
        $this->assertNull(McpHealthCheck::appSubpath('https://hr.example.com/a;rm/api/mcp'));
    }

    public function testNginxRulesRewriteBothDocumentsIntoTheApplication(): void
    {
        $rules = McpHealthCheck::nginxRules('/hr');

        $this->assertStringContainsString(
            'rewrite ^ /hr/web/index.php/.well-known/oauth-authorization-server last;',
            $rules
        );
        $this->assertStringContainsString(
            'rewrite ^ /hr/web/index.php/.well-known/oauth-protected-resource last;',
            $rules
        );
        $this->assertStringContainsString('location /.well-known/oauth-protected-resource/ {', $rules);
    }
}

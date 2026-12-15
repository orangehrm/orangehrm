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

namespace OrangeHRM\Tests\Mcp\Command;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use OrangeHRM\Core\Dao\ModuleDao;
use OrangeHRM\Core\Service\ModuleService;
use OrangeHRM\Entity\OAuthClient;
use OrangeHRM\Framework\Services;
use OrangeHRM\Mcp\Command\McpDoctorCommand;
use OrangeHRM\Mcp\Service\McpConfigPolicy;
use OrangeHRM\Mcp\Service\McpHealthCheck;
use OrangeHRM\Mcp\Tool\Rest\OpenApiLoader;
use OrangeHRM\Tests\Util\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * @group Mcp
 * @group Command
 */
class McpDoctorCommandTest extends KernelTestCase
{
    /**
     * @param array{enabled?:array<string>,oauthClientIds?:array<string>,mcpEnabled?:bool} $opts
     */
    private function buildCommand(array $opts = []): CommandTester
    {
        // No 'oauth' entry: orangehrmCoreOAuthPlugin is a core plugin and never appears
        // in ohrm_module. The real module list on a 5.10 install is admin, auth, core,
        // leave, mcp, pim, ... with no oauth row.
        $enabled = $opts['enabled'] ?? ['mcp', 'admin', 'pim'];
        $moduleDao = $this->getMockBuilder(ModuleDao::class)->disableOriginalConstructor()->getMock();
        $moduleDao->method('getEnabledModuleNameList')->willReturn($enabled);
        $moduleService = $this->getMockBuilder(ModuleService::class)->getMock();
        $moduleService->method('getModuleDao')->willReturn($moduleDao);

        $em = $this->getMockBuilder(EntityManagerInterface::class)->getMock();

        // Which OAuth clients exist. The mobile app never counts, so the
        // default here is one real client plus the mobile registration, which
        // is what a configured instance looks like.
        $clientIds = $opts['oauthClientIds'] ?? ['orangehrm_mobile_app', 'a-registered-assistant'];
        $clients = array_map(
            static function (string $clientId): OAuthClient {
                $client = new OAuthClient();
                $client->setClientId($clientId);
                $client->setEnabled(true);
                $client->setMcpAssistant(true);
                return $client;
            },
            $clientIds
        );
        $clientRepository = $this->getMockBuilder(EntityRepository::class)
            ->disableOriginalConstructor()
            ->getMock();
        $clientRepository->method('findBy')->willReturn($clients);
        $em->method('getRepository')->willReturn($clientRepository);

        // The two switches the policy owns: whether MCP is turned on, and which
        // clients an administrator has approved. The default is a configured
        // instance -- on, with the registered assistant approved.
        $mcpEnabled = $opts['mcpEnabled'] ?? true;
        $policy = $this->getMockBuilder(McpConfigPolicy::class)->disableOriginalConstructor()->getMock();
        $policy->method('isEnabled')->willReturn($mcpEnabled);

        $this->createKernelWithMockServices([
            Services::MODULE_SERVICE => $moduleService,
            Services::DOCTRINE => $em,
            Services::MCP_CONFIG_POLICY => $policy,
        ]);

        $available = $opts['tool_descriptions'] ?? true;
        $discovery = $opts['discovery'] ?? 'ok';
        $command = new class ($available, $this->fakeDiscovery($discovery)) extends McpDoctorCommand {
            /** @var bool */
            private $toolDescriptionsAvailable;

            /** @var callable */
            private $fetch;

            public function __construct(bool $toolDescriptionsAvailable, callable $fetch)
            {
                parent::__construct();
                $this->toolDescriptionsAvailable = $toolDescriptionsAvailable;
                $this->fetch = $fetch;
            }

            protected function createHealthCheck(): McpHealthCheck
            {
                // The release build generates the document; the test does not
                // depend on whether this checkout has one.
                return new McpHealthCheck(new class ($this->toolDescriptionsAvailable) extends OpenApiLoader {
                    /** @var bool */
                    private $available;

                    public function __construct(bool $available)
                    {
                        $this->available = $available;
                    }

                    public function isAvailable(): bool
                    {
                        return $this->available;
                    }

                    public function countOperations(): int
                    {
                        return $this->available ? 490 : 0;
                    }
                }, $this->fetch);
            }
        };
        return new CommandTester($command);
    }

    /**
     * Stands in for the network. 'ok' answers both discovery documents at any
     * origin, 'missing' answers 404 for every URL.
     */
    private function fakeDiscovery(string $mode): callable
    {
        return static function (string $url) use ($mode): ?array {
            if ($mode === 'missing') {
                return ['status' => 404, 'body' => '<html>Not Found</html>'];
            }
            $body = strpos($url, 'oauth-protected-resource') !== false
                ? ['resource' => 'https://example.test/api/mcp']
                : ['authorization_endpoint' => 'https://example.test/oauth2/authorize'];
            return ['status' => 200, 'body' => json_encode($body)];
        };
    }

    public function testAllPassExitsZero(): void
    {
        $tester = $this->buildCommand();
        $exit = $tester->execute(['--host' => 'localhost']);
        $output = $tester->getDisplay();

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('[PASS]', $output);
        // The discovery check skips without a URL to judge: nothing in a CLI
        // invocation says where the application is mounted, and the command
        // takes a bare host by default.
        $this->assertStringContainsString('4 passed, 0 failed, 1 skipped', $output);
    }

    public function testModuleDisabledFails(): void
    {
        $tester = $this->buildCommand(['enabled' => ['admin', 'pim']]);
        $exit = $tester->execute(['--host' => 'localhost']);
        $output = $tester->getDisplay();

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('[FAIL]  MCP enabled', $output);
        $this->assertStringContainsString('switched off in the database', $output);
    }

    /**
     * The reading that used to be impossible: the module row ships enabled and
     * no screen turns it off, so reporting only that said "MCP module enabled"
     * to an administrator who had just switched MCP off.
     */
    public function testSwitchedOffReportsAsDisabled(): void
    {
        $tester = $this->buildCommand(['mcpEnabled' => false]);
        $exit = $tester->execute(['--host' => 'localhost']);
        $output = $tester->getDisplay();

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('[FAIL]  MCP enabled', $output);
        $this->assertStringContainsString('switch at the top of the MCP Configuration screen', $output);
    }

    public function testTlsRequiredForNonLocalhostHttp(): void
    {
        $tester = $this->buildCommand();
        $exit = $tester->execute(['--host' => 'hr.example.com']);
        $output = $tester->getDisplay();

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('[FAIL]  Secure connection', $output);
        $this->assertStringContainsString('only connect over https', $output);
    }

    public function testTlsHttpsPasses(): void
    {
        $tester = $this->buildCommand();
        $exit = $tester->execute(['--host' => 'https://hr.example.com']);

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('[PASS]  Secure connection', $tester->getDisplay());
    }

    public function testIpv6LocalhostPasses(): void
    {
        $tester = $this->buildCommand();
        $exit = $tester->execute(['--host' => '::1']);

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('[PASS]  Secure connection', $tester->getDisplay());
    }

    /**
     * An instance whose only OAuth client is the seeded mobile app has nothing
     * that can connect: its registration cannot be updated or deleted, so its
     * redirect URI can never point at an assistant, and McpConfigPolicy refuses
     * its tokens whatever the approved list says. Better to say so here than to
     * let an administrator discover it from a client that simply fails to
     * authorise.
     */
    public function testFailsWhenTheOnlyOAuthClientIsTheMobileApp(): void
    {
        $command = $this->buildCommand(['oauthClientIds' => ['orangehrm_mobile_app']]);
        $command->execute([]);

        $output = $command->getDisplay();
        $this->assertStringContainsString('[FAIL]', $output);
        $this->assertStringContainsString('Registered AI application', $output);
        $this->assertStringContainsString('Register OAuth Client', $output);
        $this->assertSame(1, $command->getStatusCode());
    }

    public function testFailsWhenNoOAuthClientIsRegisteredAtAll(): void
    {
        $command = $this->buildCommand(['oauthClientIds' => []]);
        $command->execute([]);

        $this->assertStringContainsString('No application is registered', $command->getDisplay());
        $this->assertSame(1, $command->getStatusCode());
    }

    /**
     * An assistant reads the discovery documents from the host root. When the
     * web server does not serve them there, the doctor must say which URL failed.
     */
    public function testFailsWhenTheDiscoveryDocumentsAreNotServed(): void
    {
        $command = $this->buildCommand(['discovery' => 'missing']);
        $command->execute(['--host' => 'https://hr.example.com/orangehrm/web/index.php/api/mcp']);

        $output = $command->getDisplay();
        $this->assertStringContainsString('[FAIL]', $output);
        $this->assertStringContainsString('Assistants can find this server', $output);
        $this->assertStringContainsString('https://hr.example.com/.well-known/oauth-protected-resource', $output);
        $this->assertStringContainsString('returned HTTP 404', $output);
        $this->assertSame(1, $command->getStatusCode());
    }

    /**
     * A subpath install is fine when the web server serves the documents at the
     * root: the check tests what an assistant sees, not where OrangeHRM lives.
     */
    public function testPassesForASubpathInstanceWhenTheDocumentsAreAtTheRoot(): void
    {
        $command = $this->buildCommand();
        $command->execute(['--host' => 'https://hr.example.com/orangehrm/web/index.php/api/mcp']);

        $this->assertStringContainsString('5 passed, 0 failed, 0 skipped', $command->getDisplay());
        $this->assertSame(0, $command->getStatusCode());
    }

    public function testPassesWhenTheInstanceOwnsTheHostRoot(): void
    {
        $command = $this->buildCommand();
        $command->execute(['--host' => 'https://hr.example.com']);

        $this->assertStringContainsString('5 passed, 0 failed, 0 skipped', $command->getDisplay());
        $this->assertSame(0, $command->getStatusCode());
    }

    /**
     * The /api/mcp suffix is the URL an administrator actually has to hand --
     * it is what they paste into the client -- so it must not be mistaken for
     * a subpath.
     */
    public function testTheMcpEndpointSuffixIsNotMistakenForASubpath(): void
    {
        $command = $this->buildCommand();
        $command->execute(['--host' => 'https://hr.example.com/api/mcp']);

        $this->assertStringContainsString('5 passed, 0 failed, 0 skipped', $command->getDisplay());
    }

    /**
     * A release without its tool descriptions is not ready, so the doctor must
     * say so and exit non-zero (M-12 / R-14).
     */
    public function testMissingToolDescriptionsFailTheDoctor(): void
    {
        $command = $this->buildCommand(['tool_descriptions' => false]);
        $command->execute(['--host' => 'localhost']);

        $this->assertStringContainsString('[FAIL]', $command->getDisplay());
        $this->assertStringContainsString('generate-open-api-doc', $command->getDisplay());
        $this->assertSame(1, $command->getStatusCode());
    }

    public function testAFailedDiscoveryPrintsTheRulesForThisInstallsPath(): void
    {
        $command = $this->buildCommand(['discovery' => 'missing']);
        $command->execute(['--host' => 'https://hr.example.com/hr/web/index.php/api/mcp']);

        $output = $command->getDisplay();
        $this->assertStringContainsString('Add these rules to the OrangeHRM server block', $output);
        $this->assertStringContainsString(
            'rewrite ^ /hr/web/index.php/.well-known/oauth-protected-resource last;',
            $output
        );
    }

    public function testAPassingDiscoveryPrintsNoRules(): void
    {
        $command = $this->buildCommand();
        $command->execute(['--host' => 'https://hr.example.com']);

        $this->assertStringNotContainsString('Add these rules', $command->getDisplay());
    }
}

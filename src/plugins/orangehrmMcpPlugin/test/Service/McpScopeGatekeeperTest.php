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

use OrangeHRM\Framework\Http\Request;
use OrangeHRM\Framework\Services;
use McpPluginConfiguration;
use OrangeHRM\Config\Config;
use OrangeHRM\Mcp\Service\McpConfigPolicy;
use OrangeHRM\Mcp\Service\McpScopeGatekeeper;
use OrangeHRM\OAuth\Scope\ScopePolicy;
use OrangeHRM\Tests\Util\KernelTestCase;

/**
 * @group Mcp
 */
class McpScopeGatekeeperTest extends KernelTestCase
{
    private function gatekeeper(bool $mayConnect): McpScopeGatekeeper
    {
        $policy = $this->getMockBuilder(McpConfigPolicy::class)->getMock();
        $policy->method('mayConnect')->with(7, 2)->willReturn($mayConnect);
        $this->createKernelWithMockServices([Services::MCP_CONFIG_POLICY => $policy]);

        return new McpScopeGatekeeper();
    }

    /**
     * The answer is the one the MCP endpoint gives on every call: MCP on, and
     * the person's role allowed.
     */
    public function testItPermitsMcpReadForAPersonWhoMayConnect(): void
    {
        $this->assertTrue($this->gatekeeper(true)->permits(ScopePolicy::MCP_READ, 7, 2));
    }

    public function testItRefusesMcpReadForAPersonWhoMayNotConnect(): void
    {
        $this->assertFalse($this->gatekeeper(false)->permits(ScopePolicy::MCP_READ, 7, 2));
    }

    public function testItAnswersOnlyForItsOwnScope(): void
    {
        $this->assertFalse($this->gatekeeper(true)->permits('something:else', 7, 2));
    }

    /**
     * The plugin registers it where the OAuth server looks.
     */
    public function testThePluginRegistersItForTheOAuthServer(): void
    {
        $this->createKernel();
        // Plugin configuration classes are loaded by path, not by the autoloader.
        require_once Config::get(Config::PLUGINS_DIR) . '/orangehrmMcpPlugin/config/McpPluginConfiguration.php';
        (new McpPluginConfiguration())->initialize(Request::create('/'));

        $this->assertInstanceOf(
            McpScopeGatekeeper::class,
            $this->getContainer()->get(Services::OAUTH_SCOPE_GATEKEEPER)
        );
    }
}

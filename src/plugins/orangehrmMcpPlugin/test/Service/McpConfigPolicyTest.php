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

use OrangeHRM\Core\Dao\ConfigDao;
use OrangeHRM\Core\Service\ConfigService;
use OrangeHRM\Framework\Services;
use OrangeHRM\Entity\OAuthClient;
use OrangeHRM\Mcp\Service\McpConfigPolicy;
use OrangeHRM\Mcp\Tool\ApiVerb;
use OrangeHRM\Tests\Util\KernelTestCase;

/**
 * @group Mcp
 * @group Service
 */
class McpConfigPolicyTest extends KernelTestCase
{
    /**
     * @param array<string,string> $values
     */
    private function policyWith(array $values): McpConfigPolicy
    {
        $dao = $this->getMockBuilder(ConfigDao::class)->disableOriginalConstructor()->getMock();
        $dao->method('getValue')->willReturnCallback(
            static function (string $key) use ($values): ?string {
                return $values[$key] ?? null;
            }
        );

        $configService = $this->getMockBuilder(ConfigService::class)->getMock();
        $configService->method('getConfigDao')->willReturn($dao);

        $this->createKernelWithMockServices([Services::CONFIG_SERVICE => $configService]);

        return new McpConfigPolicy();
    }

    /**
     * A misconfigured or freshly installed instance must expose nothing. Every
     * default here fails closed on purpose.
     */
    public function testDefaultsFailClosed(): void
    {
        $policy = $this->policyWith([]);

        $this->assertFalse($policy->isEnabled());
        $this->assertTrue($policy->isReadOnly());
        $this->assertSame([], $policy->getAllowedRoleIds());
        $this->assertFalse($policy->mayConnect(1, 1), 'disabled instance must refuse everyone');
    }

    /**
     * Reads on, writes off, for an instance that has never been configured. The
     * migration writes the same values; this is what happens if it did not.
     */
    public function testVerbSwitchesDefaultToReadOnly(): void
    {
        $policy = $this->policyWith([]);

        $this->assertTrue($policy->isVerbEnabled(ApiVerb::READ));
        $this->assertFalse($policy->isVerbEnabled(ApiVerb::CREATE));
        $this->assertFalse($policy->isVerbEnabled(ApiVerb::UPDATE));
        $this->assertFalse($policy->isVerbEnabled(ApiVerb::DELETE));
    }

    public function testVerbSwitchesAreReadIndependently(): void
    {
        $policy = $this->policyWith([
            McpConfigPolicy::KEY_VERB_PREFIX . ApiVerb::READ => '1',
            McpConfigPolicy::KEY_VERB_PREFIX . ApiVerb::CREATE => '1',
            McpConfigPolicy::KEY_VERB_PREFIX . ApiVerb::UPDATE => '0',
            McpConfigPolicy::KEY_VERB_PREFIX . ApiVerb::DELETE => '0',
        ]);

        $this->assertSame(
            [
                ApiVerb::READ => true,
                ApiVerb::CREATE => true,
                ApiVerb::UPDATE => false,
                ApiVerb::DELETE => false,
            ],
            $policy->getVerbSwitches()
        );
        // One write verb on is enough to leave read-only.
        $this->assertFalse($policy->isReadOnly());
    }

    public function testRoleGrantsAccess(): void
    {
        $policy = $this->policyWith([
            McpConfigPolicy::KEY_ENABLED => '1',
            McpConfigPolicy::KEY_ALLOWED_ROLE_IDS => '[1,3]',
        ]);

        $this->assertTrue($policy->mayConnect(10, 1), 'Admin role allowed');
        $this->assertTrue($policy->mayConnect(11, 3), 'Supervisor role allowed');
        $this->assertFalse($policy->mayConnect(12, 2), 'ESS role not in the list');
    }

    /**
     * Role is the whole answer now. Per-user overrides were dropped: no screen
     * could add or remove one, so the only way to create an override was SQL,
     * and an exception nobody can see is one nobody can audit.
     */
    public function testRoleAloneDecidesAccess(): void
    {
        $policy = $this->policyWith([
            McpConfigPolicy::KEY_ENABLED => '1',
            McpConfigPolicy::KEY_ALLOWED_ROLE_IDS => '[1]',
        ]);

        $this->assertTrue($policy->mayConnect(7, 1), 'every holder of an allowed role connects');
        $this->assertTrue($policy->mayConnect(8, 1));
        $this->assertFalse($policy->mayConnect(9, 2), 'and nobody else does');
        $this->assertFalse($policy->mayConnect(null, 1), 'an unidentified user never connects');
    }

    public function testMalformedJsonDegradesToEmptyRatherThanThrowing(): void
    {
        $policy = $this->policyWith([
            McpConfigPolicy::KEY_ENABLED => '1',
            McpConfigPolicy::KEY_ALLOWED_ROLE_IDS => 'not json',
        ]);

        $this->assertSame([], $policy->getAllowedRoleIds());
        $this->assertFalse($policy->mayConnect(1, 1), 'a corrupt config must fail closed');
    }

    /**
     * Read-only is derived from the three write switches rather than stored
     * separately, so it cannot drift out of step with them. Each write verb on
     * its own is enough to leave read-only.
     */
    public function testReadOnlyIsDerivedFromTheWriteSwitches(): void
    {
        $this->assertTrue($this->policyWith([])->isReadOnly());

        foreach ([ApiVerb::CREATE, ApiVerb::UPDATE, ApiVerb::DELETE] as $verb) {
            $this->assertFalse(
                $this->policyWith([McpConfigPolicy::KEY_VERB_PREFIX . $verb => '1'])->isReadOnly(),
                sprintf('%s switched on must leave read-only mode', $verb)
            );
        }

        // Read on its own changes nothing: reading is not writing.
        $this->assertTrue(
            $this->policyWith([McpConfigPolicy::KEY_VERB_PREFIX . ApiVerb::READ => '1'])->isReadOnly()
        );
    }

    public function testNullUserIdCannotConnect(): void
    {
        $policy = $this->policyWith([
            McpConfigPolicy::KEY_ENABLED => '1',
            McpConfigPolicy::KEY_ALLOWED_ROLE_IDS => '[1]',
        ]);

        $this->assertFalse($policy->mayConnect(null, 1));
    }

    /**
     * Any registered OAuth client may be used, with one exception that is a
     * rule rather than a setting.
     *
     * The mobile app's registration is seeded by the product and cannot be
     * updated or deleted, so its redirect URI can never be pointed at an
     * assistant -- there is no configuration in which a token issued to it
     * belongs on this surface.
     */
    public function testOnlyTheMobileAppIsRefused(): void
    {
        $policy = $this->policyWith([]);

        $this->assertFalse($policy->isClientApproved('orangehrm_mobile_app'));
        $this->assertFalse($policy->isClientApproved(null));
    }

    private function client(string $clientId, bool $enabled, bool $assistant): OAuthClient
    {
        $client = new OAuthClient();
        $client->setClientId($clientId);
        $client->setEnabled($enabled);
        $client->setMcpAssistant($assistant);
        return $client;
    }

    /**
     * Only an enabled AI-assistant client may use the surface. A plain registered
     * client that asks for mcp:read is not enough: it must be flagged (R-27).
     */
    public function testOnlyEnabledAssistantClientsMayConnect(): void
    {
        $this->assertTrue(McpConfigPolicy::isAssistantClient('claude-code-id', $this->client('claude-code-id', true, true)));
        $this->assertFalse(McpConfigPolicy::isAssistantClient('other-app', $this->client('other-app', true, false)));
        $this->assertFalse(McpConfigPolicy::isAssistantClient('claude-code-id', $this->client('claude-code-id', false, true)));
        $this->assertFalse(McpConfigPolicy::isAssistantClient('unknown', null));
        $this->assertFalse(McpConfigPolicy::isAssistantClient(
            'orangehrm_mobile_app',
            $this->client('orangehrm_mobile_app', true, true)
        ));
    }
}

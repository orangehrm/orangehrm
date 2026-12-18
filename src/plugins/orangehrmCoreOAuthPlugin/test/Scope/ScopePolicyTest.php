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

namespace OrangeHRM\Tests\OAuth\Scope;

use OrangeHRM\OAuth\Scope\ScopePolicy;
use OrangeHRM\Tests\Util\TestCase;

/**
 * @group OAuth
 * @group Scope
 */
class ScopePolicyTest extends TestCase
{
    /**
     * An mcp:read token is for the MCP endpoint. The REST API applies none of
     * the MCP settings, so the token is refused there, reads included.
     */
    public function testAnMcpTokenIsRefusedOnTheRestApi(): void
    {
        foreach (['/api/v2/pim/employees/1/salary-components', '/api/v2/leave/leave-types'] as $path) {
            $this->assertTrue(
                ScopePolicy::refuses([ScopePolicy::MCP_READ], $path),
                $path . ' must be refused for an mcp:read token'
            );
        }
    }

    public function testAnMcpTokenIsRefusedOnEveryOtherPath(): void
    {
        foreach (['/', '/pim/viewEmployeeList', '/oauth2/authorize', '/api/v2/admin/mcp/config'] as $path) {
            $this->assertTrue(
                ScopePolicy::refuses([ScopePolicy::MCP_READ], $path),
                $path . ' must be refused for an mcp:read token'
            );
        }
    }

    /**
     * A token with no scope keeps the access it always had, so existing clients
     * are unchanged.
     */
    public function testATokenWithNoScopeKeepsItsAccess(): void
    {
        $this->assertFalse(ScopePolicy::refuses([], '/api/v2/leave/leave-requests/1'));
    }

    /**
     * The MCP endpoint is the one place the token is accepted. It applies its
     * own rules once the token is through.
     */
    public function testAnMcpTokenIsAcceptedOnTheMcpEndpoint(): void
    {
        $this->assertFalse(ScopePolicy::refuses([ScopePolicy::MCP_READ], '/api/mcp'));
        $this->assertFalse(ScopePolicy::refuses([ScopePolicy::MCP_READ], '/orangehrm/index.php/api/mcp/'));
    }

    public function testAnotherPathEndingInMcpIsNotExempt(): void
    {
        $this->assertTrue(ScopePolicy::refuses([ScopePolicy::MCP_READ], '/api/v2/mcp'));
    }

    public function testGrantsMcpOnlyWithTheScope(): void
    {
        $this->assertTrue(ScopePolicy::grantsMcp([ScopePolicy::MCP_READ]));
        $this->assertFalse(ScopePolicy::grantsMcp([]));
    }

    /**
     * A refresh that asks for less cannot strip mcp:read: the refreshed token keeps
     * it (R-27, option 1).
     */
    public function testARefreshThatDropsMcpReadKeepsIt(): void
    {
        $this->assertSame(
            [ScopePolicy::MCP_READ],
            ScopePolicy::preserveOnRefresh([ScopePolicy::MCP_READ], [])
        );
    }

    public function testARefreshThatKeepsMcpReadKeepsIt(): void
    {
        $this->assertSame(
            [ScopePolicy::MCP_READ],
            ScopePolicy::preserveOnRefresh([ScopePolicy::MCP_READ], [ScopePolicy::MCP_READ])
        );
    }

    /**
     * An unrestricted token refreshes with whatever scopes it asks for, as before.
     */
    public function testAnUnrestrictedTokenRefreshesAsItAsks(): void
    {
        $this->assertSame([], ScopePolicy::preserveOnRefresh([], []));
    }

    /**
     * An AI-assistant client that does not ask for mcp:read must not get a code: a
     * token without the scope would have full REST access (R-27).
     */
    public function testAnAssistantClientMustAskForMcpRead(): void
    {
        $this->assertTrue(ScopePolicy::refusesClient(true, []));
        $this->assertFalse(ScopePolicy::refusesClient(true, [ScopePolicy::MCP_READ]));
    }

    public function testAnOrdinaryClientIsNotAffectedByTheRule(): void
    {
        $this->assertFalse(ScopePolicy::refusesClient(false, []));
    }

    /**
     * Only an AI-assistant client may ask for mcp:read. Any other client is
     * refused before consent, so it never holds a token for it (OHRM5X-2698).
     */
    public function testAnOrdinaryClientMayNotAskForMcpRead(): void
    {
        $this->assertTrue(ScopePolicy::refusesClient(false, [ScopePolicy::MCP_READ]));
    }

    /**
     * The same question when a token is issued: the flag may have been turned
     * off after the code or the refresh token was given out.
     */
    public function testMcpReadIsWithheldFromAnOrdinaryClient(): void
    {
        $this->assertTrue(ScopePolicy::withholdsMcp(false, [ScopePolicy::MCP_READ]));
        $this->assertFalse(ScopePolicy::withholdsMcp(false, []));
        $this->assertFalse(ScopePolicy::withholdsMcp(true, [ScopePolicy::MCP_READ]));
        $this->assertFalse(ScopePolicy::withholdsMcp(true, []));
    }
}

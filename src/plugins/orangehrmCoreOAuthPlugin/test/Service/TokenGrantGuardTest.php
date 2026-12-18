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

namespace OrangeHRM\Tests\OAuth\Service;

use League\OAuth2\Server\Exception\OAuthServerException;
use OrangeHRM\Admin\Service\UserService;
use OrangeHRM\Entity\Employee;
use OrangeHRM\Entity\EmployeeTerminationRecord;
use OrangeHRM\Entity\User;
use OrangeHRM\Entity\UserRole;
use OrangeHRM\Framework\Services;
use OrangeHRM\OAuth\Scope\ScopeGatekeeperInterface;
use OrangeHRM\OAuth\Scope\ScopePolicy;
use OrangeHRM\OAuth\Service\TokenGrantGuard;
use OrangeHRM\Tests\Util\KernelTestCase;
use stdClass;

/**
 * @group OAuth
 * @group Service
 */
class TokenGrantGuardTest extends KernelTestCase
{
    private const USER_ID = 7;
    private const ROLE_ID = 2;

    private function user(bool $enabled = true, bool $hasEmployee = true, bool $terminated = false): User
    {
        $role = new UserRole();
        $role->setId(self::ROLE_ID);
        $user = new User();
        $user->setId(self::USER_ID);
        $user->setStatus($enabled);
        $user->setUserRole($role);
        if ($hasEmployee) {
            $employee = new Employee();
            $employee->setEmpNumber(11);
            if ($terminated) {
                $employee->setEmployeeTerminationRecord(new EmployeeTerminationRecord());
            }
            $user->setEmployee($employee);
        }
        return $user;
    }

    /**
     * @param User|null $user what the database holds for the account now
     * @param object|null $gatekeeper what is registered to answer for mcp:read
     */
    private function guard(?User $user, ?object $gatekeeper = null): TokenGrantGuard
    {
        $userService = $this->getMockBuilder(UserService::class)->getMock();
        $userService->method('getSystemUser')->willReturn($user);

        $this->createKernelWithMockServices([
            Services::USER_SERVICE => $userService,
            Services::OAUTH_SCOPE_GATEKEEPER => $gatekeeper ?? new stdClass(),
        ]);
        return new TokenGrantGuard();
    }

    private function gatekeeper(bool $permits): ScopeGatekeeperInterface
    {
        $gatekeeper = $this->getMockBuilder(ScopeGatekeeperInterface::class)->getMock();
        $gatekeeper->method('permits')
            ->with(ScopePolicy::MCP_READ, self::USER_ID, self::ROLE_ID)
            ->willReturn($permits);
        return $gatekeeper;
    }

    private function refusal(TokenGrantGuard $guard, array $scopes): string
    {
        try {
            $guard->assertMayReceive(self::USER_ID, $scopes);
            return '';
        } catch (OAuthServerException $e) {
            return $e->getErrorType();
        }
    }

    public function testAnActiveUserMayHaveATokenWithNoScope(): void
    {
        $this->assertSame('', $this->refusal($this->guard($this->user()), []));
    }

    /**
     * Disabling the account must stop the refresh token as well, or it keeps
     * producing access tokens for a user who can no longer sign in.
     */
    public function testADisabledUserGetsNoToken(): void
    {
        $this->assertSame('invalid_grant', $this->refusal($this->guard($this->user(false)), []));
    }

    public function testADeletedUserGetsNoToken(): void
    {
        // The user service does not return deleted accounts.
        $this->assertSame('invalid_grant', $this->refusal($this->guard(null), []));
    }

    public function testATerminatedEmployeeGetsNoToken(): void
    {
        $this->assertSame('invalid_grant', $this->refusal($this->guard($this->user(true, true, true)), []));
    }

    public function testAUserWithNoEmployeeGetsNoToken(): void
    {
        $this->assertSame('invalid_grant', $this->refusal($this->guard($this->user(true, false)), []));
    }

    public function testMcpReadIsGrantedWhenTheGatekeeperPermits(): void
    {
        $guard = $this->guard($this->user(), $this->gatekeeper(true));

        $this->assertSame('', $this->refusal($guard, [ScopePolicy::MCP_READ]));
        $this->assertFalse($guard->refusesScopes(self::USER_ID, self::ROLE_ID, [ScopePolicy::MCP_READ]));
    }

    /**
     * MCP switched off, or the person's role not allowed: no consent and no
     * token, where before only the MCP endpoint said no.
     */
    public function testMcpReadIsRefusedWhenTheGatekeeperTurnsThePersonAway(): void
    {
        $guard = $this->guard($this->user(), $this->gatekeeper(false));

        $this->assertSame('access_denied', $this->refusal($guard, [ScopePolicy::MCP_READ]));
        $this->assertTrue($guard->refusesScopes(self::USER_ID, self::ROLE_ID, [ScopePolicy::MCP_READ]));
    }

    /**
     * Nothing answers for the scope, so it is not handed out.
     */
    public function testMcpReadIsRefusedWhenNothingAnswersForIt(): void
    {
        $guard = $this->guard($this->user());

        $this->assertSame('access_denied', $this->refusal($guard, [ScopePolicy::MCP_READ]));
    }

    public function testMcpReadIsRefusedForAnUnknownPerson(): void
    {
        $guard = $this->guard($this->user(), $this->gatekeeper(true));

        $this->assertTrue($guard->refusesScopes(null, null, [ScopePolicy::MCP_READ]));
    }

    /**
     * The gatekeeper is for the scope it guards. A request without that scope
     * is not its business, whatever it would have said.
     */
    public function testARequestWithoutTheScopeIsNotTheGatekeepersBusiness(): void
    {
        $guard = $this->guard($this->user(), $this->gatekeeper(false));

        $this->assertFalse($guard->refusesScopes(self::USER_ID, self::ROLE_ID, []));
        $this->assertSame('', $this->refusal($guard, []));
    }
}

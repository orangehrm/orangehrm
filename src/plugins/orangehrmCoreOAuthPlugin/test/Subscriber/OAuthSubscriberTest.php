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

namespace OrangeHRM\Tests\OAuth\Subscriber;

use DateTime;
use Defuse\Crypto\Crypto;
use OrangeHRM\Admin\Dao\UserDao;
use OrangeHRM\Admin\Service\UserService;
use OrangeHRM\Authentication\Auth\User as AuthUser;
use OrangeHRM\Config\Config;
use OrangeHRM\Core\Service\ConfigService;
use OrangeHRM\Core\Service\DateTimeHelperService;
use OrangeHRM\Entity\Employee;
use OrangeHRM\Entity\User as SystemUser;
use OrangeHRM\Entity\UserRole;
use OrangeHRM\Framework\Http\Request;
use OrangeHRM\Framework\Services;
use OrangeHRM\OAuth\Scope\ScopePolicy;
use OrangeHRM\OAuth\Service\PsrHttpFactoryHelper;
use OrangeHRM\OAuth\Subscriber\OAuthSubscriber;
use OrangeHRM\Tests\Util\KernelTestCase;
use OrangeHRM\Tests\Util\TestDataService;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * Where a bearer token is accepted, checked at the point every request enters:
 * a real token row, a real bearer header and the real subscriber.
 *
 * @group OAuth
 * @group Subscriber
 */
class OAuthSubscriberTest extends KernelTestCase
{
    private const TOKEN_ENCRYPTION_KEY = '9R8rdJTORQRWuSh3UbSAImWrFTU0Yd7RS+A4s+urPEM=';
    private const MCP_TOKEN = 'mcp-read-token';
    private const UNSCOPED_TOKEN = 'unscoped-token';

    /** @var array<string, mixed> what the subscriber stored on the auth user */
    private array $attributes = [];

    protected function setUp(): void
    {
        TestDataService::populate(
            Config::get(Config::PLUGINS_DIR) . '/orangehrmCoreOAuthPlugin/test/fixtures/OAuthSubscriberTest.yaml'
        );
        $this->attributes = [];
    }

    /**
     * An mcp:read token is refused on the REST API, reads included. The REST
     * API applies none of the MCP settings, so a token accepted there would
     * read whatever its user can see with MCP switched off.
     *
     * @dataProvider restRequestProvider
     */
    public function testAnMcpTokenIsRefusedOnTheRestApi(string $method, string $path): void
    {
        $event = $this->present(self::MCP_TOKEN, $method, $path);

        $this->assertTrue($event->hasResponse(), "$method $path must be refused for an mcp:read token");
        $response = $event->getResponse();
        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame('insufficient_scope', json_decode((string) $response->getContent(), true)['error']);
        $this->assertStringContainsString(
            'insufficient_scope',
            (string) $response->headers->get('WWW-Authenticate')
        );
    }

    /**
     * @return array<string, array{string, string}>
     */
    public function restRequestProvider(): array
    {
        return [
            'sensitive read' => ['GET', '/api/v2/pim/employees/1/salary-components'],
            'list read' => ['GET', '/api/v2/pim/employees'],
            'another module' => ['GET', '/api/v2/leave/leave-types'],
            'write' => ['POST', '/api/v2/leave/leave-requests'],
            'the MCP settings API' => ['GET', '/api/v2/admin/mcp/config'],
        ];
    }

    /**
     * The MCP endpoint is where the token belongs. The subscriber lets it in
     * and passes the scopes on, for the endpoint to apply its own rules.
     */
    public function testAnMcpTokenIsAcceptedOnTheMcpEndpoint(): void
    {
        $event = $this->present(self::MCP_TOKEN, 'POST', '/api/mcp');

        $this->assertFalse($event->hasResponse());
        $this->assertSame([ScopePolicy::MCP_READ], $this->attributes[ScopePolicy::ATTRIBUTE]);
    }

    /**
     * A token with no scope is not an assistant's token, so the rule leaves it
     * alone: the mobile app and other integrations work as before.
     *
     * @dataProvider restRequestProvider
     */
    public function testATokenWithNoScopeKeepsItsRestAccess(string $method, string $path): void
    {
        $event = $this->present(self::UNSCOPED_TOKEN, $method, $path);

        $this->assertFalse($event->hasResponse(), "$method $path must stay open to a token with no scope");
        $this->assertSame([], $this->attributes[ScopePolicy::ATTRIBUTE]);
    }

    /**
     * Sends a request carrying the token through the subscriber, as the kernel
     * would on arrival.
     */
    private function present(string $tokenId, string $method, string $path): RequestEvent
    {
        $role = new UserRole();
        $role->setId(1);
        $role->setName('Admin');
        $employee = new Employee();
        $employee->setEmpNumber(11);
        $user = new SystemUser();
        $user->setId(7);
        $user->setStatus(true);
        $user->setUserRole($role);
        $user->setEmployee($employee);

        $userDao = $this->getMockBuilder(UserDao::class)->getMock();
        $userDao->method('getSystemUser')->willReturn($user);
        $userService = $this->getMockBuilder(UserService::class)->getMock();
        $userService->method('geUserDao')->willReturn($userDao);

        $configService = $this->getMockBuilder(ConfigService::class)->getMock();
        $configService->method('getOAuthTokenEncryptionKey')->willReturn(self::TOKEN_ENCRYPTION_KEY);

        // AuthUser is session-backed, so it is stubbed: a bearer request starts
        // unauthenticated, and what the subscriber stores is kept for the test.
        $authUser = $this->getMockBuilder(AuthUser::class)->disableOriginalConstructor()->getMock();
        $authUser->method('isAuthenticated')->willReturn(false);
        $authUser->method('setAttribute')->willReturnCallback(
            function (string $name, $value): void {
                $this->attributes[$name] = $value;
            }
        );

        $dateTimeHelper = $this->getMockBuilder(DateTimeHelperService::class)
            ->onlyMethods(['getNow'])
            ->getMock();
        $dateTimeHelper->method('getNow')->willReturn(new DateTime('2026-12-17 10:00:00'));

        $this->createKernelWithMockServices([
            Services::DATETIME_HELPER_SERVICE => $dateTimeHelper,
            Services::USER_SERVICE => $userService,
            Services::CONFIG_SERVICE => $configService,
            Services::AUTH_USER => $authUser,
            Services::PSR_HTTP_FACTORY_HELPER => new PsrHttpFactoryHelper(),
        ]);

        $bearer = Crypto::encryptWithPassword($tokenId, self::TOKEN_ENCRYPTION_KEY);
        $event = new RequestEvent(
            $this->getMockBuilder(HttpKernelInterface::class)->getMock(),
            Request::create($path, $method, [], [], [], [
                'HTTP_AUTHORIZATION' => 'Bearer ' . $bearer,
                'HTTP_ACCEPT' => 'application/json',
            ]),
            HttpKernelInterface::MAIN_REQUEST
        );

        (new OAuthSubscriber())->onRequestEvent($event);

        return $event;
    }
}

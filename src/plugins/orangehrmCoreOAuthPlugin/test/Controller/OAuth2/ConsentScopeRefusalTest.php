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

namespace OrangeHRM\Tests\OAuth\Controller\OAuth2;

use DateInterval;
use DateTime;
use OrangeHRM\Authentication\Auth\User as AuthUser;
use OrangeHRM\Config\Config;
use OrangeHRM\Core\Authorization\Manager\BasicUserRoleManager;
use OrangeHRM\Core\Service\ConfigService;
use OrangeHRM\Core\Service\DateTimeHelperService;
use OrangeHRM\Entity\Employee;
use OrangeHRM\Entity\User;
use OrangeHRM\Entity\UserRole;
use OrangeHRM\Framework\Http\Request;
use OrangeHRM\Framework\Services;
use OrangeHRM\OAuth\Controller\AuthorizationController as ConsentPageController;
use OrangeHRM\OAuth\Controller\OAuth2\AuthorizationController;
use OrangeHRM\OAuth\Scope\ScopeGatekeeperInterface;
use OrangeHRM\OAuth\Scope\ScopePolicy;
use OrangeHRM\OAuth\Server\OAuthServer;
use OrangeHRM\OAuth\Service\PsrHttpFactoryHelper;
use OrangeHRM\Tests\Util\KernelTestCase;
use OrangeHRM\Tests\Util\TestDataService;

/**
 * The consent step for an AI-assistant client asking for mcp:read, with a real
 * client row and the real OAuth server: what the person gets back depends on
 * whether the feature that owns the scope lets them in (OHRM5X-2698).
 *
 * @group OAuth
 * @group Controller
 */
class ConsentScopeRefusalTest extends KernelTestCase
{
    private const NONCE = 'a-rendered-form';
    private const CLIENT_ID = 'a1b2c3d4e5f60718293a4b5c6d7e8f90';
    private const REDIRECT_URI = 'https://assistant.example.com/callback';

    protected function setUp(): void
    {
        TestDataService::populate(
            Config::get(Config::PLUGINS_DIR) . '/orangehrmCoreOAuthPlugin/test/fixtures/ConsentScopeRefusalTest.yaml'
        );
    }

    /**
     * Approves consent as a signed-in user and returns where the browser is sent.
     *
     * @return array<string, string> the query parameters of the redirect
     */
    private function approveConsent(bool $gatekeeperPermits): array
    {
        $role = new UserRole();
        $role->setId(2);
        $role->setName('ESS');
        $employee = new Employee();
        $employee->setEmpNumber(11);
        $user = new User();
        $user->setId(7);
        $user->setStatus(true);
        $user->setUserRole($role);
        $user->setEmployee($employee);

        $userRoleManager = $this->getMockBuilder(BasicUserRoleManager::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getUser'])
            ->getMock();
        $userRoleManager->method('getUser')->willReturn($user);

        $authUser = $this->getMockBuilder(AuthUser::class)->disableOriginalConstructor()->getMock();
        $authUser->method('isAuthenticated')->willReturn(true);
        $authUser->method('getAttribute')->willReturnCallback(
            static function (string $name, $default = null) {
                return $name === ConsentPageController::CONSENT_NONCE_ATTRIBUTE ? [self::NONCE] : $default;
            }
        );

        $configService = $this->getMockBuilder(ConfigService::class)->getMock();
        $configService->method('getOAuthEncryptionKey')->willReturn('8kMlrMraTWsfTjZgGhBvdK6EAkR236X2JesFIMm/e1E=');
        $configService->method('getOAuthTokenEncryptionKey')
            ->willReturn('9R8rdJTORQRWuSh3UbSAImWrFTU0Yd7RS+A4s+urPEM=');
        $configService->method('getOAuthAuthCodeTTL')->willReturn(new DateInterval('PT5M'));
        $configService->method('getOAuthRefreshTokenTTL')->willReturn(new DateInterval('P1M'));
        $configService->method('getOAuthAccessTokenTTL')->willReturn(new DateInterval('PT30M'));

        $dateTimeHelper = $this->getMockBuilder(DateTimeHelperService::class)
            ->onlyMethods(['getNow'])
            ->getMock();
        $dateTimeHelper->method('getNow')->willReturnCallback(fn () => new DateTime());

        $gatekeeper = $this->getMockBuilder(ScopeGatekeeperInterface::class)->getMock();
        $gatekeeper->method('permits')->with(ScopePolicy::MCP_READ, 7, 2)->willReturn($gatekeeperPermits);

        $this->createKernelWithMockServices([
            Services::AUTH_USER => $authUser,
            Services::USER_ROLE_MANAGER => $userRoleManager,
            Services::CONFIG_SERVICE => $configService,
            Services::DATETIME_HELPER_SERVICE => $dateTimeHelper,
            Services::PSR_HTTP_FACTORY_HELPER => new PsrHttpFactoryHelper(),
            Services::OAUTH_SERVER => new OAuthServer(),
            Services::OAUTH_SCOPE_GATEKEEPER => $gatekeeper,
        ]);

        $query = http_build_query([
            'response_type' => 'code',
            'client_id' => self::CLIENT_ID,
            'redirect_uri' => self::REDIRECT_URI,
            'scope' => ScopePolicy::MCP_READ,
            'state' => 'xyz',
            'code_challenge' => str_repeat('a', 43),
            'code_challenge_method' => 'S256',
        ]);
        $request = Request::create(
            '/oauth2/authorize/consent?' . $query,
            'POST',
            ['authorized' => 'true', AuthorizationController::CONSENT_NONCE_FIELD => self::NONCE]
        );

        $response = (new AuthorizationController())->handle($request);
        $this->assertSame(302, $response->getStatusCode(), (string) $response->getContent());
        $location = (string) $response->headers->get('Location');
        $this->assertStringStartsWith(self::REDIRECT_URI, $location);

        parse_str((string) parse_url($location, PHP_URL_QUERY), $params);
        return $params;
    }

    /**
     * MCP on and the person's role allowed: the client gets its code.
     */
    public function testAPersonTheFeatureLetsInGetsACode(): void
    {
        $params = $this->approveConsent(true);

        $this->assertArrayHasKey('code', $params);
        $this->assertArrayNotHasKey('error', $params);
    }

    /**
     * MCP off, or the person's role not allowed: approving consent issues no
     * code. Before, a code and then a token were issued and only the MCP
     * endpoint refused them.
     */
    public function testAPersonTheFeatureTurnsAwayGetsNoCode(): void
    {
        $params = $this->approveConsent(false);

        $this->assertSame('access_denied', $params['error']);
        $this->assertArrayNotHasKey('code', $params);
    }
}

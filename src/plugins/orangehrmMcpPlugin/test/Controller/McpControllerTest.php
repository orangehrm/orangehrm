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

use OrangeHRM\Authentication\Auth\User as AuthUser;
use OrangeHRM\Core\Dao\ModuleDao;
use OrangeHRM\Core\Service\ModuleService;
use OrangeHRM\Framework\Http\Request;
use OrangeHRM\Framework\Services;
use OrangeHRM\Mcp\Controller\McpController;
use OrangeHRM\Mcp\JsonRpc\Dispatcher;
use OrangeHRM\Mcp\Service\McpConfigPolicy;
use OrangeHRM\Mcp\Service\McpOperatorLogger;
use OrangeHRM\Mcp\Service\TokenClientResolver;
use OrangeHRM\Mcp\Session\SessionContext;
use OrangeHRM\OAuth\Scope\ScopePolicy;
use OrangeHRM\Tests\Util\KernelTestCase;

/**
 * @group Mcp
 * @group Controller
 */
class McpControllerTest extends KernelTestCase
{
    private function buildControllerWithEnabledList(
        array $enabledNames,
        bool $authenticated = false,
        ?int $oauthClientRowId = null,
        ?McpConfigPolicy $policy = null,
        array $extraServices = [],
        array $tokenScopes = [ScopePolicy::MCP_READ]
    ): McpController {
        $dao = $this->getMockBuilder(ModuleDao::class)->disableOriginalConstructor()->getMock();
        $dao->method('getEnabledModuleNameList')->willReturn($enabledNames);

        $service = $this->getMockBuilder(ModuleService::class)->getMock();
        $service->method('getModuleDao')->willReturn($dao);

        $authUser = $this->getMockBuilder(AuthUser::class)->disableOriginalConstructor()->getMock();
        $authUser->method('isAuthenticated')->willReturn($authenticated);
        // A session login leaves this unset; only OAuthSubscriber sets it. The
        // default here is therefore "logged in through a browser", which is
        // exactly what the MCP endpoint must refuse.
        $authUser->method('getAttribute')->willReturnCallback(
            static function (string $name, $default = null) use ($oauthClientRowId, $tokenScopes) {
                if ($name === ScopePolicy::ATTRIBUTE) {
                    return $tokenScopes;
                }
                return $name === AuthUser::OAUTH_CLIENT_ID ? $oauthClientRowId : $default;
            }
        );

        $services = [
            Services::MODULE_SERVICE => $service,
            Services::AUTH_USER => $authUser,
        ];
        if ($policy !== null) {
            $services[Services::MCP_CONFIG_POLICY] = $policy;
        }
        $services = array_merge($services, $extraServices);
        $this->createKernelWithMockServices($services);

        return new McpController();
    }

    /**
     * A policy that refuses everything, used to prove a request reached the
     * policy gate -- i.e. that it got past the gates before it.
     */
    private function disabledPolicy(): McpConfigPolicy
    {
        $policy = $this->getMockBuilder(McpConfigPolicy::class)->disableOriginalConstructor()->getMock();
        $policy->method('isEnabled')->willReturn(false);

        return $policy;
    }

    private function jsonRequest(string $body = '{}', array $server = []): Request
    {
        return Request::create('/api/mcp', 'POST', [], [], [], array_merge(
            ['CONTENT_TYPE' => 'application/json'],
            $server
        ), $body);
    }

    private function decode(string $body): array
    {
        return json_decode($body, true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * The 401 branch is what bootstraps OAuth discovery: an MCP client reads
     * `resource_metadata` off the WWW-Authenticate header and follows it to the
     * well-known documents. If this regresses, no client can ever connect.
     */
    public function testUnauthenticatedRequestReturns401WithResourceMetadataPointer(): void
    {
        $controller = $this->buildControllerWithEnabledList(['mcp', 'admin'], false);
        $response = $controller->handle(Request::create('/api/mcp', 'POST', [], [], [], [], '{}'));

        $this->assertSame(401, $response->getStatusCode());
        $this->assertSame('application/json', $response->headers->get('Content-Type'));

        $header = $response->headers->get('WWW-Authenticate');
        $this->assertStringContainsString('Bearer realm="OrangeHRM MCP"', $header);
        $this->assertStringContainsString('resource_metadata=', $header);
        $this->assertStringContainsString('/.well-known/oauth-protected-resource', $header);

        $body = $this->decode($response->getContent());
        $this->assertSame(-32001, $body['error']['code']);
        $this->assertSame('Unauthenticated', $body['error']['message']);
        $this->assertSame('authorization', $body['error']['data']['category']);
        $this->assertArrayHasKey('correlation_id', $body['error']['data']);
    }

    /**
     * The module gate runs before the auth gate, so a disabled module answers
     * the same way whether or not a token was supplied.
     */
    public function testModuleGateRunsBeforeAuthGate(): void
    {
        $controller = $this->buildControllerWithEnabledList(['admin'], true);
        $response = $controller->handle(Request::create('/api/mcp', 'POST', [], [], [], [], '{}'));

        $this->assertSame(200, $response->getStatusCode());
        $body = $this->decode($response->getContent());
        $this->assertSame(-32000, $body['error']['code']);
        $this->assertSame('module_disabled', $body['error']['data']['reason']);
    }

    public function testReturnsModuleDisabledWhenModuleDisabled(): void
    {
        $controller = $this->buildControllerWithEnabledList(['admin', 'pim'], false);
        $response = $controller->handle(Request::create('/api/mcp', 'POST', [], [], [], [], '{}'));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('application/json', $response->headers->get('Content-Type'));
        $body = $this->decode($response->getContent());
        $this->assertSame(-32000, $body['error']['code']);
        $this->assertSame('MCP module is disabled', $body['error']['message']);
        $this->assertSame('module_disabled', $body['error']['data']['reason']);
    }

    public function testReturnsModuleDisabledWhenEnabledListIsEmpty(): void
    {
        $controller = $this->buildControllerWithEnabledList([], false);
        $response = $controller->handle(Request::create('/api/mcp', 'POST', [], [], [], [], '{}'));

        $body = $this->decode($response->getContent());
        $this->assertSame(-32000, $body['error']['code']);
        $this->assertSame('module_disabled', $body['error']['data']['reason']);
    }

    /**
     * R-09. AuthUser is session backed, so an HR admin logged into the web UI
     * satisfies isAuthenticated(). Without this the browser of anyone signed
     * into OrangeHRM is an MCP client, outside the OAuth consent model, and
     * SameSite=Lax is the only thing standing in the way.
     *
     * The refusal is the discovery 401 rather than a flat error, so a real
     * client that somehow arrives this way is still told where to authenticate.
     */
    public function testCookieOnlySessionIsRefusedWithTheDiscovery401(): void
    {
        $controller = $this->buildControllerWithEnabledList(['mcp', 'admin'], true, null);
        $response = $controller->handle($this->jsonRequest());

        $this->assertSame(401, $response->getStatusCode());
        $this->assertStringContainsString(
            'resource_metadata=',
            $response->headers->get('WWW-Authenticate'),
            'a refused cookie session must still be told where to authenticate'
        );
    }

    /**
     * The counterpart: a request OAuthSubscriber authenticated carries the
     * client it was issued to, and reaches the policy gate behind the auth gate.
     */
    public function testOAuthAuthenticatedRequestPassesTheAuthGate(): void
    {
        $controller = $this->buildControllerWithEnabledList(['mcp', 'admin'], true, 7, $this->disabledPolicy());
        $response = $controller->handle($this->jsonRequest());

        $body = $this->decode($response->getContent());
        $this->assertSame(
            'MCP access is disabled',
            $body['error']['message'],
            'an OAuth authenticated request must reach the policy gate, not stop at the auth gate'
        );
    }

    /**
     * A browser always sends Origin; a real MCP client never does. The spec
     * requires this check against DNS rebinding.
     */
    public function testCrossOriginRequestIsRefused(): void
    {
        $controller = $this->buildControllerWithEnabledList(['mcp', 'admin'], true, 7, $this->disabledPolicy());
        $response = $controller->handle($this->jsonRequest('{}', ['HTTP_ORIGIN' => 'https://evil.example']));

        $body = $this->decode($response->getContent());
        $this->assertSame('Cross-origin request refused', $body['error']['message']);
    }

    public function testSameOriginRequestIsAllowed(): void
    {
        $controller = $this->buildControllerWithEnabledList(['mcp', 'admin'], true, 7, $this->disabledPolicy());
        $request = $this->jsonRequest();
        $request->headers->set('Origin', 'http://' . $request->getHttpHost());

        $body = $this->decode($controller->handle($request)->getContent());
        $this->assertSame('MCP access is disabled', $body['error']['message']);
    }

    /**
     * A form post needs no CORS preflight, and the body was previously decoded
     * whatever the content type said.
     */
    public function testNonJsonContentTypeIsRefused(): void
    {
        $controller = $this->buildControllerWithEnabledList(['mcp', 'admin'], true, 7, $this->disabledPolicy());
        $request = $this->jsonRequest('{}', ['CONTENT_TYPE' => 'application/x-www-form-urlencoded']);

        $response = $controller->handle($request);
        $body = $this->decode($response->getContent());
        $this->assertSame(-32600, $body['error']['code']);
        $this->assertSame('Content-Type must be application/json', $body['error']['message']);
    }

    public function testJsonContentTypeWithACharsetIsAccepted(): void
    {
        $controller = $this->buildControllerWithEnabledList(['mcp', 'admin'], true, 7, $this->disabledPolicy());
        $request = $this->jsonRequest('{}', ['CONTENT_TYPE' => 'application/json; charset=utf-8']);

        $body = $this->decode($controller->handle($request)->getContent());
        $this->assertSame('MCP access is disabled', $body['error']['message']);
    }

    /**
     * The client name in `initialize` is the caller's own claim. It must not
     * replace the OAuth client the token was issued to, or the audit trail
     * would name whatever the caller chose to say (M-02 / R-19).
     */
    public function testClientNameInInitializeDoesNotReplaceTheResolvedClient(): void
    {
        $policy = $this->getMockBuilder(McpConfigPolicy::class)->disableOriginalConstructor()->getMock();
        $policy->method('isEnabled')->willReturn(true);
        $policy->method('isClientApproved')->willReturn(true);
        $policy->method('mayConnect')->willReturn(true);

        $resolver = $this->getMockBuilder(TokenClientResolver::class)->disableOriginalConstructor()->getMock();
        $resolver->method('resolveClientId')->willReturn('orangehrm_assistant');

        $dispatcher = $this->getMockBuilder(Dispatcher::class)->disableOriginalConstructor()->getMock();
        $dispatcher->method('dispatch')->willReturn(['protocolVersion' => '2025-06-18']);

        $session = new SessionContext();
        $operatorLogger = $this->getMockBuilder(McpOperatorLogger::class)->disableOriginalConstructor()->getMock();

        $controller = $this->buildControllerWithEnabledList(['mcp', 'admin'], true, 7, $policy, [
            Services::MCP_TOKEN_CLIENT_RESOLVER => $resolver,
            Services::MCP_SESSION_CONTEXT => $session,
            Services::MCP_DISPATCHER => $dispatcher,
            Services::MCP_OPERATOR_LOGGER => $operatorLogger,
        ], [ScopePolicy::MCP_READ]);

        $controller->handle($this->jsonRequest(json_encode([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'initialize',
            'params' => ['clientInfo' => ['name' => 'spoofed-by-the-caller']],
        ])));

        $this->assertSame('orangehrm_assistant', $session->getClientId());
    }

    /**
     * A token that was not granted mcp:read cannot use the assistant surface,
     * even though it is a valid token for this user (R-27).
     */
    public function testATokenWithoutMcpReadIsRefusedWithInsufficientScope(): void
    {
        $policy = $this->getMockBuilder(McpConfigPolicy::class)->disableOriginalConstructor()->getMock();
        $policy->method('isEnabled')->willReturn(true);
        $policy->method('mayConnect')->willReturn(true);
        $controller = $this->buildControllerWithEnabledList(['mcp', 'admin'], true, 7, $policy, [], []);
        $response = $controller->handle($this->jsonRequest('{"jsonrpc":"2.0","id":1,"method":"tools/list"}'));

        $this->assertSame(403, $response->getStatusCode());
        $this->assertStringContainsString('insufficient_scope', (string) $response->headers->get('WWW-Authenticate'));
        $this->assertStringContainsString('mcp:read', (string) $response->headers->get('WWW-Authenticate'));
    }
}

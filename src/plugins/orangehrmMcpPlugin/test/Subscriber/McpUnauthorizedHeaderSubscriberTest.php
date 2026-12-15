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

namespace OrangeHRM\Tests\Mcp\Subscriber;

use OrangeHRM\Framework\Http\Request;
use OrangeHRM\Framework\Http\Response;
use OrangeHRM\Mcp\Subscriber\McpUnauthorizedHeaderSubscriber;
use OrangeHRM\Tests\Util\TestCase;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\Event\ResponseEvent;

/**
 * @group Mcp
 * @group Subscriber
 */
class McpUnauthorizedHeaderSubscriberTest extends TestCase
{
    private function respond(string $path, int $status, array $headers = []): Response
    {
        $request = Request::create($path, 'POST');
        $response = new Response('{}', $status, $headers);
        $event = new ResponseEvent(
            $this->createMock(HttpKernelInterface::class),
            $request,
            HttpKernelInterface::MAIN_REQUEST,
            $response
        );

        (new McpUnauthorizedHeaderSubscriber())->onResponse($event);

        return $response;
    }

    /**
     * The expired-token 401 comes from the OAuth layer, before routing, so it
     * must be recognised by path rather than by route name (M-04 / R-08).
     */
    public function testUnauthorizedOnTheMcpEndpointGainsTheChallenge(): void
    {
        $response = $this->respond('/api/mcp', 401);

        $this->assertStringStartsWith('Bearer realm="OrangeHRM MCP"', $response->headers->get('WWW-Authenticate'));
        $this->assertStringContainsString('resource_metadata=', $response->headers->get('WWW-Authenticate'));
    }

    public function testUnauthorizedUnderASubpathStillGainsTheChallenge(): void
    {
        $response = $this->respond('/orangehrm/index.php/api/mcp', 401);

        $this->assertNotNull($response->headers->get('WWW-Authenticate'));
    }

    public function testUnauthorizedElsewhereIsUntouched(): void
    {
        $response = $this->respond('/api/v2/pim/employees', 401);

        $this->assertNull($response->headers->get('WWW-Authenticate'));
    }

    public function testSuccessOnTheMcpEndpointIsUntouched(): void
    {
        $response = $this->respond('/api/mcp', 200);

        $this->assertNull($response->headers->get('WWW-Authenticate'));
    }

    public function testExistingChallengeIsNotOverwritten(): void
    {
        $response = $this->respond('/api/mcp', 401, ['WWW-Authenticate' => 'Basic realm="x"']);

        $this->assertSame('Basic realm="x"', $response->headers->get('WWW-Authenticate'));
    }
}

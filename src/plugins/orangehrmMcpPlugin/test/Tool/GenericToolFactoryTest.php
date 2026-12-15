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

namespace OrangeHRM\Tests\Mcp\Tool;

use OrangeHRM\Mcp\Tool\ApiModules;
use OrangeHRM\Mcp\Tool\ApiVerb;
use OrangeHRM\Mcp\Tool\Rest\GenericToolFactory;
use OrangeHRM\Mcp\Tool\Rest\OpenApiLoader;
use OrangeHRM\Mcp\Tool\Rest\RestRoute;
use OrangeHRM\Mcp\Tool\Rest\RouteMap;
use OrangeHRM\Tests\Util\TestCase;

/**
 * @group Mcp
 * @group Tool
 */
class GenericToolFactoryTest extends TestCase
{
    /**
     * A write route must not become a tool, even though the route exists. The
     * switches only decide whether a tool may run; this decides whether it
     * exists at all (M-15).
     */
    public function testWriteRoutesBuildNoTool(): void
    {
        $routes = [
            'admin' => new RestRoute('GET', '/api/v2/admin/users', 'OrangeHRM\\Admin\\Api\\UserAPI', []),
            'get' => new RestRoute('GET', '/api/v2/leave/leave-types', 'OrangeHRM\\Leave\\Api\\LeaveTypeAPI', []),
            'post' => new RestRoute('POST', '/api/v2/leave/leave-types', 'OrangeHRM\\Leave\\Api\\LeaveTypeAPI', []),
            'delete' => new RestRoute('DELETE', '/api/v2/leave/leave-types/{id}', 'OrangeHRM\\Leave\\Api\\LeaveTypeAPI', []),
        ];

        $routeMap = $this->getMockBuilder(RouteMap::class)->disableOriginalConstructor()->getMock();
        $routeMap->method('all')->willReturn($routes);
        $openApi = $this->getMockBuilder(OpenApiLoader::class)->disableOriginalConstructor()->getMock();
        $openApi->method('getOperation')->willReturn(null);

        $tools = (new GenericToolFactory($routeMap, $openApi))->allTools();

        $this->assertSame(['get'], array_keys($tools), 'out-of-scope modules get no tool');
        foreach ($tools as $tool) {
            $this->assertContains(ApiVerb::fromMethod($tool->getVerb()), ApiVerb::supported());
        }
    }

    public function testOnlyTheScopedModulesAreServed(): void
    {
        $this->assertSame(['pim', 'leave', 'attendance', 'time'], ApiModules::served());
        $this->assertTrue(ApiModules::isServed('pim'));
        $this->assertFalse(ApiModules::isServed('admin'));
        $this->assertFalse(ApiModules::isServed('core'));
    }
}

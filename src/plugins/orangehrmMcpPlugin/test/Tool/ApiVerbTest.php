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

use OrangeHRM\Mcp\Tool\ApiVerb;
use OrangeHRM\Tests\Util\TestCase;

/**
 * @group Mcp
 * @group Tool
 */
class ApiVerbTest extends TestCase
{
    /**
     * The release serves reads only. Anything else must be added here
     * deliberately, and the configuration screen follows this list (M-15).
     */
    public function testOnlyReadIsServedInThisRelease(): void
    {
        $this->assertSame([ApiVerb::READ], ApiVerb::supported());
    }

    public function testEveryServedVerbIsAKnownVerb(): void
    {
        foreach (ApiVerb::supported() as $verb) {
            $this->assertContains($verb, ApiVerb::all());
        }
    }

    public function testLabelsAreHumanReadable(): void
    {
        $this->assertSame('Read', ApiVerb::label(ApiVerb::READ));
        $this->assertSame('Delete', ApiVerb::label(ApiVerb::DELETE));
    }
}

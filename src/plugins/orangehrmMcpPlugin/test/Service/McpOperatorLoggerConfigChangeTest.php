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

use OrangeHRM\Mcp\Service\McpOperatorLogger;
use OrangeHRM\Tests\Util\TestCase;

/**
 * @group Mcp
 * @group Service
 */
class McpOperatorLoggerConfigChangeTest extends TestCase
{
    public function testContextHoldsTheActorNamesAndCountOnly(): void
    {
        $context = McpOperatorLogger::configChangeContext(7, ['enabled', 'verbs'], 3);

        $this->assertSame(
            [
                'event' => 'mcp.config_changed',
                'actor_user_id' => 7,
                'changed_settings' => ['enabled', 'verbs'],
                'grid_rows_changed' => 3,
            ],
            $context
        );
    }

    /**
     * The context is the whole line, so nothing beyond the four fields may
     * appear in it.
     */
    public function testContextHasNoExtraFields(): void
    {
        $context = McpOperatorLogger::configChangeContext(1, [], 0);

        $this->assertSame(['event', 'actor_user_id', 'changed_settings', 'grid_rows_changed'], array_keys($context));
    }
}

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

use OrangeHRM\Mcp\Service\McpConfigChange;
use OrangeHRM\Tests\Util\TestCase;

/**
 * @group Mcp
 * @group Service
 */
class McpConfigChangeTest extends TestCase
{
    private function snapshot(bool $enabled = false, array $verbs = ['read' => true], array $roles = [1, 2]): array
    {
        return ['enabled' => $enabled, 'verbs' => $verbs, 'allowed_role_ids' => $roles];
    }

    public function testSavingTheSameValuesIsNoChange(): void
    {
        $this->assertSame([], McpConfigChange::changedSettings($this->snapshot(), $this->snapshot()));
    }

    public function testOnlyTheSettingThatMovedIsNamed(): void
    {
        $changed = McpConfigChange::changedSettings($this->snapshot(false), $this->snapshot(true));

        $this->assertSame(['enabled'], $changed);
    }

    /**
     * Role ids posted in another order are the same setting; reporting them
     * would make every save look like a change.
     */
    public function testReorderingRoleIdsIsNoChange(): void
    {
        $this->assertSame(
            [],
            McpConfigChange::changedSettings($this->snapshot(false, [], [1, 2, 3]), $this->snapshot(false, [], [3, 1, 2]))
        );
    }

    public function testReorderingVerbSwitchesIsNoChange(): void
    {
        $this->assertSame(
            [],
            McpConfigChange::changedSettings(
                $this->snapshot(false, ['read' => true, 'create' => false]),
                $this->snapshot(false, ['create' => false, 'read' => true])
            )
        );
    }

    public function testAVerbSwitchChangeNamesTheSettingNotTheVerb(): void
    {
        $changed = McpConfigChange::changedSettings(
            $this->snapshot(false, ['read' => true, 'create' => false]),
            $this->snapshot(false, ['read' => true, 'create' => true])
        );

        $this->assertSame(['verbs'], $changed);
    }

    /**
     * The log records that a setting moved, never what it moved to.
     */
    public function testChangedNamesNeverCarryValues(): void
    {
        $changed = McpConfigChange::changedSettings(
            $this->snapshot(false, [], [1]),
            $this->snapshot(true, [], [99])
        );

        $this->assertSame(['allowed_role_ids', 'enabled'], $changed);
        $this->assertStringNotContainsString('99', json_encode($changed));
    }

    public function testDetailsRecordWhatEachSettingWasAndBecame(): void
    {
        $details = McpConfigChange::details(
            $this->snapshot(false, ['read' => true, 'create' => false], [1]),
            $this->snapshot(true, ['read' => true, 'create' => true], [1]),
            []
        );

        $this->assertSame(['before' => false, 'after' => true], $details['enabled']);
        $this->assertSame(
            ['before' => ['read' => true, 'create' => false], 'after' => ['read' => true, 'create' => true]],
            $details['verbs']
        );
        $this->assertArrayNotHasKey('allowed_role_ids', $details, 'roles did not move');
        $this->assertArrayNotHasKey('tools', $details);
    }

    public function testDetailsNameTheRolesAddedAndRemoved(): void
    {
        $details = McpConfigChange::details(
            $this->snapshot(false, [], [1, 2]),
            $this->snapshot(false, [], [2, 3]),
            []
        );

        $this->assertSame(['added' => [3], 'removed' => [1]], $details['allowed_role_ids']);
    }

    public function testDetailsCarryTheToolsThatChanged(): void
    {
        $tools = [
            'OrangeHRM\\Leave\\Api\\LeaveTypeAPI' => [
                'before' => ['read' => false, 'create' => false, 'update' => false, 'delete' => false],
                'after' => ['read' => true, 'create' => false, 'update' => false, 'delete' => false],
            ],
        ];

        $details = McpConfigChange::details($this->snapshot(), $this->snapshot(), $tools);

        $this->assertSame($tools, $details['tools']);
    }

    public function testNoChangeHasNoDetails(): void
    {
        $this->assertSame([], McpConfigChange::details($this->snapshot(), $this->snapshot(), []));
    }
}

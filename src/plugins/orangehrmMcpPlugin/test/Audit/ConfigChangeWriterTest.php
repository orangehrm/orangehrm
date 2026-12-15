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

namespace OrangeHRM\Tests\Mcp\Audit;

use DateTime;
use DateTimeZone;
use OrangeHRM\Mcp\Audit\ConfigChangeWriter;
use OrangeHRM\Tests\Util\TestCase;

/**
 * @group Mcp
 * @group Audit
 */
class ConfigChangeWriterTest extends TestCase
{
    private function recordedAt(): DateTime
    {
        return new DateTime('2026-12-14 04:05:06', new DateTimeZone('UTC'));
    }

    public function testRowHoldsTheActorNamesDetailsAndCount(): void
    {
        $row = ConfigChangeWriter::row(7, ['enabled', 'verbs'], ['enabled' => ['before' => false, 'after' => true]], 2, $this->recordedAt());

        $this->assertSame(7, $row['actor_user_id']);
        $this->assertSame('enabled,verbs', $row['changed_settings']);
        $this->assertSame(2, $row['grid_rows_changed']);
        $this->assertSame('2026-12-14 04:05:06', $row['created_at']);
        $this->assertSame(['enabled' => ['before' => false, 'after' => true]], json_decode($row['details'], true));
    }

    public function testRowHasExactlyTheColumnsTheTableHas(): void
    {
        $row = ConfigChangeWriter::row(1, [], [], 0, $this->recordedAt());

        $this->assertSame(
            ['actor_user_id', 'changed_settings', 'grid_rows_changed', 'details', 'created_at'],
            array_keys($row)
        );
    }

    /**
     * The details column is TEXT, which holds 65 535 bytes. A save that moves
     * every grid row (about 190 today) with long class names must still fit.
     */
    public function testAFullGridSaveFitsTheDetailsColumn(): void
    {
        $tools = [];
        for ($i = 0; $i < 200; $i++) {
            $name = 'OrangeHRM\\\\Some\\\\Very\\\\Long\\\\Namespace\\\\Api\\\\' . str_repeat('X', 90) . $i . 'API';
            $tools[$name] = [
                'before' => ['read' => false, 'create' => false, 'update' => false, 'delete' => false],
                'after' => ['read' => true, 'create' => true, 'update' => true, 'delete' => true],
            ];
        }

        $row = ConfigChangeWriter::row(1, ['tools'], ['tools' => $tools], 200, $this->recordedAt());

        $this->assertLessThan(65535, strlen($row['details']));
    }
}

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

namespace OrangeHRM\Mcp\Audit;

use DateTime;
use DateTimeZone;
use Doctrine\DBAL\Connection;

/**
 * Writes the durable record of an MCP configuration change (M-09). The row is
 * written inside the save's transaction, so a change cannot be saved without
 * its record.
 */
class ConfigChangeWriter
{
    public const TABLE = 'ohrm_mcp_config_change_log';

    /**
     * @param string[] $changedSettings names of the settings that moved
     * @param array $details what each moved from and to, and which tools changed
     */
    public function write(
        Connection $connection,
        int $actorUserId,
        array $changedSettings,
        array $details,
        int $toolsChanged
    ): void {
        $connection->insert(
            self::TABLE,
            self::row(
                $actorUserId,
                $changedSettings,
                $details,
                $toolsChanged,
                new DateTime('now', new DateTimeZone('UTC'))
            )
        );
    }

    /**
     * The column values for one record. Pure, so the shape can be tested
     * without a database.
     */
    public static function row(
        int $actorUserId,
        array $changedSettings,
        array $details,
        int $toolsChanged,
        DateTime $at
    ): array {
        return [
            'actor_user_id' => $actorUserId,
            'changed_settings' => implode(',', $changedSettings),
            'grid_rows_changed' => $toolsChanged,
            'details' => (string) json_encode($details, JSON_UNESCAPED_SLASHES),
            'created_at' => $at->format('Y-m-d H:i:s'),
        ];
    }
}

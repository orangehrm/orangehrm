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

namespace OrangeHRM\Mcp\Service;

/**
 * Names the MCP settings that differ between two snapshots (M-09 / R-23).
 *
 * Only names are reported, never values: the log records that a switch moved,
 * and the change itself is visible on the screen.
 */
class McpConfigChange
{
    /**
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     * @return string[] names of the settings whose values differ, in name order
     */
    public static function changedSettings(array $before, array $after): array
    {
        $names = array_unique(array_merge(array_keys($before), array_keys($after)));
        sort($names);

        $changed = [];
        foreach ($names as $name) {
            if (self::normalise($before[$name] ?? null) !== self::normalise($after[$name] ?? null)) {
                $changed[] = (string) $name;
            }
        }
        return $changed;
    }

    /**
     * The full record of one save: what each changed setting was and became,
     * which role ids were added or removed, and which tools moved with their
     * before and after flags. Only the settings that actually changed appear.
     *
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     * @param array<string, array{before: array, after: array}> $toolChanges
     */
    public static function details(array $before, array $after, array $toolChanges): array
    {
        $details = [];

        if (($before['enabled'] ?? false) !== ($after['enabled'] ?? false)) {
            $details['enabled'] = ['before' => $before['enabled'] ?? false, 'after' => $after['enabled'] ?? false];
        }
        if (self::normalise($before['verbs'] ?? []) !== self::normalise($after['verbs'] ?? [])) {
            $details['verbs'] = ['before' => $before['verbs'] ?? [], 'after' => $after['verbs'] ?? []];
        }

        $roles = self::roleChanges($before['allowed_role_ids'] ?? [], $after['allowed_role_ids'] ?? []);
        if ($roles['added'] !== [] || $roles['removed'] !== []) {
            $details['allowed_role_ids'] = $roles;
        }

        if ($toolChanges !== []) {
            $details['tools'] = $toolChanges;
        }
        return $details;
    }

    /**
     * @param int[] $before
     * @param int[] $after
     * @return array{added: int[], removed: int[]}
     */
    public static function roleChanges(array $before, array $after): array
    {
        $added = array_values(array_diff($after, $before));
        $removed = array_values(array_diff($before, $after));
        sort($added);
        sort($removed);

        return ['added' => $added, 'removed' => $removed];
    }

    /**
     * Order must not count as a change: the same role ids in another order, or
     * the same verb switches in another key order, are the same setting.
     */
    private static function normalise($value): string
    {
        if (is_array($value)) {
            if (self::isList($value)) {
                sort($value);
            } else {
                ksort($value);
            }
        }
        return (string) json_encode($value);
    }

    private static function isList(array $value): bool
    {
        return $value === [] || array_keys($value) === range(0, count($value) - 1);
    }
}

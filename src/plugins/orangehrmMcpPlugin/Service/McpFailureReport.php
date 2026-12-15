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

use Throwable;

/**
 * Builds the server-side record of an internal failure, so an "Internal error"
 * the assistant reports can be matched to its cause by correlation id (M-08 /
 * R-24).
 *
 * The trace is written without frame arguments. Arguments can carry the bearer
 * token or an employee's data, and the log is not the place for either.
 */
class McpFailureReport
{
    public const MAX_TRACE_BYTES = 2048;
    public const MAX_MESSAGE_CHARS = 300;

    /**
     * Patterns removed from exception messages before they reach the log. An
     * exception message is free text written by whoever threw it, so it can
     * carry a token, an email address or an employee's data; none of that
     * belongs in a log line.
     */
    private const REDACTIONS = [
        '/Bearer\s+[A-Za-z0-9\-._~+\/]+=*/i' => 'Bearer [redacted]',
        '/[A-Za-z0-9_\-.]{24,}/' => '[redacted]',
        '/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}/' => '[redacted-email]',
    ];

    /**
     * @return array{correlation_id: string, where: string, causes: array, trace: string}
     */
    public static function describe(Throwable $e, string $correlationId, string $where): array
    {
        $causes = [];
        $root = $e;
        for ($current = $e; $current !== null; $current = $current->getPrevious()) {
            $causes[] = [
                'class' => get_class($current),
                'message' => self::redact($current->getMessage()),
            ];
            $root = $current;
        }

        return [
            'correlation_id' => $correlationId,
            'where' => $where,
            'causes' => $causes,
            'trace' => self::formatTrace($root),
        ];
    }

    /**
     * Removes what should not be logged from a message, and caps its length.
     */
    public static function redact(string $message): string
    {
        foreach (self::REDACTIONS as $pattern => $replacement) {
            $message = (string) preg_replace($pattern, $replacement, $message);
        }

        return mb_strlen($message) > self::MAX_MESSAGE_CHARS
            ? mb_substr($message, 0, self::MAX_MESSAGE_CHARS) . '...'
            : $message;
    }

    /**
     * The innermost exception's frames, one per line, without arguments.
     */
    private static function formatTrace(Throwable $root): string
    {
        $lines = [];
        foreach ($root->getTrace() as $index => $frame) {
            $lines[] = sprintf(
                '#%d %s%s%s() at %s:%s',
                $index,
                $frame['class'] ?? '',
                $frame['type'] ?? '',
                $frame['function'] ?? '',
                $frame['file'] ?? '?',
                $frame['line'] ?? '?'
            );
        }
        $text = sprintf("%s:%d\n%s", $root->getFile(), $root->getLine(), implode("\n", $lines));

        return strlen($text) > self::MAX_TRACE_BYTES ? substr($text, 0, self::MAX_TRACE_BYTES) : $text;
    }
}

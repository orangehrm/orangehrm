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

use OrangeHRM\Mcp\Service\McpFailureReport;
use OrangeHRM\Tests\Util\TestCase;
use RuntimeException;

/**
 * @group Mcp
 * @group Service
 */
class McpFailureReportTest extends TestCase
{
    private function leakToken(string $bearerToken): void
    {
        throw new RuntimeException('boom');
    }

    private function deep(int $depth): void
    {
        if ($depth === 0) {
            throw new RuntimeException('deep');
        }
        $this->deep($depth - 1);
    }

    public function testReportCarriesTheCorrelationIdAndWhere(): void
    {
        $report = McpFailureReport::describe(new RuntimeException('x'), 'abc123', 'dispatch');

        $this->assertSame('abc123', $report['correlation_id']);
        $this->assertSame('dispatch', $report['where']);
    }

    /**
     * The client sees the wrapper's error; the log must name the root cause.
     */
    public function testEveryCauseInTheChainIsListed(): void
    {
        $root = new RuntimeException('database went away');
        $wrapper = new RuntimeException('Tool dispatch failed', 0, $root);

        $report = McpFailureReport::describe($wrapper, 'abc123', 'dispatch');

        $this->assertSame(
            [
                ['class' => RuntimeException::class, 'message' => 'Tool dispatch failed'],
                ['class' => RuntimeException::class, 'message' => 'database went away'],
            ],
            $report['causes']
        );
    }

    /**
     * The bearer token is a frame argument of leakToken(). The trace must name
     * the frame and leave the argument out.
     */
    public function testTraceNamesFramesButNeverTheirArguments(): void
    {
        $secret = 'eyJsecret.bearer.token';
        try {
            $this->leakToken($secret);
            $this->fail('expected an exception');
        } catch (RuntimeException $e) {
            $report = McpFailureReport::describe($e, 'abc123', 'dispatch');
        }

        $this->assertStringContainsString('leakToken()', $report['trace']);
        $this->assertStringNotContainsString($secret, $report['trace']);
        $this->assertStringNotContainsString($secret, json_encode($report));
    }

    public function testTraceIsCappedAtTwoKilobytes(): void
    {
        try {
            $this->deep(200);
            $this->fail('expected an exception');
        } catch (RuntimeException $e) {
            $report = McpFailureReport::describe($e, 'abc123', 'dispatch');
        }

        $this->assertLessThanOrEqual(McpFailureReport::MAX_TRACE_BYTES, strlen($report['trace']));
    }

    /**
     * An exception message is free text. A token, an email address or a long
     * opaque value in it must not reach the log.
     */
    public function testMessagesAreRedactedBeforeTheyAreLogged(): void
    {
        $message = McpFailureReport::redact(
            'lookup failed for Bearer eyJhbGciOi.payload-part for jane.doe@example.com key ABCDEFGHIJKLMNOPQRSTUVWX12'
        );

        $this->assertStringNotContainsString('eyJhbGciOi', $message);
        $this->assertStringNotContainsString('jane.doe@example.com', $message);
        $this->assertStringNotContainsString('ABCDEFGHIJKLMNOPQRSTUVWX12', $message);
        $this->assertStringContainsString('lookup failed', $message, 'ordinary words survive');
    }

    public function testAnOrdinaryMessageIsUnchanged(): void
    {
        $this->assertSame('Tool execution failed', McpFailureReport::redact('Tool execution failed'));
    }

    public function testALongMessageIsCapped(): void
    {
        $message = McpFailureReport::redact(str_repeat('word ', 200));

        $this->assertLessThanOrEqual(McpFailureReport::MAX_MESSAGE_CHARS + 3, mb_strlen($message));
    }
}

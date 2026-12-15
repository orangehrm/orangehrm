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

namespace OrangeHRM\Tests\Mcp\Method;

use OrangeHRM\Mcp\Audit\AuditWriter;
use OrangeHRM\Mcp\JsonRpc\Envelope;
use OrangeHRM\Mcp\JsonRpc\EnvelopeException;
use OrangeHRM\Mcp\Method\ToolsCallHandler;
use OrangeHRM\Mcp\Session\SessionContext;
use OrangeHRM\Mcp\Tool\Rest\GenericTool;
use OrangeHRM\Mcp\Tool\Rest\RestRoute;
use OrangeHRM\Mcp\Tool\RestDispatcher;
use OrangeHRM\Mcp\Tool\ToolPolicyGate;
use OrangeHRM\Mcp\Tool\ToolRegistry;
use OrangeHRM\Tests\Util\TestCase;

/**
 * @group Mcp
 * @group Method
 */
class ToolsCallHandlerTest extends TestCase
{
    private const LEAVE_TYPE_API = 'OrangeHRM\\Leave\\Api\\LeaveTypeAPI';

    private AuditWriter $auditWriter;

    private RestDispatcher $dispatcher;

    private ToolPolicyGate $gate;

    private GenericTool $tool;

    protected function setUp(): void
    {
        $this->auditWriter = $this->getMockBuilder(AuditWriter::class)->disableOriginalConstructor()->getMock();
        $this->dispatcher = $this->getMockBuilder(RestDispatcher::class)->disableOriginalConstructor()->getMock();
        $this->gate = $this->getMockBuilder(ToolPolicyGate::class)->disableOriginalConstructor()->getMock();
        $this->gate->method('isAllowed')->willReturn(true);
        $this->tool = new GenericTool(new RestRoute('GET', '/api/v2/leave/leave-types', self::LEAVE_TYPE_API, []));
    }

    private function handler(): ToolsCallHandler
    {
        $session = $this->getMockBuilder(SessionContext::class)->disableOriginalConstructor()->getMock();
        $session->method('getSessionId')->willReturn('session-1');
        $session->method('getClientId')->willReturn('client-1');

        return new ToolsCallHandler(
            new ToolRegistry([$this->tool]),
            $this->dispatcher,
            $this->auditWriter,
            $session,
            $this->gate
        );
    }

    private function call(string $name): Envelope
    {
        return Envelope::fromPayload([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/call',
            'params' => ['name' => $name, 'arguments' => []],
        ]);
    }

    /**
     * A call that names no tool used to leave no trace at all (M-03 / R-18).
     */
    public function testUnknownToolIsAudited(): void
    {
        $this->auditWriter->expects($this->once())
            ->method('write')
            ->with(
                $this->anything(),
                'session-1',
                'no.such.tool',
                '',
                '',
                [],
                'unknown_tool',
                0,
                'client-1'
            );

        $this->expectException(EnvelopeException::class);
        $this->handler()->handle($this->call('no.such.tool'));
    }

    public function testPolicyRefusalIsAudited(): void
    {
        $this->gate = $this->getMockBuilder(ToolPolicyGate::class)->disableOriginalConstructor()->getMock();
        $this->gate->method('isAllowed')->willReturn(false);
        $this->gate->method('isBlockedByVerbSwitch')->willReturn(false);
        $this->gate->method('refusalReason')->willReturn('Not permitted');

        $this->auditWriter->expects($this->once())
            ->method('write')
            ->with(
                $this->anything(),
                'session-1',
                $this->tool->getName(),
                $this->tool->getPath(),
                'GET',
                [],
                'denied_policy',
                0,
                'client-1'
            );

        $this->expectException(EnvelopeException::class);
        $this->handler()->handle($this->call($this->tool->getName()));
    }

    /**
     * A half document is worse than a refusal the model can act on, so an
     * oversized result is replaced whole rather than truncated (M-01 / R-03).
     */
    public function testOversizedResultIsRefusedNotTruncated(): void
    {
        $this->dispatcher->method('dispatch')->willReturn([
            'status' => 200,
            'payload' => ['data' => [str_repeat('x', ToolsCallHandler::MAX_RESULT_BYTES + 1)]],
        ]);

        $result = $this->handler()->handle($this->call($this->tool->getName()));

        $this->assertTrue($result['isError']);
        $this->assertStringStartsWith('Result too large', $result['content'][0]['text']);
    }

    public function testResultWithinTheLimitIsReturned(): void
    {
        $this->dispatcher->method('dispatch')->willReturn([
            'status' => 200,
            'payload' => ['data' => [['id' => 1]]],
        ]);

        $result = $this->handler()->handle($this->call($this->tool->getName()));

        $this->assertFalse($result['isError']);
        $this->assertStringContainsString('"id": 1', $result['content'][0]['text']);
    }
}

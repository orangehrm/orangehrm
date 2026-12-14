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

namespace OrangeHRM\Mcp\Method;

use OrangeHRM\Core\Traits\Auth\AuthUserTrait;
use OrangeHRM\Mcp\Audit\AuditWriter;
use OrangeHRM\Mcp\JsonRpc\Envelope;
use OrangeHRM\Mcp\JsonRpc\EnvelopeException;
use OrangeHRM\Mcp\JsonRpc\ErrorCode;
use OrangeHRM\Mcp\Session\SessionContext;
use OrangeHRM\Mcp\Tool\RestDispatcher;
use OrangeHRM\Mcp\Tool\ToolPolicyGate;
use OrangeHRM\Mcp\Tool\ToolRegistry;
use Throwable;

/**
 * MCP `tools/call`.
 *
 * Every invocation writes an audit row before returning, including failures.
 * A tool-level failure (the endpoint said no) comes back as a normal result
 * with isError set, per the MCP spec; only protocol-level problems become
 * JSON-RPC errors.
 */
class ToolsCallHandler implements MethodHandlerInterface
{
    use AuthUserTrait;

    /**
     * Largest tool result returned to the assistant, in bytes (M-01 / R-03).
     */
    public const MAX_RESULT_BYTES = 200000;

    private ToolRegistry $registry;

    private RestDispatcher $dispatcher;

    private AuditWriter $auditWriter;

    private SessionContext $sessionContext;

    private ToolPolicyGate $gate;

    private ?DiscoverToolsHandler $discovery;

    public function __construct(
        ToolRegistry $registry,
        RestDispatcher $dispatcher,
        AuditWriter $auditWriter,
        SessionContext $sessionContext,
        ToolPolicyGate $gate,
        ?DiscoverToolsHandler $discovery = null
    ) {
        $this->registry = $registry;
        $this->dispatcher = $dispatcher;
        $this->auditWriter = $auditWriter;
        $this->sessionContext = $sessionContext;
        $this->gate = $gate;
        $this->discovery = $discovery;
    }

    public function getMethodName(): string
    {
        return 'tools/call';
    }

    public function handle(Envelope $envelope)
    {
        $params = $envelope->getParams();
        $name = $params['name'] ?? null;
        $arguments = $params['arguments'] ?? [];

        if (!is_string($name) || $name === '') {
            throw new EnvelopeException(
                ErrorCode::INVALID_PARAMS,
                'Invalid params: `name` is required',
                ['category' => ErrorCode::CATEGORY_VALIDATION]
            );
        }
        if (!is_array($arguments)) {
            throw new EnvelopeException(
                ErrorCode::INVALID_PARAMS,
                'Invalid params: `arguments` must be an object',
                ['category' => ErrorCode::CATEGORY_VALIDATION]
            );
        }

        // The discovery meta-tool is answered here rather than dispatched: it
        // searches the catalog instead of calling a REST endpoint.
        if ($this->discovery !== null && $name === $this->discovery->getName()) {
            return $this->discovery->search($arguments);
        }

        $tool = $this->registry->get($name);
        if ($tool === null) {
            // Refusals are audited too (M-03): an unknown name is exactly what
            // someone reviewing an incident wants to see.
            $this->audit($name, '', '', $arguments, 'unknown_tool', 0);
            throw new EnvelopeException(
                ErrorCode::METHOD_NOT_FOUND,
                sprintf('Unknown tool `%s`', $name),
                ['category' => ErrorCode::CATEGORY_NOT_FOUND, 'tool' => $name]
            );
        }

        // Re-check the administrator's configuration at dispatch. Filtering
        // tools/list is a convenience; this is the control. Covers the four
        // verb switches and the per-class permission rows alike.
        if (!$this->gate->isAllowed($tool)) {
            $verbBlock = $this->gate->isBlockedByVerbSwitch($tool);
            $this->audit(
                $tool->getName(),
                $tool->getPath(),
                strtoupper($tool->getVerb()),
                $arguments,
                'denied_policy',
                0
            );
            throw new EnvelopeException(
                $verbBlock ? ErrorCode::READ_ONLY_MODE : ErrorCode::UNAUTHENTICATED,
                $this->gate->refusalReason($tool),
                [
                    'category' => $verbBlock
                        ? ErrorCode::CATEGORY_READ_ONLY
                        : ErrorCode::CATEGORY_AUTHORIZATION,
                    'tool' => $tool->getName(),
                ]
            );
        }

        $startedAt = microtime(true);
        $status = 'error';
        $result = null;
        $thrown = null;

        try {
            $dispatched = $this->dispatcher->dispatch($tool, $arguments);
            $status = (string) $dispatched['status'];
            $result = $this->toToolResult($dispatched);
        } catch (EnvelopeException $e) {
            $status = 'denied';
            $thrown = $e;
        } catch (Throwable $e) {
            $status = 'exception';
            $thrown = $e;
        }

        $latencyMs = (int) round((microtime(true) - $startedAt) * 1000);

        // Audit first, then decide what to return. A failure to audit overrides
        // whatever the call produced (NFR-R3).
        $this->audit(
            $tool->getName(),
            $tool->getPath(),
            strtoupper($tool->getVerb()),
            $arguments,
            $status,
            $latencyMs
        );

        if ($thrown instanceof EnvelopeException) {
            throw $thrown;
        }
        if ($thrown !== null) {
            throw new EnvelopeException(
                ErrorCode::INTERNAL_ERROR,
                'Tool execution failed',
                ['category' => ErrorCode::CATEGORY_INTERNAL, 'tool' => $tool->getName()],
                $thrown
            );
        }

        return $result;
    }

    /**
     * Map a REST response onto an MCP tool result. Non-2xx becomes a tool-level
     * error (isError), which the model can read and recover from, rather than a
     * JSON-RPC error that reads as a protocol fault.
     */
    private function toToolResult(array $dispatched): array
    {
        $status = (int) $dispatched['status'];
        $payload = $dispatched['payload'];
        $isError = $status < 200 || $status >= 300;

        $body = $isError
            ? ($payload['error'] ?? ['status' => $status])
            : ($payload['data'] ?? $payload);

        $text = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        if ($text === false) {
            $text = '{}';
        }

        // A half document is worse than a refusal the model can act on, so an
        // oversized result is replaced whole, never truncated (M-01).
        if (strlen($text) > self::MAX_RESULT_BYTES) {
            return [
                'content' => [[
                    'type' => 'text',
                    'text' => sprintf(
                        'Result too large (%d bytes, limit %d). Narrow the query or page with `offset`.',
                        strlen($text),
                        self::MAX_RESULT_BYTES
                    ),
                ]],
                'isError' => true,
            ];
        }

        $result = [
            'content' => [
                ['type' => 'text', 'text' => $text],
            ],
            'isError' => $isError,
        ];

        if (!$isError && isset($payload['meta']) && $payload['meta'] !== []) {
            $result['_meta'] = ['orangehrm' => $payload['meta']];
        }

        return $result;
    }

    private function audit(
        string $toolName,
        string $path,
        string $verb,
        array $arguments,
        string $status,
        int $latencyMs
    ): void {
        $this->auditWriter->write(
            $this->resolveUserId(),
            $this->sessionContext->getSessionId(),
            $toolName,
            $path,
            $verb,
            $arguments,
            $status,
            $latencyMs,
            $this->sessionContext->getClientId()
        );
    }

    private function resolveUserId(): ?int
    {
        try {
            $userId = $this->getAuthUser()->getUserId();
            return $userId === null ? null : (int) $userId;
        } catch (Throwable $e) {
            return null;
        }
    }
}

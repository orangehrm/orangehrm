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

namespace OrangeHRM\Mcp\Tool;

use OrangeHRM\Core\Controller\Rest\V2\GenericRestController;
use OrangeHRM\Core\Traits\ServiceContainerTrait;
use OrangeHRM\Core\Traits\UserRoleManagerTrait;
use OrangeHRM\Framework\Http\Request as HttpRequest;
use OrangeHRM\Framework\Http\Response as HttpResponse;
use OrangeHRM\Mcp\JsonRpc\EnvelopeException;
use OrangeHRM\Mcp\JsonRpc\ErrorCode;
use OrangeHRM\Mcp\Traits\Service\ModuleServiceTrait;
use Throwable;

/**
 * The only sanctioned way an MCP tool reaches data.
 *
 * Two protections that guard the REST surface live in kernel event subscribers,
 * so an in-process call skips them and must replicate them here:
 *
 *  - ApiAuthorizationSubscriber (CONTROLLER event) -- the ohrm_api_permission
 *    data-group RBAC check, by HTTP verb.
 *  - ModuleNotAvailableSubscriber (REQUEST event) -- refuses /api/v2/<module>
 *    when that module is disabled.
 *
 * Request validation is *not* replicated, because it runs inside
 * AbstractRestController::handle(); dispatching through GenericRestController
 * keeps it. Instantiating an API class directly would lose both the RBAC check
 * and validation, which is why that is forbidden (see the plugin README).
 */
class RestDispatcher
{
    use UserRoleManagerTrait;
    use ModuleServiceTrait;
    use ServiceContainerTrait;

    /**
     * Largest `limit` an assistant may ask for in one read (M-01 / R-03).
     */
    public const MAX_LIMIT = 100;

    /**
     * Resolved grants, keyed by API class and verb, for the life of the request.
     *
     * tools/list asks about every tool in the catalog, and the generic router
     * contributes hundreds. Many share an API class -- every route under one
     * endpoint family does -- so without this the same grant is resolved dozens
     * of times and tools/list spends most of its time in the permission layer.
     *
     * Request-scoped on purpose. The session-scoped PermissionProfile of Story
     * 2.7 is the real answer; this is the cheap correct version until then.
     *
     * @var array<string,bool>
     */
    private array $grantCache = [];

    /**
     * @var string[]|null enabled module names, resolved once per request
     */
    private ?array $enabledModules = null;

    /**
     * Dispatch a tool call into the REST pipeline as the authenticated user.
     *
     * Takes the raw tool arguments rather than pre-split parameters, so that
     * splitting them into path placeholders and the rest happens in exactly one
     * place for both curated and generic tools, under every verb.
     *
     * @return array{status:int,payload:array} decoded REST response
     * @throws EnvelopeException on RBAC denial, a disabled module, or a missing
     *                           path parameter
     */
    public function dispatch(ToolInterface $tool, array $arguments): array
    {
        $method = strtoupper($tool->getVerb());

        $this->assertNotRestricted($tool);
        $this->assertModuleEnabled($tool);
        $this->assertPermitted($tool);

        $path = $this->expandPath($tool, $arguments);
        $params = $tool->buildParams($arguments);
        $this->assertLimitWithinBounds($tool, $method, $params);

        $httpRequest = HttpRequest::create($path, $method);
        $httpRequest->headers->set('Content-Type', 'application/json');
        if ($method === HttpRequest::METHOD_GET) {
            $httpRequest->query->add($params);
        } else {
            // Written straight into the request bag rather than as a JSON body,
            // because that is where Api\V2\Request reads body parameters from.
            // Encoding JSON here would rely on whatever parses it for real HTTP
            // requests, which an in-process dispatch never goes through.
            $httpRequest->request->add($params);
        }
        $httpRequest->attributes->set('_api', $tool->getApiClass());
        // Replicate the route's `defaults` block; see ToolInterface::getRouteAttributes().
        foreach ($tool->getRouteAttributes() as $name => $value) {
            $httpRequest->attributes->set($name, $value);
        }
        // Path placeholders also travel as request attributes, the way the
        // router would have supplied them.
        foreach ($this->extractPathParams($tool, $arguments) as $name => $value) {
            $httpRequest->attributes->set($name, $value);
        }

        try {
            $httpResponse = $this->handleInProcess($httpRequest);
        } catch (Throwable $e) {
            throw new EnvelopeException(
                ErrorCode::INTERNAL_ERROR,
                'Tool dispatch failed',
                ['category' => ErrorCode::CATEGORY_INTERNAL, 'tool' => $tool->getName()],
                $e
            );
        }

        $decoded = json_decode((string) $httpResponse->getContent(), true);

        return [
            'status' => $httpResponse->getStatusCode(),
            'payload' => is_array($decoded) ? $decoded : [],
        ];
    }

    /**
     * The REST layer treats `limit=0` as "no limit" (Endpoint::getLimit), so a
     * single tool call could dump a whole table. Reads are paginated for the
     * assistant: the limit must be a positive number no larger than MAX_LIMIT.
     */
    private function assertLimitWithinBounds(ToolInterface $tool, string $method, array $params): void
    {
        if ($method !== HttpRequest::METHOD_GET || !array_key_exists('limit', $params)) {
            return;
        }
        $limit = filter_var($params['limit'], FILTER_VALIDATE_INT);
        if ($limit === false || $limit < 1 || $limit > self::MAX_LIMIT) {
            throw new EnvelopeException(
                ErrorCode::INVALID_PARAMS,
                sprintf('`limit` must be between 1 and %d', self::MAX_LIMIT),
                [
                    'category' => ErrorCode::CATEGORY_VALIDATION,
                    'tool' => $tool->getName(),
                    'parameter' => 'limit',
                ]
            );
        }
    }

    /**
     * The one call into the REST pipeline, extracted so a test can see what was
     * dispatched. Everything else in this class decides *whether* to dispatch;
     * this is the dispatch.
     */
    protected function handleInProcess(HttpRequest $httpRequest): HttpResponse
    {
        return (new GenericRestController())->handle($httpRequest);
    }

    /**
     * Substitutes `{placeholder}` segments in the tool's path from the supplied
     * arguments.
     *
     * A missing placeholder is a client error rather than something to paper
     * over: dispatching `/api/v2/pim/employees/{empNumber}` with the braces
     * intact would 404 confusingly.
     *
     * @throws EnvelopeException when a placeholder has no argument
     */
    private function expandPath(ToolInterface $tool, array $arguments): string
    {
        $path = $tool->getPath();
        if (strpos($path, '{') === false) {
            return $path;
        }

        $matches = [];
        preg_match_all('/\{([A-Za-z_][A-Za-z0-9_]*)\}/', $path, $matches);
        foreach ($matches[1] as $name) {
            if (!array_key_exists($name, $arguments) || $arguments[$name] === null) {
                throw new EnvelopeException(
                    ErrorCode::INVALID_PARAMS,
                    sprintf('Missing required argument `%s`', $name),
                    [
                        'category' => ErrorCode::CATEGORY_VALIDATION,
                        'tool' => $tool->getName(),
                        'parameter' => $name,
                    ]
                );
            }
            $path = str_replace('{' . $name . '}', rawurlencode((string) $arguments[$name]), $path);
        }

        return $path;
    }

    /**
     * @return array<string,mixed> placeholder name to supplied value
     */
    private function extractPathParams(ToolInterface $tool, array $arguments): array
    {
        $matches = [];
        preg_match_all('/\{([A-Za-z_][A-Za-z0-9_]*)\}/', $tool->getPath(), $matches);

        $params = [];
        foreach ($matches[1] as $name) {
            if (array_key_exists($name, $arguments)) {
                $params[$name] = $arguments[$name];
            }
        }
        return $params;
    }

    /**
     * Product-level exclusion, checked again at dispatch.
     *
     * RouteMap already prevents restricted endpoints becoming generic tools, so
     * this only fires if a *curated* tool is pointed at a restricted API class,
     * or if the generic filter is ever bypassed. Cheap, and the failure mode it
     * guards against is exposing credentials.
     *
     * @throws EnvelopeException
     */
    private function assertNotRestricted(ToolInterface $tool): void
    {
        $method = strtoupper($tool->getVerb());
        if (RestrictedApis::isAllowed($tool->getApiClass(), $method)) {
            return;
        }
        throw new EnvelopeException(
            ErrorCode::UNAUTHENTICATED,
            RestrictedApis::refusalReason($tool->getApiClass(), $method),
            ['category' => ErrorCode::CATEGORY_AUTHORIZATION, 'tool' => $tool->getName()]
        );
    }

    /**
     * Replicates ModuleNotAvailableSubscriber for in-process calls.
     *
     * @throws EnvelopeException
     */
    private function assertModuleEnabled(ToolInterface $tool): void
    {
        if (!in_array($tool->getModule(), $this->enabledModules(), true)) {
            throw new EnvelopeException(
                ErrorCode::INVALID_REQUEST,
                sprintf('The `%s` module is disabled on this instance', $tool->getModule()),
                [
                    'category' => ErrorCode::CATEGORY_BUSINESS_RULE,
                    'module' => $tool->getModule(),
                    'tool' => $tool->getName(),
                ]
            );
        }
    }

    /**
     * Replicates ApiAuthorizationSubscriber for in-process calls, against the
     * grant that matches the tool's verb.
     *
     * Checking canRead() for a delete would be worse than no check at all: it
     * would look like enforcement in review while letting anyone who may read
     * an endpoint destroy through it.
     *
     * @throws EnvelopeException
     */
    private function assertPermitted(ToolInterface $tool): void
    {
        if (!$this->isPermitted($tool->getApiClass(), $tool->getVerb())) {
            throw new EnvelopeException(
                ErrorCode::UNAUTHENTICATED,
                'You do not have permission to use this tool',
                [
                    'category' => ErrorCode::CATEGORY_AUTHORIZATION,
                    'tool' => $tool->getName(),
                ]
            );
        }
    }

    /**
     * Visibility probe for tools/list. Same grant check as dispatch, without
     * throwing -- so the catalog can be filtered to what the user may invoke.
     * Dispatch re-checks regardless (defense in depth).
     */
    public function isVisibleTo(ToolInterface $tool): bool
    {
        try {
            if (!RestrictedApis::isAllowed($tool->getApiClass(), $tool->getVerb())) {
                return false;
            }
            if (!in_array($tool->getModule(), $this->enabledModules(), true)) {
                return false;
            }
            return $this->isPermitted($tool->getApiClass(), $tool->getVerb());
        } catch (Throwable $e) {
            return false;
        }
    }

    /**
     * @return string[]
     */
    private function enabledModules(): array
    {
        if ($this->enabledModules === null) {
            $this->enabledModules = $this->getModuleService()->getModuleDao()->getEnabledModuleNameList();
        }
        return $this->enabledModules;
    }

    /**
     * The caller's own data-group grant for this API class under this verb.
     */
    private function isPermitted(string $apiClass, string $method): bool
    {
        $verb = ApiVerb::fromMethod($method);
        $key = $apiClass . '#' . $verb;

        if (!array_key_exists($key, $this->grantCache)) {
            $permissions = $this->getUserRoleManager()->getApiPermissions($apiClass);
            switch ($verb) {
                case ApiVerb::CREATE:
                    $granted = $permissions->canCreate();
                    break;
                case ApiVerb::UPDATE:
                    $granted = $permissions->canUpdate();
                    break;
                case ApiVerb::DELETE:
                    $granted = $permissions->canDelete();
                    break;
                default:
                    $granted = $permissions->canRead();
            }
            $this->grantCache[$key] = $granted;
        }
        return $this->grantCache[$key];
    }
}

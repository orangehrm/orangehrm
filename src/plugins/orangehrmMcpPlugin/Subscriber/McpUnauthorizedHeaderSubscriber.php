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

namespace OrangeHRM\Mcp\Subscriber;

use OrangeHRM\Framework\Event\AbstractEventSubscriber;
use OrangeHRM\Mcp\Controller\McpController;
use OrangeHRM\Mcp\Controller\OAuthMetadataController;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Adds the RFC 9728 `WWW-Authenticate` pointer to every 401 the MCP endpoint
 * returns (M-04 / R-08).
 *
 * The OAuth layer refuses an expired token before the MCP controller runs, and
 * it does so with a bare 401. Without the pointer a client whose refresh has
 * also lapsed cannot find the authorization server again and reports a generic
 * failure. This matches on the path rather than the route name, because the
 * bearer check runs before routing has set any route attribute.
 */
class McpUnauthorizedHeaderSubscriber extends AbstractEventSubscriber
{
    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::RESPONSE => [['onResponse', 0]],
        ];
    }

    public function onResponse(ResponseEvent $event): void
    {
        $request = $event->getRequest();
        $response = $event->getResponse();

        if ($response->getStatusCode() !== 401 || $response->headers->has('WWW-Authenticate')) {
            return;
        }
        $path = rtrim((string) $request->getPathInfo(), '/');
        $mcpPath = OAuthMetadataController::MCP_RESOURCE_PATH;
        if (substr($path, -strlen($mcpPath)) !== $mcpPath) {
            return;
        }

        $response->headers->set('WWW-Authenticate', McpController::wwwAuthenticateHeader($request));
    }
}

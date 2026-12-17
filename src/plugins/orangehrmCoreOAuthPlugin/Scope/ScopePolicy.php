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

namespace OrangeHRM\OAuth\Scope;

/**
 * OAuth scopes the server recognises, and the rule each one carries.
 *
 * A token that carries `mcp:read` works on the MCP endpoint and nowhere else.
 * On any other path it is refused with insufficient_scope, whatever the method,
 * so it cannot read the REST API directly and step around the MCP switch, the
 * per-API list and the role setting, which only the MCP endpoint applies.
 * A token without a scope keeps the access it has always had, so existing
 * clients are unaffected (R-27).
 *
 * The MCP endpoint enforces its own limit: it refuses a token without
 * `mcp:read`, and it dispatches only the verbs the release serves. Its tools
 * reach the REST layer in-process, so they never present the token again.
 */
final class ScopePolicy
{
    public const MCP_READ = 'mcp:read';

    /** Request attribute carrying the scopes of the token that authenticated the request. */
    public const ATTRIBUTE = 'oauth.scopes';

    /** Path suffix of the MCP endpoint, the only place an mcp:read token is accepted. */
    private const MCP_PATH_SUFFIX = '/api/mcp';

    /**
     * @return string[] every scope the server will grant
     */
    public static function known(): array
    {
        return [self::MCP_READ];
    }

    /**
     * @param string[] $scopes the scopes of the presenting token
     * @param string $path the path the token was presented on
     */
    public static function refuses(array $scopes, string $path): bool
    {
        if (!self::grantsMcp($scopes)) {
            return false;
        }
        return substr(rtrim($path, '/'), -strlen(self::MCP_PATH_SUFFIX)) !== self::MCP_PATH_SUFFIX;
    }

    /**
     * The scopes a refreshed token gets. A read-only token keeps its scopes however
     * the refresh asked; any other token takes what it asked for.
     *
     * @param string[] $originalScopes scopes of the token being refreshed
     * @param string[] $requestedScopes scopes the refresh asked for
     * @return string[]
     */
    public static function preserveOnRefresh(array $originalScopes, array $requestedScopes): array
    {
        if (self::grantsMcp($originalScopes) && !self::grantsMcp($requestedScopes)) {
            return $originalScopes;
        }
        return $requestedScopes;
    }

    /**
     * The flag and the scope go together at the authorize step. An AI-assistant
     * client must ask for mcp:read, or it would receive a token that works on the
     * whole REST API with no restriction (R-27). Any other client must not ask for
     * it: the MCP endpoint would refuse the token, so consent is never offered.
     *
     * @param string[] $requestedScopes
     */
    public static function refusesClient(bool $mcpAssistant, array $requestedScopes): bool
    {
        return $mcpAssistant !== self::grantsMcp($requestedScopes);
    }

    /**
     * Asked again when a token is issued, because the flag may have been turned
     * off since the client was given its code or its refresh token.
     *
     * @param string[] $scopes the scopes the new token would carry
     */
    public static function withholdsMcp(bool $mcpAssistant, array $scopes): bool
    {
        return !$mcpAssistant && self::grantsMcp($scopes);
    }

    /**
     * @param string[] $scopes
     */
    public static function grantsMcp(array $scopes): bool
    {
        return in_array(self::MCP_READ, $scopes, true);
    }
}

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

use OrangeHRM\Core\Traits\ORM\EntityManagerHelperTrait;
use OrangeHRM\Entity\OAuthClient;
use OrangeHRM\Mcp\Tool\Rest\OpenApiLoader;
use OrangeHRM\Mcp\Traits\Service\McpConfigPolicyTrait;
use OrangeHRM\Mcp\Traits\Service\ModuleServiceTrait;
use Throwable;

/**
 * Is this instance actually able to serve MCP?
 *
 * The same checks answer that question in two places, and they have to be the
 * same checks: `mcp:doctor` for whoever installed the thing, and the MCP
 * Configuration screen for the HR administrator who will never open a
 * terminal. Two implementations of "is OAuth wired up" would disagree within a
 * release, and the one the administrator reads would be the one nobody
 * maintains.
 *
 * Each check returns `['name' => ..., 'status' => pass|fail|skip, 'message' =>
 * ...]`. The message is written to be read by a person deciding what to do
 * next, so it names the thing to fix rather than the thing that failed.
 *
 * Nothing here writes: the audit probe inserts inside a transaction and rolls
 * it back, because the alternative is telling an administrator the audit path
 * works without ever having exercised it.
 */
class McpHealthCheck
{
    use ModuleServiceTrait;
    use McpConfigPolicyTrait;
    use EntityManagerHelperTrait;

    public const STATUS_PASS = 'pass';
    public const STATUS_FAIL = 'fail';
    public const STATUS_SKIP = 'skip';

    public const OAUTH_CLIENT_TABLE = 'ohrm_oauth2_client';

    /**
     * @param OpenApiLoader|null $openApi where the tool descriptions are read
     *                                    from; null reads the release location
     */
    /** @var callable(string): ?array */
    private $fetch;

    private const DISCOVERY_HINT = 'The web server must pass everything after index.php to OrangeHRM, '
        . 'including paths that begin with a dot (.well-known). See WEB-SERVER-AND-CLIENT-SETUP.md.';

    /**
     * @param callable(string): ?array|null $fetch Returns ['status' => int, 'body' => string],
     *                                             or null when the URL cannot be reached.
     */
    public function __construct(?OpenApiLoader $openApi = null, ?callable $fetch = null)
    {
        $this->openApi = $openApi;
        $this->fetch = $fetch ?? [self::class, 'fetchUrl'];
    }

    private ?OpenApiLoader $openApi;

    /**
     * Every check, in the order a reader should meet them: can the feature run
     * at all, then can a client authenticate, then is the surface configured.
     *
     * @param string $host what to judge the TLS requirement against -- the
     *                     command passes its --host option, the screen passes
     *                     the origin the administrator is actually using
     * @return array<int,array{name:string,status:string,message:string}>
     */
    /**
     * @param string $host how this instance is reached: the MCP server URL an
     *                     administrator gives to the AI client. A bare host
     *                     name skips the discovery check.
     */
    public function all(string $host): array
    {
        return [
            $this->checkEnabled(),
            $this->checkAssistantClientRegistered(),
            $this->checkDiscovery($host),
            $this->checkTls($host),
            $this->checkToolDescriptions($this->openApi),
        ];
    }

    /**
     * The tool descriptions come from the OpenAPI document that the release
     * build generates. Without it every tool still works, but with no
     * description, so a release without it is not ready (M-12 / R-14).
     */
    public function checkToolDescriptions(?OpenApiLoader $openApi = null): array
    {
        $label = 'Tool descriptions available';
        $openApi = $openApi ?? new OpenApiLoader();

        if (!$openApi->isAvailable() || $openApi->countOperations() === 0) {
            return $this->result(
                'tool_descriptions',
                $label,
                self::STATUS_FAIL,
                'The OpenAPI document (build/orangehrm-v2.json) is missing or empty, so tools have no '
                . 'descriptions. Generate it with: php devTools/core/console.php generate-open-api-doc'
            );
        }

        return $this->result(
            'tool_descriptions',
            $label,
            self::STATUS_PASS,
            sprintf('%d operations described', $openApi->countOperations())
        );
    }

    /**
     * True when nothing is failing. A skip does not block readiness, because
     * a check that cannot run (such as discovery without a base path) says
     * nothing about the instance.
     *
     * @param array<int,array<string,string>> $results
     */
    public static function isReady(array $results): bool
    {
        foreach ($results as $result) {
            if ($result['status'] === self::STATUS_FAIL) {
                return false;
            }
        }
        return true;
    }

    /**
     * Whether this instance will answer an MCP request at all.
     *
     * Two gates have to be open and they are not the same thing. The module
     * row in `ohrm_module` is the product's; it ships enabled and is not in
     * ModulesAPI::CONFIGURABLE_MODULES, so an administrator cannot change it --
     * which is why the old hint pointing at Admin > Modules was no help. The
     * switch on this screen is theirs.
     *
     * Reporting only the module row said "MCP module enabled" to an
     * administrator who had just switched MCP off, which is the one reading
     * that is never useful.
     */
    public function checkEnabled(): array
    {
        $label = 'MCP enabled';

        $modules = $this->getModuleService()->getModuleDao()->getEnabledModuleNameList();
        if (!in_array(McpConfigurationService::MODULE_NAME, $modules, true)) {
            return $this->result(
                'enabled',
                $label,
                self::STATUS_FAIL,
                'The MCP module is switched off in the database, and no screen can change that. '
                . 'Ask whoever runs the database to repair it: '
                . "UPDATE ohrm_module SET status = 1 WHERE name = 'mcp';"
            );
        }

        if (!$this->getMcpConfigPolicy()->isEnabled()) {
            return $this->result(
                'enabled',
                $label,
                self::STATUS_FAIL,
                'Switched off. Use the switch at the top of the MCP Configuration screen to turn it on.'
            );
        }

        return $this->result('enabled', $label, self::STATUS_PASS, '');
    }

    /**
     * Walks the path an assistant takes from the MCP server URL to the sign-in
     * details, and fails where the assistant would.
     *
     * The 401 from the MCP endpoint points at the protected-resource document
     * beside it. That document names the authorization server, and the
     * assistant then tries a fixed list of places for that server's metadata
     * (authorizationServerMetadataUrls()). One answering is enough, which is
     * how a subpath install works with no rule on the host root.
     */
    public function checkDiscovery(string $host): array
    {
        $label = 'Assistants can find this server';

        if (strpos($host, '://') === false) {
            return $this->result(
                'discovery',
                $label,
                self::STATUS_SKIP,
                'Pass the MCP server URL with --host to check it.'
            );
        }

        $resourceUrl = self::appBaseOf($host) . '/.well-known/oauth-protected-resource';
        $response = ($this->fetch)($resourceUrl);
        $problem = self::discoveryProblem($resourceUrl, $response, 'authorization_servers');
        if ($problem !== null) {
            return $this->result('discovery', $label, self::STATUS_FAIL, $problem . ' ' . self::DISCOVERY_HINT);
        }

        $servers = json_decode($response['body'], true)['authorization_servers'];
        $issuer = is_array($servers) && is_string($servers[0] ?? null) ? $servers[0] : '';
        // OrangeHRM is its own authorization server. Anything else is a
        // misconfiguration, and not a URL this check should go and fetch.
        if ($issuer === '' || self::originOf($issuer) !== self::originOf($host)) {
            return $this->result(
                'discovery',
                $label,
                self::STATUS_FAIL,
                "$resourceUrl does not name this server as the place to sign in."
            );
        }

        $tried = self::authorizationServerMetadataUrls($issuer);
        foreach ($tried as $url) {
            if (self::discoveryProblem($url, ($this->fetch)($url), 'authorization_endpoint') === null) {
                return $this->result('discovery', $label, self::STATUS_PASS, 'The sign-in details answer at ' . $url);
            }
        }

        return $this->result(
            'discovery',
            $label,
            self::STATUS_FAIL,
            'The sign-in details did not answer at any place an assistant looks: '
            . implode(', ', $tried) . '. ' . self::DISCOVERY_HINT
        );
    }

    /**
     * Where the application answers, from the MCP server URL:
     * https://host/hr/web/index.php for https://host/hr/web/index.php/api/mcp.
     */
    public static function appBaseOf(string $url): string
    {
        $path = parse_url($url, PHP_URL_PATH);
        $path = is_string($path) ? (string) preg_replace('#/api/mcp/?$#', '', $path) : '';

        return self::originOf($url) . rtrim($path, '/');
    }

    /**
     * The places a client looks for an authorization server's metadata, in the
     * order the MCP authorization specification (2025-06-18 onwards) requires.
     * An issuer with a path gets a third place, under that path, which is the
     * only one inside an application that is not mounted at the host root.
     *
     * @return string[]
     */
    public static function authorizationServerMetadataUrls(string $issuer): array
    {
        $origin = self::originOf($issuer);
        $path = parse_url($issuer, PHP_URL_PATH);
        $path = is_string($path) ? rtrim($path, '/') : '';

        if ($path === '') {
            return [
                $origin . '/.well-known/oauth-authorization-server',
                $origin . '/.well-known/openid-configuration',
            ];
        }

        return [
            $origin . '/.well-known/oauth-authorization-server' . $path,
            $origin . '/.well-known/openid-configuration' . $path,
            $origin . $path . '/.well-known/openid-configuration',
        ];
    }

    /**
     * The scheme, host and port of a URL, without its path.
     */
    public static function originOf(string $url): string
    {
        $parts = parse_url($url);
        if (!is_array($parts) || !isset($parts['host'])) {
            return rtrim($url, '/');
        }
        $origin = ($parts['scheme'] ?? 'https') . '://' . $parts['host'];
        if (isset($parts['port'])) {
            $origin .= ':' . $parts['port'];
        }
        return $origin;
    }

    /**
     * Why a discovery document at $url is not usable, or null when it is.
     *
     * @param array{status: int, body: string}|null $response
     */
    public static function discoveryProblem(string $url, ?array $response, string $requiredKey): ?string
    {
        if ($response === null) {
            return "$url could not be reached.";
        }
        if ($response['status'] !== 200) {
            return "$url returned HTTP {$response['status']}.";
        }
        $document = json_decode($response['body'], true);
        if (!is_array($document) || !isset($document[$requiredKey])) {
            return "$url did not return a discovery document.";
        }
        return null;
    }

    /**
     * Fetches a URL with a short timeout. Returns null when the request fails.
     *
     * @return array{status: int, body: string}|null
     */
    public static function fetchUrl(string $url): ?array
    {
        $context = stream_context_create([
            'http' => [
                'method' => 'GET',
                'timeout' => 10,
                'follow_location' => 1,
                'ignore_errors' => true,
                'header' => "Accept: application/json\r\n",
            ],
        ]);
        $body = @file_get_contents($url, false, $context);
        if ($body === false) {
            return null;
        }
        $status = 0;
        foreach ($http_response_header ?? [] as $line) {
            // The last status line wins, so a redirect's final answer is used.
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $matches)) {
                $status = (int) $matches[1];
            }
        }
        return ['status' => $status, 'body' => $body];
    }

    /**
     * Whether any OAuth client exists that an assistant could sign in with.
     *
     * Registering one is the decision -- there is no second list to add it to.
     * The mobile app does not count: its registration is seeded by the product
     * and OAuthClientAPI refuses to update or delete it, so its redirect URI
     * can never be pointed at an assistant, and McpConfigPolicy refuses its
     * tokens. An instance whose only registration is the mobile app therefore
     * has nothing that can connect, and the administrator would otherwise find
     * that out from a client that simply fails to authorise.
     *
     * @return array<string,string>
     */
    public function checkAssistantClientRegistered(): array
    {
        $label = 'Registered AI application';

        try {
            $enabled = array_filter(
                $this->getRepository(OAuthClient::class)->findBy(['enabled' => true]),
                static function (OAuthClient $client): bool {
                    return McpConfigPolicy::isAssistantClient($client->getClientId(), $client);
                }
            );
        } catch (Throwable $e) {
            return $this->result('client', $label, self::STATUS_FAIL, 'Could not read the list of OAuth applications.');
        }

        if ($enabled === []) {
            return $this->result(
                'client',
                $label,
                self::STATUS_FAIL,
                'No application is registered for an AI assistant to sign in with. Add one under '
                . 'Admin > Configuration > Register OAuth Client, one for each AI product. The OrangeHRM '
                . 'mobile app cannot be used for this.'
            );
        }

        return $this->result(
            'client',
            $label,
            self::STATUS_PASS,
            count($enabled) === 1 ? '1 application can connect' : count($enabled) . ' applications can connect'
        );
    }

    public function checkTls(string $hostInput): array
    {
        $parsedHost = parse_url($hostInput, PHP_URL_HOST);
        $host = $parsedHost !== null && $parsedHost !== false ? $parsedHost : $hostInput;
        $isLocal = in_array(strtolower($host), ['localhost', '127.0.0.1', '::1'], true);
        $isHttps = strncasecmp($hostInput, 'https://', 8) === 0;
        if ($isLocal || $isHttps) {
            return $this->result('tls', 'Secure connection', self::STATUS_PASS, '');
        }
        return $this->result(
            'tls',
            'Secure connection',
            self::STATUS_FAIL,
            'This instance is reached over http. An AI assistant will only connect over https. '
            . 'Ask your IT administrator to enable https for this web address.'
        );
    }

    /**
     * @param 'pass'|'fail'|'skip' $status
     */
    /**
     * @param 'pass'|'fail'|'skip' $status
     */
    /**
     * @param string $key stable identifier, so the screen can act on a result
     *                    without matching the display text
     */
    private function result(string $key, string $name, string $status, string $message): array
    {
        return ['key' => $key, 'name' => $name, 'status' => $status, 'message' => $message];
    }
}

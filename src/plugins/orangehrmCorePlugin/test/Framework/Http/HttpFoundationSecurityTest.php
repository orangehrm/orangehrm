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

namespace OrangeHRM\Tests\Core\Framework\Http;

use OrangeHRM\Framework\Http\Request;
use OrangeHRM\Tests\Util\TestCase;

/**
 * Security fixes OrangeHRM relies on from symfony/http-foundation (Mantis 67252).
 * Every case here fails on 5.4.48 or 5.4.54 and passes on 5.4.56.
 *
 * @group Core
 * @group Framework
 */
class HttpFoundationSecurityTest extends TestCase
{
    /**
     * @param string $uri REQUEST_URI as the web server passes it
     * @param string $script SCRIPT_NAME of the front controller
     */
    private function getRequest(string $uri, string $script, array $headers = []): Request
    {
        return new Request([], [], [], [], [], array_merge([
            'REQUEST_URI' => $uri,
            'SCRIPT_NAME' => $script,
            'SCRIPT_FILENAME' => '/var/www/html' . $script,
            'PHP_SELF' => $script,
            'HTTP_HOST' => 'hr.example.com',
        ], $headers));
    }

    private function getRequestWithCacheControl(string $cacheControl): Request
    {
        return $this->getRequest('/orangehrm/web/index.php/auth/login', '/orangehrm/web/index.php', [
            'HTTP_CACHE_CONTROL' => $cacheControl,
        ]);
    }

    /**
     * Mantis 67252 / CVE-2026-108082: the attack shape is parsed, not dropped at the backtracking limit.
     */
    public function testCacheControlAttackShapeIsParsed(): void
    {
        $value = implode(',', array_map(fn (int $i) => 'd' . $i . str_repeat(' ', 25), range(0, 199)));
        $request = $this->getRequestWithCacheControl($value);

        $this->assertTrue($request->headers->hasCacheControlDirective('d0'));
        $this->assertTrue($request->headers->hasCacheControlDirective('d199'));
    }

    /**
     * The report's exact shape: about 8 KB of "x" + 17 spaces + ",".
     * 5.4.48 needs about 0.45 s for this header; the fixed parser needs about 1 ms.
     */
    public function testCacheControlReportedShapeIsParsedQuickly(): void
    {
        $unit = 'x' . str_repeat(' ', 17) . ',';
        $value = substr(str_repeat($unit, intdiv(8000, strlen($unit)) + 1), 0, 8000);

        $start = microtime(true);
        $request = $this->getRequestWithCacheControl($value);
        $elapsed = microtime(true) - $start;

        $this->assertTrue($request->headers->hasCacheControlDirective('x'));
        $this->assertLessThan(0.1, $elapsed, sprintf('Parsing took %.3f s', $elapsed));
    }

    /**
     * A directive followed by a long whitespace run before the separator keeps its value,
     * and the directives after it are not lost.
     */
    public function testDirectivesAroundLongWhitespaceRunsAreKept(): void
    {
        $value = implode(',', array_fill(0, 200, 'x' . str_repeat(' ', 18))) . ', max-age=60, private';
        $request = $this->getRequestWithCacheControl($value);

        $this->assertSame('60', $request->headers->getCacheControlDirective('max-age'));
        $this->assertTrue($request->headers->hasCacheControlDirective('private'));
    }

    public function clientChosenHostDataProvider(): array
    {
        return [
            'host in the path' => ['//evil.example/web/index.php/auth/login', '/web/index.php'],
            'subdirectory install' => ['//orangehrm/web/index.php/auth/login', '/orangehrm/web/index.php'],
            'root install' => ['//web/index.php/auth/login', '/web/index.php'],
            'backslash' => ['/\\evil.example/web/index.php/auth/login', '/web/index.php'],
            'installer' => ['//orangehrm/installer/index.php/welcome', '/orangehrm/installer/index.php'],
        ];
    }

    /**
     * The base URL is used for every link, script, stylesheet, image and form action the page builds
     * (VueControllerHelper, ThemeService, LoginController). On 5.4.48 a leading "//" made it
     * protocol-relative, so the browser loaded app.js from the host named by the first path segment.
     *
     * @dataProvider clientChosenHostDataProvider
     */
    public function testBaseUrlNeverStartsWithAClientChosenHost(string $uri, string $script): void
    {
        $request = $this->getRequest($uri, $script);

        foreach (['baseUrl' => $request->getBaseUrl(), 'basePath' => $request->getBasePath()] as $name => $value) {
            $this->assertStringStartsNotWith('//', $value, $name);
            $this->assertStringStartsNotWith('/\\', $value, $name);
        }
    }

    /**
     * web/index.php redirects a not-installed instance to the base URL without "/web/index.php",
     * and installer/Controller/HomeController.php redirects an installed instance to the web front controller.
     * Neither may redirect to another host.
     *
     * @dataProvider clientChosenHostDataProvider
     */
    public function testRedirectTargetsAreNotProtocolRelative(string $uri, string $script): void
    {
        $request = $this->getRequest($uri, $script);

        $notInstalledTarget = str_replace('/web/index.php', '', $request->getBaseUrl());
        $installerTarget = str_replace('/installer/index.php', '/web/index.php', $request->getBaseUrl());

        $this->assertStringStartsNotWith('//', $notInstalledTarget);
        $this->assertStringStartsNotWith('//', $installerTarget);
    }

    /**
     * The session cookie path comes from getBasePath(). A "//" request must not set it to a path that
     * names another host.
     *
     * @dataProvider clientChosenHostDataProvider
     */
    public function testSessionCookiePathIsNotProtocolRelative(string $uri, string $script): void
    {
        $basePath = $this->getRequest($uri, $script)->getBasePath();
        $cookiePath = $basePath === '' ? '/' : $basePath;

        $this->assertStringStartsNotWith('//', $cookiePath);
    }

    public function slashlessPathDataProvider(): array
    {
        return [
            ['/orangehrm/web/index.phpadmin/viewSystemUsers', '/admin/viewSystemUsers'],
            ['/orangehrm/web/index.phpauth/login', '/auth/login'],
            ['/orangehrm/web/index.phpapi/v2/admin/users', '/api/v2/admin/users'],
            ['/orangehrm/web/index.php5/auth/login', '/auth/login'],
        ];
    }

    /**
     * "Path rules enforced in front of PHP can be bypassed by appending the path to the script name"
     * (affects 5.4.50 to 5.4.55). A web server rule on /web/index.php/admin must not be bypassable with
     * /web/index.phpadmin: the application must not route it to the protected page.
     *
     * @dataProvider slashlessPathDataProvider
     */
    public function testPathAppendedToTheScriptNameDoesNotReachTheRoute(string $uri, string $route): void
    {
        $request = $this->getRequest($uri, '/orangehrm/web/index.php');

        $this->assertNotSame($route, $request->getPathInfo());
    }
}

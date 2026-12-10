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

use OrangeHRM\Framework\Http\BinaryFileResponse;
use OrangeHRM\Framework\Http\Request;
use OrangeHRM\Framework\Http\Response;
use OrangeHRM\Tests\Util\TestCase;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Exception\SuspiciousOperationException;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Session\Storage\Handler\AbstractSessionHandler;
use Symfony\Component\HttpFoundation\Session\Storage\Handler\NativeFileSessionHandler;

/**
 * Behaviour OrangeHRM depends on from symfony/http-foundation, checked for the 5.4.48 → 5.4.56 upgrade
 * (Mantis 67252). Expected values are what 5.4.48 does; all cases pass unchanged on 5.4.56 except
 * testHostWithNumericLastLabelIsRejected, which documents the one behaviour change clients can see.
 *
 * @group Core
 * @group Framework
 */
class HttpFoundationBehaviourTest extends TestCase
{
    private function getRequest(string $uri, string $script, array $server = []): Request
    {
        return new Request([], [], [], [], [], array_merge([
            'REQUEST_URI' => $uri,
            'SCRIPT_NAME' => $script,
            'SCRIPT_FILENAME' => '/var/www/html' . $script,
            'PHP_SELF' => $script,
            'HTTP_HOST' => 'hr.example.com',
        ], $server));
    }

    public function installLayoutDataProvider(): array
    {
        return [
            'subdirectory' => ['/orangehrm/web/index.php/pim/viewEmployeeList?x=1', '/orangehrm/web/index.php', '/orangehrm/web/index.php', '/orangehrm/web', '/pim/viewEmployeeList'],
            'subdirectory, trailing slash' => ['/orangehrm/web/index.php/', '/orangehrm/web/index.php', '/orangehrm/web/index.php', '/orangehrm/web', '/'],
            'subdirectory, no path' => ['/orangehrm/web/index.php', '/orangehrm/web/index.php', '/orangehrm/web/index.php', '/orangehrm/web', '/'],
            'subdirectory, rewrite' => ['/orangehrm/web/auth/login', '/orangehrm/web/index.php', '/orangehrm/web', '/orangehrm/web', '/auth/login'],
            'root install' => ['/web/index.php/auth/login', '/web/index.php', '/web/index.php', '/web', '/auth/login'],
            'document root web/' => ['/index.php/auth/login', '/index.php', '/index.php', '', '/auth/login'],
            'document root web/, rewrite' => ['/auth/login', '/index.php', '', '', '/auth/login'],
            'installer' => ['/orangehrm/installer/index.php/welcome', '/orangehrm/installer/index.php', '/orangehrm/installer/index.php', '/orangehrm/installer', '/welcome'],
            'installer, root install' => ['/installer/index.php/upgrader/api/base-url', '/installer/index.php', '/installer/index.php', '/installer', '/upgrader/api/base-url'],
            'encoded path' => ['/orangehrm/web/index.php/pim/viewEmployeeList%20x', '/orangehrm/web/index.php', '/orangehrm/web/index.php', '/orangehrm/web', '/pim/viewEmployeeList%20x'],
        ];
    }

    /**
     * Base URL (links, assets, redirects), base path (session cookie path) and path info (routing)
     * for every install layout.
     *
     * @dataProvider installLayoutDataProvider
     */
    public function testInstallLayouts(string $uri, string $script, string $baseUrl, string $basePath, string $pathInfo): void
    {
        $request = $this->getRequest($uri, $script);

        $this->assertSame($baseUrl, $request->getBaseUrl());
        $this->assertSame($basePath, $request->getBasePath());
        $this->assertSame($pathInfo, $request->getPathInfo());
        $this->assertSame('http://hr.example.com', $request->getSchemeAndHttpHost());
    }

    public function realCacheControlDataProvider(): array
    {
        return [
            ['no-cache', ['no-cache' => true]],
            ['max-age=0', ['max-age' => '0']],
            ['no-cache, no-store, must-revalidate', ['no-cache' => true, 'no-store' => true, 'must-revalidate' => true]],
            ['max-age=0, private, must-revalidate', ['max-age' => '0', 'private' => true, 'must-revalidate' => true]],
            ['no-cache="Set-Cookie, X-Foo", max-age=5', ['no-cache' => 'Set-Cookie, X-Foo', 'max-age' => '5']],
        ];
    }

    /**
     * @dataProvider realCacheControlDataProvider
     */
    public function testRealCacheControlValuesParseTheSame(string $value, array $directives): void
    {
        $request = $this->getRequest('/web/index.php/auth/login', '/web/index.php', ['HTTP_CACHE_CONTROL' => $value]);

        foreach ($directives as $name => $expected) {
            $this->assertSame($expected, $request->headers->getCacheControlDirective($name), $name);
        }
    }

    /**
     * Cache-Control as AbstractFileController::setCommonHeadersToResponse(), EmployeePictureController,
     * ImageController and I18NMessagesController build it.
     */
    public function testResponseCacheControlStrings(): void
    {
        $file = new Response();
        $file->setPublic();
        $file->setMaxAge(0);
        $file->headers->addCacheControlDirective('must-revalidate', true);
        $file->headers->addCacheControlDirective('post-check', 0);
        $file->headers->addCacheControlDirective('pre-check', 0);
        $this->assertSame('max-age=0, must-revalidate, post-check=0, pre-check=0, public', $file->headers->get('Cache-Control'));

        $photo = new Response();
        $photo->setPrivate();
        $photo->setMaxAge(0);
        $photo->headers->addCacheControlDirective('must-revalidate', true);
        $this->assertSame('max-age=0, must-revalidate, private', $photo->headers->get('Cache-Control'));

        $messages = new Response();
        $messages->setPublic();
        $messages->setMaxAge(1800);
        $messages->headers->addCacheControlDirective('must-revalidate', true);
        $this->assertSame('max-age=1800, must-revalidate, public', $messages->headers->get('Cache-Control'));

        $this->assertSame('no-cache, private', (new Response())->headers->get('Cache-Control'));
    }

    /**
     * AbstractFileController::makeAttachmentDisposition()
     */
    public function testAttachmentDisposition(): void
    {
        $params['filename*'] = "utf-8''" . rawurlencode('résumé "final" 2026.pdf');
        $this->assertSame(
            "attachment; filename*=utf-8''r%C3%A9sum%C3%A9%20%22final%22%202026.pdf",
            HeaderUtils::DISPOSITION_ATTACHMENT . '; ' . HeaderUtils::toString($params, ';')
        );
    }

    /**
     * Downloads never offload to the web server: OrangeHRM does not call trustXSendfileTypeHeader(),
     * so client-sent X-Sendfile headers are ignored.
     */
    public function testFileResponseIgnoresClientSendfileHeaders(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'ohrm');
        file_put_contents($path, str_repeat('a', 279));
        try {
            foreach (['X-Accel-Redirect', 'X-Sendfile', 'X-Lighttpd-Send-File', 'X-Foo'] as $type) {
                $request = $this->getRequest('/web/index.php/pim/sampleCsvDownload', '/web/index.php', [
                    'HTTP_X_SENDFILE_TYPE' => $type,
                    'HTTP_X_ACCEL_MAPPING' => sys_get_temp_dir() . '/=/protected/',
                ]);
                $response = new BinaryFileResponse($path);
                $response->prepare($request);

                $this->assertFalse($response->headers->has('X-Accel-Redirect'), $type);
                $this->assertFalse($response->headers->has('X-Sendfile'), $type);
                $this->assertFalse($response->headers->has($type), $type);
                $this->assertSame('279', $response->headers->get('Content-Length'), $type);
            }
        } finally {
            unlink($path);
        }
    }

    public function acceptedHostDataProvider(): array
    {
        return [
            ['hr.example.com', 'hr.example.com'],
            ['HR.Example.COM', 'hr.example.com'],
            ['10.0.0.5:8080', '10.0.0.5'],
            ['127.0.0.1', '127.0.0.1'],
            ['[::1]', '[::1]'],
            ['localhost', 'localhost'],
            ['os_dev_php74', 'os_dev_php74'],
            ['php74', 'php74'],
            ['app1.local', 'app1.local'],
            ['123.example.com', '123.example.com'],
            ['hrm-2', 'hrm-2'],
            ['1234', '1234'],
            ['php74.', 'php74.'],
        ];
    }

    /**
     * @dataProvider acceptedHostDataProvider
     */
    public function testAcceptedHosts(string $header, string $host): void
    {
        $request = $this->getRequest('/web/index.php/auth/login', '/web/index.php', ['HTTP_HOST' => $header]);
        $this->assertSame($host, $request->getHost());
    }

    public function numericLastLabelHostDataProvider(): array
    {
        return [['hr.internal.1'], ['10.0.0.256'], ['1.2.3'], ['127.1'], ['php-8.1'], ['server.2024'], ['node.01']];
    }

    /**
     * Behaviour change in 5.4.54+: a host whose last label is all digits must be a valid IPv4 address.
     * Framework::configureRouter() calls getHost() before the kernel, so such a request answers HTTP 500.
     * Browsers cannot send these hosts; scripts, monitors and reverse proxies can.
     *
     * @dataProvider numericLastLabelHostDataProvider
     */
    public function testHostWithNumericLastLabelIsRejected(string $header): void
    {
        $request = $this->getRequest('/web/index.php/auth/login', '/web/index.php', ['HTTP_HOST' => $header]);
        $this->expectException(SuspiciousOperationException::class);
        $request->getHost();
    }

    /**
     * Unchanged in every version: invalid characters were already rejected.
     */
    public function testHostWithInvalidCharactersIsRejected(): void
    {
        $request = $this->getRequest('/web/index.php/auth/login', '/web/index.php', ['HTTP_HOST' => 'bad!host']);
        $this->expectException(SuspiciousOperationException::class);
        $request->getHost();
    }

    /**
     * CLI installer and console commands build requests without a host.
     */
    public function testCliRequestHasNoHost(): void
    {
        $this->assertSame('', (new Request())->getHost());
    }

    /**
     * Session cookie paths our installs produce are accepted by Cookie (reserved-character check, 5.4.54+).
     */
    public function testSessionCookiePathsAreAccepted(): void
    {
        foreach (['/', '/orangehrm/web', '/orangehrm/installer', '/web', '/hr-2026/web'] as $path) {
            $cookie = Cookie::create('_orangehrm', 'value', 0, $path, null, false, true, false, Cookie::SAMESITE_LAX);
            $this->assertSame($path, $cookie->getPath());
        }
    }

    /**
     * OrangeHRM stores sessions with NativeFileSessionHandler, which extends PHP's \SessionHandler, not
     * AbstractSessionHandler, so the 5.4.54 serialization guard does not apply to it.
     */
    public function testSessionHandlerInUseIsNotAffectedBySerializationGuard(): void
    {
        $this->assertTrue(is_subclass_of(NativeFileSessionHandler::class, \SessionHandler::class));
        $this->assertFalse(is_subclass_of(NativeFileSessionHandler::class, AbstractSessionHandler::class));
        // the constructor changes session ini settings, which PHPUnit's CLI does not allow after output
        $handler = (new \ReflectionClass(NativeFileSessionHandler::class))->newInstanceWithoutConstructor();
        $this->assertIsString(serialize($handler));
    }

    /**
     * URLs that existing tests pass to Request::create() keep working.
     */
    public function testRequestCreateWithUrlsUsedInTests(): void
    {
        foreach ([
            'http://localhost/orangehrm/web/index.php/auth/login' => ['localhost', '/orangehrm/web/index.php/auth/login'],
            'https://hr.example.com:8443/web/index.php/api/v2/pim/employees' => ['hr.example.com', '/web/index.php/api/v2/pim/employees'],
            '/api/v2/admin/users?limit=1' => ['localhost', '/api/v2/admin/users'],
            'http://[::1]/web/index.php' => ['[::1]', '/web/index.php'],
        ] as $url => [$host, $path]) {
            $request = Request::create($url);
            $this->assertSame($host, $request->getHost(), $url);
            $this->assertSame($path, $request->getPathInfo(), $url);
        }
    }
}

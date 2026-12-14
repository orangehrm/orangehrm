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

namespace OrangeHRM\Tests\OAuth\Controller\OAuth2;

use OrangeHRM\Authentication\Auth\User as AuthUser;
use OrangeHRM\Framework\Http\Request;
use OrangeHRM\Framework\Services;
use OrangeHRM\OAuth\Controller\AuthorizationController as ConsentPageController;
use OrangeHRM\OAuth\Controller\OAuth2\AuthorizationController;
use OrangeHRM\OAuth\Service\PsrHttpFactoryHelper;
use OrangeHRM\Tests\Util\KernelTestCase;

/**
 * Consent is the act that creates tokens, so it has to be reached by a person
 * signed in to OrangeHRM -- never by presenting a token -- and it has to come
 * from the consent form this session was shown, never from a link someone else
 * built (R-01 / M-07).
 *
 * Without the first, OAuthSubscriber (which authenticates a bearer on every
 * route) would let an access token authorise the minting of another one, for
 * any registered client, with the code readable straight off the 302 and no
 * consent screen ever drawn.
 *
 * @group OAuth
 * @group Controller
 */
class AuthorizationControllerTest extends KernelTestCase
{
    private const NONCE = 'a-nonce-the-form-was-rendered-with';

    private const EXPIRED_MESSAGE = 'Consent form expired, start again';

    /**
     * Session attributes the mocked AuthUser reads and writes, so a nonce can
     * be stored, spent and found missing on the next attempt.
     *
     * @var array<string, mixed>
     */
    private array $sessionAttributes = [];

    /**
     * @param int|null $oauthClientRowId set by OAuthSubscriber on a bearer
     *                                   request, absent on a session login
     */
    private function controllerFor(?int $oauthClientRowId): AuthorizationController
    {
        $authUser = $this->getMockBuilder(AuthUser::class)->disableOriginalConstructor()->getMock();
        $authUser->method('isAuthenticated')->willReturn(true);
        $authUser->method('getAttribute')->willReturnCallback(
            function (string $name, $default = null) use ($oauthClientRowId) {
                if ($name === AuthUser::OAUTH_CLIENT_ID) {
                    return $oauthClientRowId;
                }
                return $this->sessionAttributes[$name] ?? $default;
            }
        );
        $authUser->method('setAttribute')->willReturnCallback(
            function (string $name, $value): void {
                $this->sessionAttributes[$name] = $value;
            }
        );
        $authUser->method('removeAttribute')->willReturnCallback(
            function (string $name): void {
                unset($this->sessionAttributes[$name]);
            }
        );

        $this->createKernelWithMockServices([
            Services::AUTH_USER => $authUser,
            // Both paths build their response through this, including the
            // refusal, so it has to be present for either assertion to mean
            // anything.
            Services::PSR_HTTP_FACTORY_HELPER => new PsrHttpFactoryHelper(),
        ]);

        return new AuthorizationController();
    }

    /**
     * Posts the form the way the consent page does: the OAuth parameters in the
     * query string, the decision and nonce in the body.
     *
     * @return string the OAuth error type, or '' when the request got past the
     *                guards and the OAuth server answered without an error
     */
    private function submit(AuthorizationController $controller, array $body = []): string
    {
        $request = Request::create('/oauth2/authorize/consent', 'POST', $body);
        $response = $controller->handle($request);

        return (string) (json_decode($response->getContent(), true)['error'] ?? '');
    }

    /**
     * The refusal's own text, so a nonce failure can be told apart from any
     * other failure.
     */
    private function refusalMessage(AuthorizationController $controller, array $body = []): string
    {
        $request = Request::create('/oauth2/authorize/consent', 'POST', $body);
        $response = $controller->handle($request);

        // The League library puts a refusal's own text in `hint`; `error_description`
        // is always its generic access-denied sentence.
        return (string) (json_decode($response->getContent(), true)['hint'] ?? '');
    }

    private function renderedForm(): void
    {
        $this->sessionAttributes[ConsentPageController::CONSENT_NONCE_ATTRIBUTE] = [self::NONCE];
    }

    public function testConsentIsRefusedWhenTheRequestCarriesAnAccessToken(): void
    {
        $this->renderedForm();

        $this->assertSame(
            'access_denied',
            $this->submit($this->controllerFor(7), ['authorized' => 'true', 'consent_nonce' => self::NONCE])
        );
    }

    /**
     * A link someone else built carries no nonce, however well formed the rest
     * of the request is.
     */
    public function testConsentWithoutANonceIsRefused(): void
    {
        $this->renderedForm();

        $this->assertSame(
            self::EXPIRED_MESSAGE,
            $this->refusalMessage($this->controllerFor(null), ['authorized' => 'true'])
        );
    }

    public function testConsentWithAWrongNonceIsRefused(): void
    {
        $this->renderedForm();

        $this->assertSame(
            self::EXPIRED_MESSAGE,
            $this->refusalMessage($this->controllerFor(null), ['authorized' => 'true', 'consent_nonce' => 'guess'])
        );
    }

    /**
     * A nonce that was never rendered to this session, which is the attacker's
     * position: a valid-looking value with nothing stored to match it.
     */
    public function testConsentWithNoRenderedFormIsRefused(): void
    {
        $this->assertSame(
            self::EXPIRED_MESSAGE,
            $this->refusalMessage($this->controllerFor(null), ['authorized' => 'true', 'consent_nonce' => self::NONCE])
        );
    }

    /**
     * The counterpart, and what makes the refusals above mean something: a
     * session request carrying the rendered nonce gets past the nonce guard and
     * fails inside the OAuth server instead, on the parameters this bare request
     * does not carry. The refusal's own wording is the signal, not the error
     * type, because the bare request also fails with a generic error type.
     */
    public function testASessionRequestWithTheRenderedNonceReachesTheOAuthServer(): void
    {
        $this->renderedForm();

        $this->assertNotSame(
            self::EXPIRED_MESSAGE,
            $this->refusalMessage($this->controllerFor(null), ['authorized' => 'true', 'consent_nonce' => self::NONCE])
        );
    }

    /**
     * Single use: the nonce is spent by the first attempt, so a captured
     * submission cannot be posted again.
     */
    public function testTheNonceIsSpentByTheFirstAttempt(): void
    {
        $this->renderedForm();
        $controller = $this->controllerFor(null);

        $this->submit($controller, ['authorized' => 'true', 'consent_nonce' => self::NONCE]);

        $this->assertSame(
            self::EXPIRED_MESSAGE,
            $this->refusalMessage($controller, ['authorized' => 'true', 'consent_nonce' => self::NONCE])
        );
    }

    /**
     * A wrong value spends nothing: the form the user really has open still
     * works, so a bad submission cannot lock out a legitimate tab.
     */
    public function testAWrongGuessDoesNotSpendAnOpenForm(): void
    {
        $this->renderedForm();
        $controller = $this->controllerFor(null);

        $this->submit($controller, ['authorized' => 'true', 'consent_nonce' => 'guess']);

        $this->assertNotSame(
            self::EXPIRED_MESSAGE,
            $this->refusalMessage($controller, ['authorized' => 'true', 'consent_nonce' => self::NONCE])
        );
    }

    /**
     * Two tabs, two forms: rendering the page again must not close the first
     * one. Each form's nonce works, and each works once (M-07 follow-up).
     */
    public function testAnOlderTabStillWorksAfterANewerRender(): void
    {
        $older = 'older-form-nonce';
        $newer = 'newer-form-nonce';
        $this->sessionAttributes[ConsentPageController::CONSENT_NONCE_ATTRIBUTE] = [$older, $newer];
        $controller = $this->controllerFor(null);

        $this->assertNotSame(
            self::EXPIRED_MESSAGE,
            $this->refusalMessage($controller, ['authorized' => 'true', 'consent_nonce' => $older])
        );
        $this->assertNotSame(
            self::EXPIRED_MESSAGE,
            $this->refusalMessage($controller, ['authorized' => 'true', 'consent_nonce' => $newer])
        );
        $this->assertSame(
            self::EXPIRED_MESSAGE,
            $this->refusalMessage($controller, ['authorized' => 'true', 'consent_nonce' => $older]),
            'the older form is spent by its first use'
        );
    }
}

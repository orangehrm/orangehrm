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

namespace OrangeHRM\OAuth\Controller;

use League\OAuth2\Server\Exception\OAuthServerException;
use OrangeHRM\Authentication\Auth\User as AuthUser;
use OrangeHRM\Authentication\Controller\LoginController;
use OrangeHRM\Config\Config;
use OrangeHRM\Core\Controller\AbstractVueController;
use OrangeHRM\Core\Controller\Exception\RequestForwardableException;
use OrangeHRM\Core\Controller\PublicControllerInterface;
use OrangeHRM\Core\Traits\Auth\AuthUserTrait;
use OrangeHRM\Core\Traits\LoggerTrait;
use OrangeHRM\Core\Vue\Component;
use OrangeHRM\Core\Vue\Prop;
use OrangeHRM\Framework\Http\Request;
use OrangeHRM\Framework\Services;
use OrangeHRM\OAuth\Dto\Entity\ClientEntity;
use OrangeHRM\OAuth\Scope\ScopePolicy;
use OrangeHRM\OAuth\Service\TokenGrantGuard;
use OrangeHRM\OAuth\Traits\ConsentGuardTrait;
use OrangeHRM\OAuth\Traits\OAuthServerTrait;
use OrangeHRM\OAuth\Traits\PsrHttpFactoryHelperTrait;
use Symfony\Component\HttpFoundation\UrlHelper;
use Throwable;

class AuthorizationController extends AbstractVueController implements PublicControllerInterface
{
    use OAuthServerTrait;
    use PsrHttpFactoryHelperTrait;
    use LoggerTrait;
    use AuthUserTrait;
    use ConsentGuardTrait;

    /**
     * Session attribute holding the nonces of the consent forms still open.
     */
    public const CONSENT_NONCE_ATTRIBUTE = 'oauth.consent_nonce';

    /**
     * Forms that may be open at once in one session, across tabs.
     */
    public const MAX_OPEN_CONSENT_FORMS = 10;

    /**
     * @inheritDoc
     */
    public function preRender(Request $request): void
    {
        // A bearer is not a browser session, so for this screen it counts as
        // not being signed in: the visitor is sent to log in properly rather
        // than shown a consent page they could then submit as an API call.
        if (!$this->getAuthUser()->isAuthenticated() || $this->isAuthenticatedByAccessToken()) {
            /** @var UrlHelper $urlHelper */
            $urlHelper = $this->getContainer()->get(Services::URL_HELPER);
            $requestUri = $request->getRequestUri();
            $redirectUri = $urlHelper->getAbsoluteUrl($requestUri);
            $this->getAuthUser()->setAttribute(AuthUser::SESSION_TIMEOUT_REDIRECT_URL, $redirectUri);
            throw new RequestForwardableException(LoginController::class . '::handle');
        }

        $psrRequest = $this->getPsrHttpFactoryHelper()->createPsr7Request($request);
        $component = new Component('oauth-authorize');
        $authRequest = null;
        try {
            $server = $this->getOAuthServer()->getServer();
            $authRequest = $server->validateAuthorizationRequest($psrRequest);
        } catch (OAuthServerException $e) {
            $component->addProp(new Prop('error-type', Prop::TYPE_STRING, $e->getErrorType()));
            $this->getLogger()->error($e->getMessage(), ['hint' => $e->getHint()]);
            $this->getLogger()->error($e->getTraceAsString());
        } catch (Throwable $e) {
            $component->addProp(new Prop('error-type', Prop::TYPE_STRING, 'server_error'));
            $this->getLogger()->error($e->getMessage());
            $this->getLogger()->error($e->getTraceAsString());
        }

        // One nonce per rendered consent form, kept in the session and echoed
        // back in the POST body. A forged link cannot know it, and the
        // OAuth2 consent handler spends it on first use (R-01 / M-07).
        $consentNonce = bin2hex(random_bytes(16));
        // Each rendered form keeps its own nonce, so a form opened in another
        // tab still works. The set is bounded: the oldest forms fall away.
        $openForms = (array) $this->getAuthUser()->getAttribute(self::CONSENT_NONCE_ATTRIBUTE, []);
        $openForms[] = $consentNonce;
        $this->getAuthUser()->setAttribute(
            self::CONSENT_NONCE_ATTRIBUTE,
            array_slice($openForms, -self::MAX_OPEN_CONSENT_FORMS)
        );
        $component->addProp(new Prop('consent-nonce', Prop::TYPE_STRING, $consentNonce));

        $component->addProp(new Prop('params', Prop::TYPE_OBJECT, $psrRequest->getQueryParams()));
        if ($authRequest !== null && $authRequest->getClient() instanceof ClientEntity) {
            $requested = array_map(
                static function ($scope): string {
                    return $scope->getIdentifier();
                },
                $authRequest->getScopes()
            );
            if (ScopePolicy::refusesClient($authRequest->getClient()->isMcpAssistant(), $requested)) {
                $component->addProp(new Prop('error-type', Prop::TYPE_STRING, 'invalid_scope'));
            } elseif (
                // Asked before consent is offered: a person the feature turns
                // away must not be shown a form that looks like a grant.
                (new TokenGrantGuard())->refusesScopes(
                    $this->getAuthUser()->getUserId(),
                    $this->getAuthUser()->getUserRoleId(),
                    $requested
                )
            ) {
                $component->addProp(new Prop('error-type', Prop::TYPE_STRING, 'access_denied'));
            }
        }
        if ($authRequest !== null) {
            $component->addProp(
                new Prop('client-name', Prop::TYPE_STRING, $authRequest->getClient()->getDisplayName())
            );
        }

        $assetsVersion = Config::get(Config::VUE_BUILD_TIMESTAMP);
        $component->addProp(
            new Prop(
                'login-banner-src',
                Prop::TYPE_STRING,
                $request->getBasePath() . "/images/ohrm_branding.png?v=$assetsVersion"
            )
        );

        $this->setComponent($component);
        $this->setTemplate('no_header.html.twig');
    }
}

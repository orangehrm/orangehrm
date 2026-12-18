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

namespace OrangeHRM\OAuth\Controller\OAuth2;

use League\OAuth2\Server\Exception\OAuthServerException;
use OrangeHRM\Core\Controller\AbstractViewController;
use OrangeHRM\Core\Traits\LoggerTrait;
use OrangeHRM\Core\Traits\UserRoleManagerTrait;
use OrangeHRM\Framework\Http\Request;
use OrangeHRM\OAuth\Controller\AuthorizationController as ConsentPageController;
use OrangeHRM\OAuth\Dto\Entity\ClientEntity;
use OrangeHRM\OAuth\Dto\Entity\UserEntity;
use OrangeHRM\OAuth\Scope\ScopePolicy;
use OrangeHRM\OAuth\Service\TokenGrantGuard;
use OrangeHRM\OAuth\Traits\ConsentGuardTrait;
use OrangeHRM\OAuth\Traits\OAuthServerTrait;
use OrangeHRM\OAuth\Traits\PsrHttpFactoryHelperTrait;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class AuthorizationController extends AbstractViewController
{
    use LoggerTrait;
    use ConsentGuardTrait;
    use UserRoleManagerTrait;
    use OAuthServerTrait;
    use PsrHttpFactoryHelperTrait;

    /**
     * Body field carrying the nonce from the consent form.
     */
    public const CONSENT_NONCE_FIELD = 'consent_nonce';

    /**
     * @param Request $request
     * @return Response
     */
    public function handle(Request $request): Response
    {
        try {
            // Consent must come from a signed-in browser session. A request
            // carrying a bearer is an API call, and letting one through here
            // would let an existing token mint another -- for any registered
            // client, defeating the audience check that decides which
            // application a token belongs to.
            if ($this->isAuthenticatedByAccessToken()) {
                throw OAuthServerException::accessDenied(
                    'Consent must be granted while signed in to OrangeHRM, not with an access token'
                );
            }

            // The consent form must have been rendered for this session. A
            // link someone else built carries no nonce, so it is refused here.
            $this->assertConsentNonce($request);

            $server = $this->getOAuthServer()->getServer();
            $psrRequest = $this->getPsrHttpFactoryHelper()->createPsr7Request($request);
            $authRequest = $server->validateAuthorizationRequest($psrRequest);

            $systemUser = $this->getUserRoleManager()->getUser();
            $user = UserEntity::createFromEntity($systemUser);
            $authRequest->setUser($user);

            $authorized = filter_var(
                $request->request->get('authorized'),
                FILTER_VALIDATE_BOOLEAN,
                FILTER_NULL_ON_FAILURE
            );
            $authRequest->setAuthorizationApproved($authorized === true);

            $client = $authRequest->getClient();
            $requested = array_map(
                static function ($scope): string {
                    return $scope->getIdentifier();
                },
                $authRequest->getScopes()
            );
            if (
                $client instanceof ClientEntity
                && ScopePolicy::refusesClient($client->isMcpAssistant(), $requested)
            ) {
                throw OAuthServerException::invalidScope(
                    ScopePolicy::MCP_READ,
                    $authRequest->getRedirectUri()
                );
            }

            if (
                (new TokenGrantGuard())->refusesScopes(
                    $systemUser->getId(),
                    $systemUser->getUserRole()->getId(),
                    $requested
                )
            ) {
                throw OAuthServerException::accessDenied(
                    'The user may not be granted the requested scope',
                    $authRequest->getRedirectUri()
                );
            }

            $psrResponse = $this->getPsrHttpFactoryHelper()->createPsr7Response($this->getResponse());
            $psrResponse = $server->completeAuthorizationRequest($authRequest, $psrResponse);

            return $this->getPsrHttpFactoryHelper()->createResponseFromPsr7Response($psrResponse);
        } catch (OAuthServerException $e) {
            $psrResponse = $this->getPsrHttpFactoryHelper()->createPsr7Response($this->getResponse());
            return $this->getPsrHttpFactoryHelper()
                ->createResponseFromPsr7Response($e->generateHttpResponse($psrResponse));
        } catch (Throwable $e) {
            $psrResponse = $this->getPsrHttpFactoryHelper()->createPsr7Response($this->getResponse());
            return $this->getPsrHttpFactoryHelper()
                ->createResponseFromPsr7Response(
                    (OAuthServerException::serverError('An unexpected error has occurred'))
                        ->generateHttpResponse($psrResponse)
                );
        }
    }

    /**
     * Accepts the submitted nonce only if it belongs to a form still open in
     * this session, and spends that form's nonce. A captured submission cannot
     * be replayed, because its nonce is gone after the first use.
     *
     * @throws OAuthServerException when the nonce is missing, wrong or used up
     */
    private function assertConsentNonce(Request $request): void
    {
        $submitted = (string) $request->request->get(self::CONSENT_NONCE_FIELD, '');
        $openForms = (array) $this->getAuthUser()->getAttribute(ConsentPageController::CONSENT_NONCE_ATTRIBUTE, []);

        // Only the form that matched is spent. A wrong value spends nothing, so
        // a bad submission cannot close the other tabs' forms.
        if ($submitted !== '') {
            foreach ($openForms as $index => $nonce) {
                if (is_string($nonce) && hash_equals($nonce, $submitted)) {
                    unset($openForms[$index]);
                    $this->getAuthUser()->setAttribute(
                        ConsentPageController::CONSENT_NONCE_ATTRIBUTE,
                        array_values($openForms)
                    );
                    return;
                }
            }
        }

        throw OAuthServerException::accessDenied('Consent form expired, start again');
    }
}

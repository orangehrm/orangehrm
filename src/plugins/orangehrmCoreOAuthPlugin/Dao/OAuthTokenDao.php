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

namespace OrangeHRM\OAuth\Dao;

use OrangeHRM\Core\Dao\BaseDao;
use OrangeHRM\Entity\OAuthAccessToken;
use OrangeHRM\Entity\OAuthAuthorizationCode;
use OrangeHRM\Entity\OAuthRefreshToken;
use OrangeHRM\Entity\User;

/**
 * Revokes tokens in bulk. The repositories revoke one token at a time, for the
 * library; these are the cases where a whole set has to go at once.
 */
class OAuthTokenDao extends BaseDao
{
    /**
     * Revokes every access token, refresh token and unused authorization code
     * these users hold. With a client given, only the ones issued to it.
     *
     * @param int[] $userIds
     * @param int|null $clientRowId `ohrm_oauth2_client.id`, not the public client id
     */
    public function revokeTokensOfUsers(array $userIds, ?int $clientRowId = null): void
    {
        $userIds = array_values(array_unique(array_map('intval', $userIds)));
        if ($userIds === []) {
            return;
        }

        // Refresh tokens first: they are found through the access token they
        // were issued with, and carry no user or client of their own.
        $issued = $this->createQueryBuilder(OAuthAccessToken::class, 'issued')
            ->select('issued.accessToken')
            ->andWhere('issued.userId IN (:userIds)');
        if ($clientRowId !== null) {
            $issued->andWhere('issued.clientId = :clientId');
        }
        $refreshTokens = $this->createQueryBuilder(OAuthRefreshToken::class, 'refreshToken')->update();
        $refreshTokens->set('refreshToken.revoked', ':revoked')
            ->andWhere($refreshTokens->expr()->in('refreshToken.accessToken', $issued->getDQL()))
            ->setParameter('revoked', true)
            ->setParameter('userIds', $userIds);
        if ($clientRowId !== null) {
            $refreshTokens->setParameter('clientId', $clientRowId);
        }
        $refreshTokens->getQuery()->execute();

        foreach (
            [
                [OAuthAccessToken::class, 'accessToken'],
                [OAuthAuthorizationCode::class, 'authCode'],
            ] as [$entity, $alias]
        ) {
            $q = $this->createQueryBuilder($entity, $alias)->update();
            $q->set($alias . '.revoked', ':revoked')
                ->andWhere($alias . '.userId IN (:userIds)')
                ->setParameter('revoked', true)
                ->setParameter('userIds', $userIds);
            if ($clientRowId !== null) {
                $q->andWhere($alias . '.clientId = :clientId')
                    ->setParameter('clientId', $clientRowId);
            }
            $q->getQuery()->execute();
        }
    }

    /**
     * Revokes the tokens of every user account that belongs to this employee.
     */
    public function revokeTokensOfEmployee(int $empNumber): void
    {
        $rows = $this->createQueryBuilder(User::class, 'user')
            ->select('user.id')
            ->andWhere('IDENTITY(user.employee) = :empNumber')
            ->setParameter('empNumber', $empNumber)
            ->getQuery()
            ->getScalarResult();

        $this->revokeTokensOfUsers(array_column($rows, 'id'));
    }

    /**
     * Revokes one access token and the refresh tokens issued with it.
     */
    public function revokeAccessTokenAndItsRefreshTokens(string $accessTokenId): void
    {
        foreach (
            [
                [OAuthRefreshToken::class, 'refreshToken'],
                [OAuthAccessToken::class, 'accessToken'],
            ] as [$entity, $alias]
        ) {
            $this->createQueryBuilder($entity, $alias)
                ->update()
                ->set($alias . '.revoked', ':revoked')
                ->andWhere($alias . '.accessToken = :accessToken')
                ->setParameter('revoked', true)
                ->setParameter('accessToken', $accessTokenId)
                ->getQuery()
                ->execute();
        }
    }

    /**
     * @return OAuthAccessToken|null the token row, whatever its state
     */
    public function getAccessToken(string $accessTokenId): ?OAuthAccessToken
    {
        return $this->getRepository(OAuthAccessToken::class)->findOneBy(['accessToken' => $accessTokenId]);
    }
}

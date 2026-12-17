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

namespace OrangeHRM\Tests\OAuth\Dao;

use OrangeHRM\Config\Config;
use OrangeHRM\Entity\OAuthAccessToken;
use OrangeHRM\Entity\OAuthAuthorizationCode;
use OrangeHRM\Entity\OAuthRefreshToken;
use OrangeHRM\OAuth\Dao\OAuthTokenDao;
use OrangeHRM\Tests\Util\KernelTestCase;
use OrangeHRM\Tests\Util\TestDataService;

/**
 * The fixture holds two users and two clients: user 7 has tokens from both
 * clients, user 8 from client 1 only. Each access token has one refresh token,
 * and each user has one unused code from client 1.
 *
 * @group OAuth
 * @group Dao
 */
class OAuthTokenDaoTest extends KernelTestCase
{
    private OAuthTokenDao $dao;

    protected function setUp(): void
    {
        TestDataService::populate(
            Config::get(Config::PLUGINS_DIR) . '/orangehrmCoreOAuthPlugin/test/fixtures/OAuthTokenDaoTest.yaml'
        );
        $this->dao = new OAuthTokenDao();
    }

    /**
     * @return array{access: int[], refresh: int[], codes: int[]} ids of the revoked rows
     */
    private function revoked(): array
    {
        $this->getEntityManager()->clear();
        $ids = static function (string $entity): array {
            $revoked = [];
            foreach ([1, 2, 3] as $id) {
                $row = TestDataService::fetchObject($entity, $id);
                if ($row !== null && $row->isRevoked()) {
                    $revoked[] = $id;
                }
            }
            return $revoked;
        };
        return [
            'access' => $ids(OAuthAccessToken::class),
            'refresh' => $ids(OAuthRefreshToken::class),
            'codes' => $ids(OAuthAuthorizationCode::class),
        ];
    }

    public function testNothingStartsRevoked(): void
    {
        $this->assertSame(['access' => [], 'refresh' => [], 'codes' => []], $this->revoked());
    }

    /**
     * Everything one person holds goes, from every client, and nobody else's.
     */
    public function testRevokingAUsersTokensTakesEveryClientAndLeavesOtherUsers(): void
    {
        $this->dao->revokeTokensOfUsers([7]);

        $this->assertSame(['access' => [1, 2], 'refresh' => [1, 2], 'codes' => [1]], $this->revoked());
    }

    /**
     * With a client named, the person's tokens from other clients stay.
     */
    public function testRevokingForOneClientLeavesTheUsersOtherClients(): void
    {
        $this->dao->revokeTokensOfUsers([7], 1);

        $this->assertSame(['access' => [1], 'refresh' => [1], 'codes' => [1]], $this->revoked());
    }

    public function testRevokingSeveralUsersAtOnce(): void
    {
        $this->dao->revokeTokensOfUsers([7, 8]);

        $this->assertSame(['access' => [1, 2, 3], 'refresh' => [1, 2, 3], 'codes' => [1, 2]], $this->revoked());
    }

    public function testRevokingForNobodyRevokesNothing(): void
    {
        $this->dao->revokeTokensOfUsers([]);

        $this->assertSame(['access' => [], 'refresh' => [], 'codes' => []], $this->revoked());
    }

    /**
     * An employee is reached through their user account.
     */
    public function testRevokingAnEmployeesTokens(): void
    {
        $this->dao->revokeTokensOfEmployee(2);

        $this->assertSame(['access' => [3], 'refresh' => [3], 'codes' => [2]], $this->revoked());
    }

    public function testRevokingForAnEmployeeWithNoUserRevokesNothing(): void
    {
        $this->dao->revokeTokensOfEmployee(99);

        $this->assertSame(['access' => [], 'refresh' => [], 'codes' => []], $this->revoked());
    }

    /**
     * One access token and the refresh token issued with it, and nothing else:
     * not the person's other tokens, not their unused code.
     */
    public function testRevokingOneAccessTokenTakesItsRefreshTokenOnly(): void
    {
        $this->dao->revokeAccessTokenAndItsRefreshTokens('access-user7-client1');

        $this->assertSame(['access' => [1], 'refresh' => [1], 'codes' => []], $this->revoked());
    }

    public function testAnAccessTokenIsFoundWhateverItsState(): void
    {
        $this->dao->revokeAccessTokenAndItsRefreshTokens('access-user7-client1');
        $this->getEntityManager()->clear();

        $this->assertSame(1, $this->dao->getAccessToken('access-user7-client1')->getClientId());
        $this->assertNull($this->dao->getAccessToken('no-such-token'));
    }
}

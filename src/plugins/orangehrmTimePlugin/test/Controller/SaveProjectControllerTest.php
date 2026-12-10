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

namespace OrangeHRM\Tests\Time\Controller;

use OrangeHRM\Admin\Service\UserService;
use OrangeHRM\Config\Config;
use OrangeHRM\Core\Authorization\Manager\UserRoleManagerFactory;
use OrangeHRM\Core\Controller\Exception\RequestForwardableException;
use OrangeHRM\Core\Service\ConfigService;
use OrangeHRM\Core\Traits\ORM\EntityManagerHelperTrait;
use OrangeHRM\Entity\User;
use OrangeHRM\Framework\Services;
use OrangeHRM\Pim\Service\EmployeeService;
use OrangeHRM\Tests\Util\KernelTestCase;
use OrangeHRM\Tests\Util\Mock\MockAuthUser;
use OrangeHRM\Tests\Util\TestDataService;
use OrangeHRM\Time\Controller\SaveProjectController;
use OrangeHRM\Time\Service\ProjectService;

/**
 * The project edit page, which hosts the activity list and the add, edit, delete and copy
 * dialogs, opens only for projects the user may access. Test-plan ids B-10 and C-01.
 *
 * @group Time
 * @group Controller
 */
class SaveProjectControllerTest extends KernelTestCase
{
    use EntityManagerHelperTrait;

    protected function setUp(): void
    {
        TestDataService::populate(
            Config::get(Config::PLUGINS_DIR)
            . '/orangehrmTimePlugin/test/fixtures/ProjectActivityAuthorizationAPITest.yaml'
        );
    }

    private function bootAs(int $userId): void
    {
        /** @var User $user */
        $user = $this->getEntityManager()->getRepository(User::class)->find($userId);
        $authUser = $this->getMockBuilder(MockAuthUser::class)
            ->onlyMethods(['getUserId', 'getEmpNumber', 'getUserRoleName'])
            ->disableOriginalConstructor()
            ->getMock();
        $authUser->method('getUserId')->willReturn($userId);
        $authUser->method('getEmpNumber')->willReturn($user->getEmployee()->getEmpNumber());
        $authUser->method('getUserRoleName')->willReturn($user->getUserRole()->getName());

        $this->createKernelWithMockServices([
            Services::AUTH_USER => $authUser,
            Services::CONFIG_SERVICE => new ConfigService(),
            Services::USER_SERVICE => new UserService(),
            Services::EMPLOYEE_SERVICE => new EmployeeService(),
            Services::PROJECT_SERVICE => new ProjectService(),
        ]);
        $this->getContainer()->register(Services::USER_ROLE_MANAGER)
            ->setFactory([UserRoleManagerFactory::class, 'getNewUserRoleManager']);
    }

    private function isCapable(int $projectId): bool
    {
        $controller = new SaveProjectController();
        return $controller->isCapable($this->getHttpRequest([], [], ['id' => $projectId]));
    }

    /**
     * @dataProvider dataProviderForIsCapable
     */
    public function testIsCapable(string $planId, int $userId, int $projectId, bool $expected): void
    {
        $this->bootAs($userId);
        $this->assertSame($expected, $this->isCapable($projectId), $planId);
    }

    public function dataProviderForIsCapable(): array
    {
        return [
            'B-10 Project Admin opens a foreign project' => ['B-10', 2, 1, false],
            'B-01 Project Admin opens own project' => ['B-01', 2, 2, true],
            'B-09 Project Admin of two projects opens the first' => ['B-09', 3, 1, true],
            'B-10 ESS opens a project' => ['B-10', 4, 2, false],
            'C-01 Admin opens any project' => ['C-01', 1, 1, true],
            'C-04 Admin who is also a Project Admin opens a foreign project' => ['C-04', 6, 1, true],
        ];
    }

    /**
     * @dataProvider dataProviderForNoRecordsFound
     */
    public function testForwardsToNoRecordsFound(int $userId, int $projectId): void
    {
        $this->bootAs($userId);
        $this->expectException(RequestForwardableException::class);
        $this->isCapable($projectId);
    }

    public function dataProviderForNoRecordsFound(): array
    {
        return [
            'Admin opens a project id that does not exist' => [1, 999999],
            'B-10 Project Admin opens own deleted project' => [2, 4],
        ];
    }

    public function testAddProjectPageIsNotRestrictedById(): void
    {
        $this->bootAs(2);
        $controller = new SaveProjectController();
        $this->assertTrue($controller->isCapable($this->getHttpRequest()));
    }
}

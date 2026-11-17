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

namespace OrangeHRM\Tests\Time\Api;

use OrangeHRM\Admin\Service\UserService;
use OrangeHRM\Config\Config;
use OrangeHRM\Core\Api\V2\Exception\ForbiddenException;
use OrangeHRM\Core\Api\V2\RequestParams;
use OrangeHRM\Core\Authorization\Dto\ResourcePermission;
use OrangeHRM\Core\Authorization\Manager\BasicUserRoleManager;
use OrangeHRM\Core\Authorization\Manager\UserRoleManagerFactory;
use OrangeHRM\Core\Service\ConfigService;
use OrangeHRM\Entity\Employee;
use OrangeHRM\Entity\Project;
use OrangeHRM\Entity\User;
use OrangeHRM\Framework\Services;
use OrangeHRM\Pim\Service\EmployeeService;
use OrangeHRM\Tests\Util\EndpointIntegrationTestCase;
use OrangeHRM\Tests\Util\Integration\TestCaseParams;
use OrangeHRM\Tests\Util\TestDataService;
use OrangeHRM\Time\Api\CopyProjectActivityAPI;
use OrangeHRM\Time\Api\ProjectActivityAPI;
use OrangeHRM\Time\Service\ProjectService;

/**
 * Mantis 67256: a Project Admin may manage only the activities of projects they administer,
 * while every employee may still read any project's activities for timesheet entry.
 *
 * Test-case names in ProjectActivityAuthorizationTestCase.yaml carry the test plan id (A-02, B-07, ...).
 *
 * @group Time
 * @group APIv2
 */
class ProjectActivityAuthorizationAPITest extends EndpointIntegrationTestCase
{
    private const FIXTURE = 'ProjectActivityAuthorizationAPITest.yaml';
    private const TEST_CASES = 'ProjectActivityAuthorizationTestCase.yaml';

    private const USER_ADMIN = 1;
    private const USER_PA_A = 2;
    private const USER_ESS_C = 4;
    private const USER_SUP_D = 5;

    private const EMP_PA_A = 2;
    private const PROJECT_P2 = 2;

    /**
     * Builds the kernel the way the HTTP stack does: the real user role manager for the
     * authenticated user, so the accessible-project resolution under test actually runs.
     */
    private function bootFor(TestCaseParams $testCaseParams): void
    {
        $this->createKernelWithMockServices([
            Services::AUTH_USER => $this->getMockAuthUser($testCaseParams),
            Services::CONFIG_SERVICE => new ConfigService(),
            Services::USER_SERVICE => new UserService(),
            Services::EMPLOYEE_SERVICE => new EmployeeService(),
        ]);
        $this->getContainer()->register(Services::USER_ROLE_MANAGER)
            ->setFactory([UserRoleManagerFactory::class, 'getNewUserRoleManager']);
        $this->registerServices($testCaseParams);
        $this->registerMockDateTimeHelper($testCaseParams);
    }

    private function runCase(string $apiClass, string $operation, TestCaseParams $testCaseParams): void
    {
        $this->populateFixtures(self::FIXTURE);
        $this->bootFor($testCaseParams);
        $api = $this->getApiEndpointMock($apiClass, $testCaseParams);
        $this->assertValidTestCase($api, $operation, $testCaseParams);
    }

    // ---------------------------------------------------------------- ProjectActivityAPI

    /**
     * @dataProvider dataProviderForTestGetAll
     */
    public function testGetAll(TestCaseParams $testCaseParams): void
    {
        $this->runCase(ProjectActivityAPI::class, 'getAll', $testCaseParams);
    }

    public function dataProviderForTestGetAll(): array
    {
        return $this->getTestCases(self::TEST_CASES, 'GetAll');
    }

    /**
     * @dataProvider dataProviderForTestGetOne
     */
    public function testGetOne(TestCaseParams $testCaseParams): void
    {
        $this->runCase(ProjectActivityAPI::class, 'getOne', $testCaseParams);
    }

    public function dataProviderForTestGetOne(): array
    {
        return $this->getTestCases(self::TEST_CASES, 'GetOne');
    }

    /**
     * @dataProvider dataProviderForTestCreate
     */
    public function testCreate(TestCaseParams $testCaseParams): void
    {
        $this->runCase(ProjectActivityAPI::class, 'create', $testCaseParams);
    }

    public function dataProviderForTestCreate(): array
    {
        return $this->getTestCases(self::TEST_CASES, 'Create');
    }

    /**
     * @dataProvider dataProviderForTestUpdate
     */
    public function testUpdate(TestCaseParams $testCaseParams): void
    {
        $this->runCase(ProjectActivityAPI::class, 'update', $testCaseParams);
    }

    public function dataProviderForTestUpdate(): array
    {
        return $this->getTestCases(self::TEST_CASES, 'Update');
    }

    /**
     * @dataProvider dataProviderForTestDelete
     */
    public function testDelete(TestCaseParams $testCaseParams): void
    {
        $this->runCase(ProjectActivityAPI::class, 'delete', $testCaseParams);
    }

    public function dataProviderForTestDelete(): array
    {
        return $this->getTestCases(self::TEST_CASES, 'Delete');
    }

    // ---------------------------------------------------------------- CopyProjectActivityAPI

    /**
     * @dataProvider dataProviderForTestCopyGetAll
     */
    public function testCopyGetAll(TestCaseParams $testCaseParams): void
    {
        $this->runCase(CopyProjectActivityAPI::class, 'getAll', $testCaseParams);
    }

    public function dataProviderForTestCopyGetAll(): array
    {
        return $this->getTestCases(self::TEST_CASES, 'CopyGetAll');
    }

    /**
     * @dataProvider dataProviderForTestCopyCreate
     */
    public function testCopyCreate(TestCaseParams $testCaseParams): void
    {
        $this->runCase(CopyProjectActivityAPI::class, 'create', $testCaseParams);
    }

    public function dataProviderForTestCopyCreate(): array
    {
        return $this->getTestCases(self::TEST_CASES, 'CopyCreate');
    }

    // ---------------------------------------------------------------- role-level API permissions

    /**
     * A-11: write access to activities is granted by role only to Admin and ProjectAdmin.
     * ESS and Supervisor keep read access, which timesheet entry depends on.
     * Uses the core DataGroupPermission fixture, which is dumped from a freshly installed database.
     */
    public function testApiPermissionsByRole(): void
    {
        $this->populateFixtures(self::FIXTURE);
        TestDataService::populate(Config::get(Config::TEST_DIR) . '/phpunit/fixtures/DataGroupPermission.yaml', true);
        $this->populateFixtures('ProjectActivityApiPermission.yaml', null, true);
        $this->createKernelWithMockServices([
            Services::CONFIG_SERVICE => new ConfigService(),
            Services::USER_SERVICE => new UserService(),
            Services::EMPLOYEE_SERVICE => new EmployeeService(),
            Services::PROJECT_SERVICE => new ProjectService(),
        ]);

        $readOnly = new ResourcePermission(true, false, false, false);
        $none = new ResourcePermission(false, false, false, false);

        $expected = [
            // userId => [ProjectActivityAPI, CopyProjectActivityAPI]
            self::USER_ESS_C => [$readOnly, $none],
            self::USER_SUP_D => [$readOnly, $none],
            self::USER_PA_A => [
                new ResourcePermission(true, true, true, true),
                new ResourcePermission(true, true, false, false),
            ],
            self::USER_ADMIN => [
                new ResourcePermission(true, true, true, true),
                new ResourcePermission(true, true, false, false),
            ],
        ];

        foreach ($expected as $userId => [$activityPermission, $copyPermission]) {
            $manager = new BasicUserRoleManager();
            $manager->setUser($this->getEntityManager()->getRepository(User::class)->find($userId));
            $this->assertEquals(
                $activityPermission,
                $manager->getApiPermissions(ProjectActivityAPI::class),
                "ProjectActivityAPI permissions for user $userId"
            );
            $this->assertEquals(
                $copyPermission,
                $manager->getApiPermissions(CopyProjectActivityAPI::class),
                "CopyProjectActivityAPI permissions for user $userId"
            );
        }
    }

    // ---------------------------------------------------------------- losing the Project Admin role

    /**
     * A-12 [needs fix]: removing someone as a project's admin takes effect on their next request.
     */
    public function testRemovedProjectAdminIsRefusedOnNextRequest(): void
    {
        $this->populateFixtures(self::FIXTURE);
        $params = [
            RequestParams::PARAM_TYPE_ATTRIBUTE => ['projectId' => self::PROJECT_P2],
            RequestParams::PARAM_TYPE_QUERY => [],
            RequestParams::PARAM_TYPE_BODY => ['name' => 'Review'],
        ];
        $testCaseParams = new TestCaseParams();
        $testCaseParams->setUserId(self::USER_PA_A);

        // Still a Project Admin of P2: allowed.
        $this->bootFor($testCaseParams);
        $api = $this->getApiEndpointMockBuilder(ProjectActivityAPI::class, $params)
            ->onlyMethods([])
            ->getMock();
        $this->assertTrue(
            $this->validate(array_merge(...array_values($params)), $api->getValidationRuleForCreate())
        );

        // Admin removes PA-A from P2.
        /** @var Project $project */
        $project = $this->getEntityManager()->getRepository(Project::class)->find(self::PROJECT_P2);
        /** @var Employee $employee */
        foreach ($project->getProjectAdmins()->toArray() as $employee) {
            if ($employee->getEmpNumber() === self::EMP_PA_A) {
                $project->getProjectAdmins()->removeElement($employee);
            }
        }
        $this->getEntityManager()->flush();
        $this->getEntityManager()->clear();

        // Next request: a fresh kernel and role manager, as on a new HTTP request.
        $this->bootFor($testCaseParams);
        $api = $this->getApiEndpointMockBuilder(ProjectActivityAPI::class, $params)
            ->onlyMethods([])
            ->getMock();
        $this->expectException(ForbiddenException::class);
        $this->validate(array_merge(...array_values($params)), $api->getValidationRuleForCreate());
    }
}

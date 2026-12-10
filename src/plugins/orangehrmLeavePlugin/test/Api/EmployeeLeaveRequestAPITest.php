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

namespace OrangeHRM\Tests\Leave\Api;

use Monolog\Handler\TestHandler;
use OrangeHRM\Core\Api\V2\Exception\BadRequestException;
use OrangeHRM\Core\Api\V2\Exception\ForbiddenException;
use OrangeHRM\Core\Api\V2\Exception\InvalidParamException;
use OrangeHRM\Core\Service\AccessFlowStateMachineService;
use OrangeHRM\Core\Service\DateTimeHelperService;
use OrangeHRM\Entity\Leave;
use OrangeHRM\Entity\LeaveEntitlement;
use OrangeHRM\Entity\LeaveLeaveEntitlement;
use OrangeHRM\Entity\LeaveRequest;
use OrangeHRM\Entity\LeaveRequestComment;
use OrangeHRM\Framework\Logger\Logger;
use OrangeHRM\Framework\Services;
use OrangeHRM\Leave\Api\EmployeeLeaveRequestAPI;
use OrangeHRM\Leave\Service\LeaveEntitlementService;
use OrangeHRM\Tests\Util\EndpointIntegrationTestCase;
use OrangeHRM\Tests\Util\Integration\TestCaseParams;
use OrangeHRM\Tests\Util\TestDataService;
use Throwable;

/**
 * @group Leave
 * @group APIv2
 */
class EmployeeLeaveRequestAPITest extends EndpointIntegrationTestCase
{
    private const SELF_ASSIGN_CASE = 'supervisor assigning leave to themselves';
    private const LEAVE_TYPE_ID = 6;
    private const SUPERVISOR_EMP_NUMBER = 1;
    private const SUPERVISOR_ENTITLEMENT_ID = 2;
    private const SUPERVISOR_DAYS_USED = 3.875;
    private const SUBORDINATE_ENTITLEMENT_ID = 4;
    private const SUBORDINATE_DAYS_USED = 0.0;

    /**
     * @dataProvider dataProviderForTestUpdate
     */
    public function testUpdate(TestCaseParams $testCaseParams): void
    {
        $this->populateFixtures('EmployeeLeaveRequestAPITest.yaml');
        $this->createKernelWithMockServices([Services::AUTH_USER => $this->getMockAuthUser($testCaseParams)]);

        $this->registerServices($testCaseParams);
        $this->registerMockDateTimeHelper($testCaseParams);
        $api = $this->getApiEndpointMock(EmployeeLeaveRequestAPI::class, $testCaseParams);
        $this->assertValidTestCase($api, 'update', $testCaseParams);
    }

    public function dataProviderForTestUpdate(): array
    {
        return $this->getTestCases('EmployeeLeaveRequestAPITestCases.yaml', 'Update');
    }

    public function testDelete(): void
    {
        $api = new EmployeeLeaveRequestAPI($this->getRequest());
        $this->expectNotImplementedException();
        $api->delete();
    }

    public function testGetValidationRuleForDelete(): void
    {
        $api = new EmployeeLeaveRequestAPI($this->getRequest());
        $this->expectNotImplementedException();
        $api->getValidationRuleForDelete();
    }

    /**
     * @dataProvider dataProviderForTestGetOne
     */
    public function testGetOne(TestCaseParams $testCaseParams): void
    {
        $this->populateFixtures('EmployeeLeaveRequestAPITest.yaml');
        $this->createKernelWithMockServices([Services::AUTH_USER => $this->getMockAuthUser($testCaseParams)]);
        $this->registerServices($testCaseParams);
        $this->registerMockDateTimeHelper($testCaseParams);
        $api = $this->getApiEndpointMock(EmployeeLeaveRequestAPI::class, $testCaseParams);
        $this->assertValidTestCase($api, 'getOne', $testCaseParams);
    }

    public function dataProviderForTestGetOne(): array
    {
        return $this->getTestCases('EmployeeLeaveRequestAPITestCases.yaml', 'GetOne');
    }

    /**
     * @dataProvider dataProviderForTestCreate
     */
    public function testCreate(TestCaseParams $testCaseParams): void
    {
        $this->populateFixtures('AssignLeaveAPITest.yaml');
        $this->createKernelWithMockServices([Services::AUTH_USER => $this->getMockAuthUser($testCaseParams)]);
        $this->registerServices($testCaseParams);
        $this->registerMockDateTimeHelper($testCaseParams);
        $api = $this->getApiEndpointMock(EmployeeLeaveRequestAPI::class, $testCaseParams);
        $this->assertValidTestCase($api, 'create', $testCaseParams);
    }

    public function dataProviderForTestCreate(): array
    {
        return $this->getTestCases('AssignLeaveAPITestCases.yaml', 'Create');
    }

    /**
     * A supervisor must not be able to grant themselves scheduled leave through the assign route;
     * their own leave has to go through apply-and-approve.
     *
     * @dataProvider dataProviderForTestCreateForSelfBySupervisor
     */
    public function testCreateForSelfBySupervisor(TestCaseParams $testCaseParams): void
    {
        $this->prepareAssignLeave($testCaseParams);
        $balanceBefore = $this->getOwnLeaveBalance();

        [$refused, $outcome] = $this->attemptAssignLeave($testCaseParams);

        $this->assertNothingSaved(self::SUPERVISOR_ENTITLEMENT_ID, self::SUPERVISOR_DAYS_USED);
        $this->assertEquals($balanceBefore, $this->getOwnLeaveBalance(), 'The leave balance changed');
        $this->assertTrue($refused, 'Expected the request to be refused as a client error, but ' . $outcome);
    }

    public function testCreateForSelfBySupervisorLogsNoError(): void
    {
        $testCaseParams = $this->dataProviderForTestCreateForSelfBySupervisor()[self::SELF_ASSIGN_CASE][0];
        $logHandler = new TestHandler();
        $logger = new Logger('test');
        $logger->pushHandler($logHandler);

        $this->prepareAssignLeave($testCaseParams, [Services::LOGGER => $logger]);
        $this->attemptAssignLeave($testCaseParams);

        $loggedErrors = [];
        foreach ($logHandler->getRecords() as $record) {
            if ($record['level'] >= Logger::ERROR) {
                $loggedErrors[] = $record['message'];
            }
        }
        $this->assertSame([], $loggedErrors, 'The request logged an error');
    }

    public function testCreateForSelfBySupervisorRepeated(): void
    {
        $testCaseParams = $this->dataProviderForTestCreateForSelfBySupervisor()[self::SELF_ASSIGN_CASE][0];
        $this->prepareAssignLeave($testCaseParams);

        [$refusedFirst, $firstOutcome] = $this->attemptAssignLeave($testCaseParams);
        [$refusedSecond, $secondOutcome] = $this->attemptAssignLeave($testCaseParams);

        $this->assertNothingSaved(self::SUPERVISOR_ENTITLEMENT_ID, self::SUPERVISOR_DAYS_USED);
        $this->assertTrue($refusedFirst, 'Expected the first request to be refused, but ' . $firstOutcome);
        $this->assertTrue($refusedSecond, 'Expected the second request to be refused, but ' . $secondOutcome);
    }

    /**
     * A missing ASSIGN transition must refuse the assignment, not approve it.
     *
     * @dataProvider dataProviderForTestCreateWithoutAssignWorkflow
     */
    public function testCreateWithoutAssignWorkflow(TestCaseParams $testCaseParams): void
    {
        $this->prepareAssignLeave($testCaseParams);
        $this->getEntityManager()->getConnection()->executeStatement(
            "DELETE FROM ohrm_workflow_state_machine WHERE action = 'ASSIGN'"
        );
        // workflow items are cached statically, across tests
        AccessFlowStateMachineService::resetWorkflowCache();

        try {
            [$refused, $outcome] = $this->attemptAssignLeave($testCaseParams);
        } finally {
            AccessFlowStateMachineService::resetWorkflowCache();
        }

        $this->assertNothingSaved(self::SUBORDINATE_ENTITLEMENT_ID, self::SUBORDINATE_DAYS_USED);
        $this->assertTrue($refused, 'Expected the request to be refused as a client error, but ' . $outcome);
    }

    public function dataProviderForTestCreateWithoutAssignWorkflow(): array
    {
        return $this->getTestCases('AssignLeaveAPITestCases.yaml', 'CreateWithoutAssignWorkflow');
    }

    /**
     * @param array<string, object> $mockServices
     */
    private function prepareAssignLeave(TestCaseParams $testCaseParams, array $mockServices = []): void
    {
        $this->populateFixtures('AssignLeaveAPITest.yaml');
        // the fixture carries no leave tables, so leave saved by an earlier test would otherwise remain
        TestDataService::truncateSpecificTables(
            ['LeaveRequestComment', 'LeaveLeaveEntitlement', 'Leave', 'LeaveRequest']
        );
        $this->createKernelWithMockServices(
            array_merge([Services::AUTH_USER => $this->getMockAuthUser($testCaseParams)], $mockServices)
        );
        $this->registerServices($testCaseParams);
        // a refused request never reads the clock, so unlike registerMockDateTimeHelper() this expects no call
        $dateTimeHelper = $this->getMockBuilder(DateTimeHelperService::class)
            ->onlyMethods(['getNow'])
            ->getMock();
        $dateTimeHelper->method('getNow')
            ->willReturnCallback(fn () => clone $testCaseParams->getNow());
        $this->getContainer()->set(Services::DATETIME_HELPER_SERVICE, $dateTimeHelper);
    }

    /**
     * @return array{0: bool, 1: string} whether the request was refused as a client error, and what happened
     */
    private function attemptAssignLeave(TestCaseParams $testCaseParams): array
    {
        $api = $this->getApiEndpointMock(EmployeeLeaveRequestAPI::class, $testCaseParams);
        try {
            $this->validate($testCaseParams->getBody(), $api->getValidationRuleForCreate());
            $api->create();
        } catch (InvalidParamException | ForbiddenException | BadRequestException $e) {
            return [true, get_class($e) . ': ' . $e->getMessage()];
        } catch (Throwable $e) {
            return [false, get_class($e) . ': ' . $e->getMessage()];
        }
        return [false, 'the request succeeded'];
    }

    private function assertNothingSaved(int $entitlementId, float $daysUsed): void
    {
        $this->getEntityManager()->clear();
        $this->assertCount(0, $this->getEntityManager()->getRepository(Leave::class)->findAll(), 'Leave was saved');
        $this->assertCount(
            0,
            $this->getEntityManager()->getRepository(LeaveRequest::class)->findAll(),
            'A leave request was saved'
        );
        $this->assertCount(
            0,
            $this->getEntityManager()->getRepository(LeaveRequestComment::class)->findAll(),
            'A leave request comment was saved'
        );
        $this->assertCount(
            0,
            $this->getEntityManager()->getRepository(LeaveLeaveEntitlement::class)->findAll(),
            'Leave was linked to an entitlement'
        );
        /** @var LeaveEntitlement $entitlement */
        $entitlement = $this->getEntityManager()->getRepository(LeaveEntitlement::class)->find($entitlementId);
        $this->assertEquals($daysUsed, $entitlement->getDaysUsed(), 'The entitlement was consumed');
    }

    private function getOwnLeaveBalance(): float
    {
        /** @var LeaveEntitlementService $leaveEntitlementService */
        $leaveEntitlementService = $this->getContainer()->get(Services::LEAVE_ENTITLEMENT_SERVICE);
        return $leaveEntitlementService
            ->getLeaveBalance(self::SUPERVISOR_EMP_NUMBER, self::LEAVE_TYPE_ID)
            ->getBalance();
    }

    public function dataProviderForTestCreateForSelfBySupervisor(): array
    {
        return $this->getTestCases('AssignLeaveAPITestCases.yaml', 'CreateForSelfBySupervisor');
    }

    /**
     * @dataProvider dataProviderForTestGetAll
     */
    public function testGetAll(TestCaseParams $testCaseParams): void
    {
        $this->populateFixtures('EmployeeLeaveRequestAPITest.yaml');
        $this->createKernelWithMockServices([Services::AUTH_USER => $this->getMockAuthUser($testCaseParams)]);
        $this->registerServices($testCaseParams);
        $this->registerMockDateTimeHelper($testCaseParams);
        $api = $this->getApiEndpointMock(EmployeeLeaveRequestAPI::class, $testCaseParams);
        $this->assertValidTestCase($api, 'getAll', $testCaseParams);
    }

    /**
     * @return array
     */
    public function dataProviderForTestGetAll(): array
    {
        return $this->getTestCases('EmployeeLeaveRequestAPITestCases.yaml', 'GetAll');
    }
}

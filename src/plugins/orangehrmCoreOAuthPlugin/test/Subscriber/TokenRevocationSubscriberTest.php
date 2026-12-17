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

namespace OrangeHRM\Tests\OAuth\Subscriber;

use OrangeHRM\Entity\Employee;
use OrangeHRM\Entity\EmployeeTerminationRecord;
use OrangeHRM\OAuth\Dao\OAuthTokenDao;
use OrangeHRM\OAuth\Subscriber\TokenRevocationSubscriber;
use OrangeHRM\Pim\Event\EmployeeEvents;
use OrangeHRM\Pim\Event\EmployeeSavedEvent;
use OrangeHRM\Tests\Util\TestCase;

/**
 * @group OAuth
 * @group Subscriber
 */
class TokenRevocationSubscriberTest extends TestCase
{
    private function employee(bool $terminated): Employee
    {
        $employee = new Employee();
        $employee->setEmpNumber(11);
        if ($terminated) {
            $employee->setEmployeeTerminationRecord(new EmployeeTerminationRecord());
        }
        return $employee;
    }

    public function testItListensForSavedEmployees(): void
    {
        $this->assertArrayHasKey(EmployeeEvents::EMPLOYEE_SAVED, TokenRevocationSubscriber::getSubscribedEvents());
    }

    public function testTerminatingAnEmployeeRevokesTheirTokens(): void
    {
        $tokenDao = $this->getMockBuilder(OAuthTokenDao::class)->getMock();
        $tokenDao->expects($this->once())->method('revokeTokensOfEmployee')->with(11);

        $subscriber = new TokenRevocationSubscriber();
        $subscriber->setTokenDao($tokenDao);
        $subscriber->onEmployeeSaved(new EmployeeSavedEvent($this->employee(true)));
    }

    public function testAnOrdinarySaveRevokesNothing(): void
    {
        $tokenDao = $this->getMockBuilder(OAuthTokenDao::class)->getMock();
        $tokenDao->expects($this->never())->method('revokeTokensOfEmployee');

        $subscriber = new TokenRevocationSubscriber();
        $subscriber->setTokenDao($tokenDao);
        $subscriber->onEmployeeSaved(new EmployeeSavedEvent($this->employee(false)));
    }
}

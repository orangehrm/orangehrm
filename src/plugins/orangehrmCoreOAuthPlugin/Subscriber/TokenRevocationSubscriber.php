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

namespace OrangeHRM\OAuth\Subscriber;

use OrangeHRM\Entity\EmployeeTerminationRecord;
use OrangeHRM\Framework\Event\AbstractEventSubscriber;
use OrangeHRM\OAuth\Dao\OAuthTokenDao;
use OrangeHRM\Pim\Event\EmployeeEvents;
use OrangeHRM\Pim\Event\EmployeeSavedEvent;

/**
 * Ends an employee's tokens when their employment is terminated.
 *
 * A terminated employee's token is already refused when it is used. Revoking
 * means the grant does not come back by itself if the employee is reinstated:
 * each application has to be authorised again.
 */
class TokenRevocationSubscriber extends AbstractEventSubscriber
{
    private ?OAuthTokenDao $tokenDao = null;

    public function setTokenDao(OAuthTokenDao $tokenDao): void
    {
        $this->tokenDao = $tokenDao;
    }

    /**
     * @inheritDoc
     */
    public static function getSubscribedEvents(): array
    {
        return [
            EmployeeEvents::EMPLOYEE_SAVED => [['onEmployeeSaved', 0]],
        ];
    }

    public function onEmployeeSaved(EmployeeSavedEvent $event): void
    {
        $employee = $event->getEmployee();
        if ($employee->getEmployeeTerminationRecord() instanceof EmployeeTerminationRecord) {
            ($this->tokenDao ??= new OAuthTokenDao())->revokeTokensOfEmployee($employee->getEmpNumber());
        }
    }
}

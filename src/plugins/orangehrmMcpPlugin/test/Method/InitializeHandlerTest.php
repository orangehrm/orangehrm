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

namespace OrangeHRM\Tests\Mcp\Method;

use OrangeHRM\Mcp\JsonRpc\Envelope;
use OrangeHRM\Mcp\Method\InitializeHandler;
use OrangeHRM\Tests\Util\TestCase;

/**
 * @group Mcp
 * @group Method
 */
class InitializeHandlerTest extends TestCase
{
    private function instructions(): string
    {
        $result = (new InitializeHandler())->handle(Envelope::fromPayload([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'initialize',
            'params' => ['protocolVersion' => '2025-06-18'],
        ]));

        return (string) $result['instructions'];
    }

    /**
     * The instructions go to every assistant on every connection. Naming a tool
     * there sends the assistant to it even when the administrator has switched
     * it off (M-13).
     */
    public function testInstructionsNameNoTool(): void
    {
        $this->assertStringNotContainsString('rest_', $this->instructions());
        $this->assertStringNotContainsString('rest_get_pim_myself', $this->instructions());
    }

    public function testInstructionsStillAskTheAssistantToIdentifyTheUser(): void
    {
        $this->assertStringContainsString('identify who the user is', $this->instructions());
    }
}

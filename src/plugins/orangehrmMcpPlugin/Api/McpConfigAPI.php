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

namespace OrangeHRM\Mcp\Api;

use OrangeHRM\Core\Api\CommonParams;
use OrangeHRM\Core\Api\V2\Endpoint;
use OrangeHRM\Core\Api\V2\EndpointResourceResult;
use OrangeHRM\Core\Api\V2\EndpointResult;
use OrangeHRM\Core\Api\V2\Model\ArrayModel;
use OrangeHRM\Core\Api\V2\RequestParams;
use OrangeHRM\Core\Api\V2\ResourceEndpoint;
use OrangeHRM\Core\Api\V2\Validator\ParamRule;
use OrangeHRM\Core\Api\V2\Validator\ParamRuleCollection;
use OrangeHRM\Core\Api\V2\Validator\Rule;
use OrangeHRM\Core\Api\V2\Validator\Rules;
use OrangeHRM\Core\Traits\Auth\AuthUserTrait;
use OrangeHRM\Core\Traits\ORM\EntityManagerHelperTrait;
use Throwable;
use OrangeHRM\Mcp\Controller\OAuthMetadataController;
use OrangeHRM\Mcp\Audit\ConfigChangeWriter;
use OrangeHRM\Mcp\Service\McpConfigChange;
use OrangeHRM\Mcp\Service\McpHealthCheck;
use OrangeHRM\Mcp\Tool\ApiCatalog;
use OrangeHRM\Mcp\Tool\ApiSensitivity;
use OrangeHRM\Mcp\Tool\ApiVerb;
use OrangeHRM\Mcp\Traits\Service\McpConfigPolicyTrait;
use OrangeHRM\Mcp\Traits\Service\McpApiPermissionServiceTrait;
use OrangeHRM\Mcp\Traits\Service\McpOperatorLoggerTrait;

/**
 * Read and write the organisation's MCP access policy.
 *
 * Admin-only by virtue of the `ohrm_api_permission` registration and the screen
 * permission installed by the V5_10_0 migration -- this endpoint decides who may
 * reach HR data through an AI assistant, so it is an administrative control.
 *
 * GET returns the settings, the full API catalog grouped by module, and the
 * reference data the screen needs (roles, counts), so the page needs one round
 * trip rather than one per module.
 */
class McpConfigAPI extends Endpoint implements ResourceEndpoint
{
    use McpConfigPolicyTrait;
    use McpApiPermissionServiceTrait;
    use McpOperatorLoggerTrait;
    use AuthUserTrait;
    use EntityManagerHelperTrait;

    public const PARAMETER_ENABLED = 'enabled';
    public const PARAMETER_VERBS = 'verbs';
    public const PARAMETER_ALLOWED_ROLE_IDS = 'allowedRoleIds';
    public const PARAMETER_API_PERMISSIONS = 'apiPermissions';

    /**
     * @inheritDoc
     */
    public function getOne(): EndpointResult
    {
        $policy = $this->getMcpConfigPolicy();
        $permissions = $this->getMcpApiPermissionService();
        $catalog = new ApiCatalog();
        $permissionMap = $permissions->getPermissionMap();

        return new EndpointResourceResult(ArrayModel::class, [
            self::PARAMETER_ENABLED => $policy->isEnabled(),
            self::PARAMETER_VERBS => $policy->getVerbSwitches(),
            // The verbs this release serves, so the screen draws its switches
            // and columns from the server rather than from its own list (M-15).
            'verbOptions' => array_map(
                static function (string $verb): array {
                    return [
                        'key' => $verb,
                        'label' => ApiVerb::label($verb),
                        'risk' => ApiVerb::risk($verb),
                    ];
                },
                ApiVerb::supported()
            ),
            self::PARAMETER_ALLOWED_ROLE_IDS => $policy->getAllowedRoleIds(),
            'readOnly' => $policy->isReadOnly(),
            // The grid, grouped so 190 rows arrive as 14 sections rather than
            // one list nobody will read.
            'modules' => $catalog->getGroupedByModule($permissionMap),
            'counts' => $catalog->getCounts($permissionMap),
            'sensitivityLevels' => array_map(
                static function (int $level): array {
                    return ['level' => $level, 'name' => ApiSensitivity::nameOf($level)];
                },
                ApiSensitivity::levels()
            ),
            // The same checks `mcp:doctor` prints. An HR administrator should
            // not need a terminal to find out whether this instance can serve
            // a client at all.
            'healthChecks' => $this->getHealthChecks(),
            'availableRoles' => $this->getSelectableRoles(),
        ]);
    }

    /**
     * @inheritDoc
     */
    public function getValidationRuleForGetOne(): ParamRuleCollection
    {
        // The route supplies `id: 0` so GenericRestController routes GET to
        // getOne(); the validator rejects parameters it has not been told about.
        return new ParamRuleCollection(new ParamRule(CommonParams::PARAMETER_ID));
    }

    /**
     * @inheritDoc
     */
    public function update(): EndpointResult
    {
        $policy = $this->getMcpConfigPolicy();
        $connection = $this->getEntityManager()->getConnection();
        $before = $this->currentSettings();

        // The save and its record commit together: a change that cannot be
        // recorded is rolled back rather than left unexplained (M-09, M-10).
        $connection->beginTransaction();
        try {
            $policy->setEnabled(
                $this->getRequestParams()->getBoolean(RequestParams::PARAM_TYPE_BODY, self::PARAMETER_ENABLED)
            );

            // Absent means "leave as it was"; present-but-empty means "clear it".
            // The distinction matters because a caller that does not render a
            // control must not silently wipe the setting behind it.
            $verbs = $this->getRequestParams()->getArrayOrNull(
                RequestParams::PARAM_TYPE_BODY,
                self::PARAMETER_VERBS
            );
            if ($verbs !== null) {
                $switches = [];
                foreach (ApiVerb::all() as $verb) {
                    if (array_key_exists($verb, $verbs)) {
                        $switches[$verb] = (bool) $verbs[$verb];
                    }
                }
                $policy->setVerbSwitches($switches);
            }

            $roleIds = $this->getRequestParams()->getArrayOrNull(
                RequestParams::PARAM_TYPE_BODY,
                self::PARAMETER_ALLOWED_ROLE_IDS
            );
            if ($roleIds !== null) {
                $policy->setAllowedRoleIds($roleIds);
            }

            $toolChanges = $this->saveApiPermissions();

            $after = $this->currentSettings();
            $changedSettings = McpConfigChange::changedSettings($before, $after);
            $recorded = $changedSettings !== [] || $toolChanges !== [];
            if ($recorded) {
                (new ConfigChangeWriter())->write(
                    $connection,
                    (int) $this->getAuthUser()->getUserId(),
                    $changedSettings,
                    McpConfigChange::details($before, $after, $toolChanges),
                    count($toolChanges)
                );
            }

            $connection->commit();
        } catch (Throwable $e) {
            $connection->rollBack();
            throw $e;
        }

        // The application log repeats the record in one line, after the commit.
        if ($recorded) {
            $this->getMcpOperatorLogger()->logConfigChange(
                (int) $this->getAuthUser()->getUserId(),
                $changedSettings,
                count($toolChanges)
            );
        }

        return $this->getOne();
    }

    /**
     * The settings the admin screen can change, for before/after comparison.
     *
     * @return array<string, mixed>
     */
    private function currentSettings(): array
    {
        $policy = $this->getMcpConfigPolicy();

        return [
            'enabled' => $policy->isEnabled(),
            'verbs' => $policy->getVerbSwitches(),
            'allowed_role_ids' => $policy->getAllowedRoleIds(),
        ];
    }

    /**
     * Applies the grid.
     *
     * Sent as [{apiName, read, create, update, delete}, ...]: a list, not a map,
     * because the keys are fully qualified class names and a JSON object keyed
     * by backslash-laden strings is miserable to validate and worse to debug.
     *
     * Only classes the screen actually rendered are written; see the Dao, which
     * ignores names with no row.
     */
    private function saveApiPermissions(): array
    {
        $rows = $this->getRequestParams()->getArrayOrNull(
            RequestParams::PARAM_TYPE_BODY,
            self::PARAMETER_API_PERMISSIONS
        );
        if ($rows === null) {
            return [];
        }

        $flags = [];
        foreach ($rows as $row) {
            if (!is_array($row) || !isset($row['apiName']) || !is_string($row['apiName'])) {
                continue;
            }
            $flags[$row['apiName']] = [
                ApiVerb::READ => !empty($row[ApiVerb::READ]),
                ApiVerb::CREATE => !empty($row[ApiVerb::CREATE]),
                ApiVerb::UPDATE => !empty($row[ApiVerb::UPDATE]),
                ApiVerb::DELETE => !empty($row[ApiVerb::DELETE]),
            ];
        }

        $permissions = $this->getMcpApiPermissionService();
        $changes = $permissions->getDao()->saveFlags($flags);
        // getOne() runs next and would otherwise answer from the map read
        // before the save.
        $permissions->reset();

        return $changes;
    }

    /**
     * @inheritDoc
     */
    public function getValidationRuleForUpdate(): ParamRuleCollection
    {
        return new ParamRuleCollection(
            new ParamRule(CommonParams::PARAMETER_ID),
            new ParamRule(self::PARAMETER_ENABLED, new Rule(Rules::BOOL_VAL)),
            $this->getValidationDecorator()->notRequiredParamRule(
                new ParamRule(self::PARAMETER_VERBS, new Rule(Rules::ARRAY_TYPE))
            ),
            $this->getValidationDecorator()->notRequiredParamRule(
                new ParamRule(self::PARAMETER_ALLOWED_ROLE_IDS, new Rule(Rules::ARRAY_TYPE))
            ),
            $this->getValidationDecorator()->notRequiredParamRule(
                new ParamRule(self::PARAMETER_API_PERMISSIONS, new Rule(Rules::ARRAY_TYPE))
            ),
        );
    }

    /**
     * @inheritDoc
     */
    public function delete(): EndpointResult
    {
        throw $this->getNotImplementedException();
    }

    /**
     * @inheritDoc
     */
    public function getValidationRuleForDelete(): ParamRuleCollection
    {
        throw $this->getNotImplementedException();
    }

    /**
     * @return array{ready:bool,results:array<int,array<string,string>>}
     */
    private function getHealthChecks(): array
    {
        // The origin the administrator is actually using, rather than the
        // command's guess: the TLS check is about how this instance is
        // reached, and the request knows that exactly.
        $httpRequest = $this->getRequest()->getHttpRequest();
        $host = OAuthMetadataController::getHostOrigin($httpRequest);

        // The screen is the one place that can answer the discovery question
        // for certain: this request arrived the way a client's would, so
        // whatever sits between the host and the application is right here.
        $results = (new McpHealthCheck())->all($host, $httpRequest->getBaseUrl());

        return ['ready' => McpHealthCheck::isReady($results), 'results' => $results];
    }

    /**
     * Roles a human is actually assigned. Derived roles such as Supervisor and
     * HiringManager are computed per request rather than assigned, so gating on
     * them here would not behave the way an administrator expects.
     */
    private function getSelectableRoles(): array
    {
        $rows = $this->getEntityManager()->getConnection()->fetchAllAssociative(
            'SELECT id, name, display_name FROM ohrm_user_role WHERE is_assignable = 1 ORDER BY name'
        );

        return array_map(static function (array $row): array {
            return [
                'id' => (int) $row['id'],
                'name' => $row['name'],
                'displayName' => $row['display_name'] ?? $row['name'],
            ];
        }, $rows);
    }

}

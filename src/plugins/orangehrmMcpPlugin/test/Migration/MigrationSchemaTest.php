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

namespace OrangeHRM\Tests\Mcp\Migration;

use PHPUnit\Framework\TestCase;

/**
 * Schema decisions in the 5.10 migration that are easy to undo by accident and
 * expensive to discover afterwards.
 *
 * A source-level check, deliberately: the MCP suite runs without a database, and
 * the statement being guarded only ever executes on a fresh install. What it
 * protects is the reasoning, not the syntax -- the comment beside the constraint
 * says why, and this fails if someone tightens it back.
 *
 * @group Mcp
 * @group Migration
 */
class MigrationSchemaTest extends TestCase
{
    private function migrationSource(): string
    {
        $path = __DIR__ . '/../../../../../installer/Migration/V5_10_0/Migration.php';
        $source = file_get_contents($path);
        $this->assertIsString($source, 'the 5.10 migration moved; this test needs its new path');

        return $source;
    }

    /**
     * The audit log carries no foreign key to `ohrm_user`, and that is the whole
     * design: the id has to survive the account. RESTRICT would make an MCP user
     * unpurgeable, SET NULL would erase the actor the log exists to name, and
     * CASCADE would delete the evidence. Anyone adding a constraint here is
     * undoing a decision, so this fails loudly.
     */
    public function testAuditLogHasNoForeignKeyToUser(): void
    {
        $source = $this->migrationSource();

        $this->assertStringNotContainsString(
            'fk_mcp_audit_user',
            $source,
            'ohrm_mcp_audit_log.user_id must not be constrained: a purged user id stays in the log'
        );
        $this->assertStringNotContainsString(
            "addForeignKey('ohrm_mcp_audit_log'",
            $source,
            'ohrm_mcp_audit_log must carry no foreign key'
        );
    }

    /**
     * Lookups by user are the point of the table, and the column is still
     * indexed even though nothing constrains it.
     */
    public function testAuditUserColumnStaysIndexed(): void
    {
        $this->assertStringContainsString(
            "addIndex(['user_id'], 'idx_mcp_audit_user_id')",
            $this->migrationSource(),
            'dropping the constraint must not cost the index'
        );
    }

    /**
     * The config change record outlives the account that made the change, for
     * the same reason as the audit log: no foreign key to the actor (M-09).
     */
    public function testConfigChangeLogHasNoForeignKeyToUser(): void
    {
        $source = $this->migrationSource();

        $this->assertStringContainsString('ohrm_mcp_config_change_log', $source);
        $this->assertStringNotContainsString(
            "addForeignKey('ohrm_mcp_config_change_log'",
            $source,
            'ohrm_mcp_config_change_log must carry no foreign key'
        );
    }

    /**
     * Tokens carry their scopes, so a read-only token can be refused writes
     * after it is issued (R-27). The column is added with a guard, so both fresh
     * installs and upgrades get it.
     */
    public function testAccessTokensGainAScopesColumn(): void
    {
        $source = $this->migrationSource();

        $this->assertStringContainsString("'ohrm_oauth2_access_token'", $source);
        $this->assertStringContainsString("'scopes'", $source);
    }

    /**
     * The client flag that makes a client an AI assistant, so its consent requires
     * mcp:read (R-27).
     */
    public function testOAuthClientsGainAnAssistantFlag(): void
    {
        $source = $this->migrationSource();

        $this->assertStringContainsString("'ohrm_oauth2_client'", $source);
        $this->assertStringContainsString("'is_mcp_assistant'", $source);
    }

    /**
     * The admin form's label comes from the 5.10 translation file, which the
     * migration loads, so the label is never shown as a raw key.
     */
    public function testTheAssistantLabelIsTranslatedByTheMigration(): void
    {
        $source = $this->migrationSource();
        $this->assertStringContainsString("insertOrUpdateLangStrings(__DIR__, 'admin')", $source);

        $file = __DIR__ . '/../../../../../installer/Migration/V5_10_0/lang-string/admin.yaml';
        $this->assertFileExists($file);
        $this->assertStringContainsString('ai_assistant_client', (string) file_get_contents($file));
    }


    /**
     * The two Claude clients ship with fixed ids, because neither product can be
     * given one by the person signing in. The ids and callbacks are a contract
     * with things outside this repository: `Orange MCP` with OrangeHRM
     * Enterprise, and the Claude Code id and port with the OrangeHRM plugin's
     * `.mcp.json`. Changing either here alone breaks sign-in with invalid_client.
     */
    public function testTheClaudeClientsAreSeededWithTheirPublishedIds(): void
    {
        $source = $this->migrationSource();

        $this->assertStringContainsString('$this->seedAssistantClients();', $source);
        $this->assertStringContainsString("'client_id' => 'Orange MCP'", $source);
        $this->assertStringContainsString(
            "'redirect_uri' => 'https://claude.ai/api/mcp/auth_callback'",
            $source
        );
        $this->assertStringContainsString("'client_id' => 'orangehrm_claude_code'", $source);
        $this->assertStringContainsString(
            "'redirect_uri' => 'http://localhost:38080/callback'",
            $source
        );
    }

    /**
     * A seeded client is public and flagged as an AI assistant, so its tokens
     * always carry mcp:read (R-27). An unflagged or confidential seed would hand
     * out tokens with full REST authority to anyone who installs the plugin.
     */
    public function testTheSeededClientsArePublicAssistants(): void
    {
        $source = $this->migrationSource();
        $start = strpos($source, 'private function seedAssistantClients()');
        $this->assertNotFalse($start);
        $body = substr($source, $start, 2600);

        $this->assertStringContainsString("->setParameter('mcpAssistant', true, Types::BOOLEAN)", $body);
        $this->assertStringContainsString("->setParameter('confidential', false, Types::BOOLEAN)", $body);
        $this->assertStringContainsString("->setParameter('clientSecret', null)", $body);
    }

    /**
     * The seed runs after the column it writes exists, and never overwrites a
     * row an administrator registered or edited under the same id.
     */
    public function testTheSeedFollowsTheFlagColumnAndSkipsExistingRows(): void
    {
        $source = $this->migrationSource();

        $this->assertLessThan(
            strpos($source, '$this->seedAssistantClients();'),
            strpos($source, '$this->addOAuthClientMcpAssistantColumn();'),
            'the is_mcp_assistant column must exist before the clients are seeded'
        );
        $start = strpos($source, 'private function seedAssistantClients()');
        $body = substr($source, (int) $start, 2600);
        $this->assertStringContainsString("->where('client.client_id = :clientId')", $body);
        $this->assertStringContainsString('continue;', $body);
    }
}

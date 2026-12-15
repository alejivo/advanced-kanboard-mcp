<?php

require_once __DIR__ . '/McpTestCase.php';

use Kanboard\Core\Plugin\SchemaHandler;
use Kanboard\Plugin\AdvancedModelContextProtocol\Model\McpTokenModel;

class SchemaSourceTest extends McpTestCase
{
    public function testVersionConstantIs4AndGrantsFollowTheTokenCleanup(): void
    {
        $insertSql = [
            'Sqlite.php' => 'INSERT OR IGNORE INTO mcp_endpoint_grants',
            'Mysql.php' => 'INSERT IGNORE INTO mcp_endpoint_grants',
            'Postgres.php' => 'ON CONFLICT (user_id, endpoint) DO NOTHING',
        ];

        foreach ($insertSql as $filename => $sql) {
            $source = file_get_contents(dirname(__DIR__) . '/Schema/' . $filename);
            $this->assertIsString($source);
            $this->assertStringContainsString('const VERSION = 7;', $source);
            $this->assertStringContainsString('function version_3', $source);
            $this->assertStringContainsString('function version_4', $source);
            $this->assertStringContainsString('function version_5', $source);
            $this->assertStringContainsString('function version_6', $source);
            $this->assertStringContainsString('function version_7', $source);
            $this->assertStringContainsString('mcp_opt_out_new_read_grants', $source);
            $this->assertStringContainsString('download_task_file', $source);
            $this->assertStringContainsString('expires_at', $source);
            $this->assertStringContainsString('mcp_endpoint_grants', $source);
            $this->assertStringContainsString('McpCatalog.php', $source);
            $this->assertStringContainsString(':user_id', $source);
            $this->assertStringContainsString(':endpoint', $source);
            $this->assertStringContainsString($sql, $source);
            $this->assertStringContainsString('token_plain', $source);
            $this->assertStringNotContainsString('token_plain TEXT', $source);
            $this->assertStringNotContainsString('token_plain VARCHAR', $source);
            $this->assertStringNotContainsString('token_plain CHAR', $source);
            $this->assertStringNotContainsString('FOREIGN KEY', $source);
            $this->assertStringNotContainsString('REFERENCES', $source);
        }

        $mysql = file_get_contents(dirname(__DIR__) . '/Schema/Mysql.php');
        $this->assertStringContainsString('information_schema.TABLES', $mysql);
        $this->assertStringContainsString('DROP COLUMN token_plain', $mysql);
    }

    public function testLoadSchemaReachesVersion4AndExistingTokenStillAuthenticates(): void
    {
        $this->assertSame(7, \Kanboard\Plugin\AdvancedModelContextProtocol\Schema\VERSION);
        $this->assertTrue(function_exists('\Kanboard\Plugin\AdvancedModelContextProtocol\Schema\version_7'));

        $schema = new SchemaHandler($this->container);
        $this->assertSame(7, $schema->getSchemaVersion('AdvancedModelContextProtocol'));

        $userId = $this->createUser('schema-auth-user');
        $plain = $this->container['mcpTokenModel']->regenerateForUser($userId);
        $hash = $this->container['db']->table(McpTokenModel::TABLE)->eq('user_id', $userId)->findOneColumn('token');

        $schema->loadSchema('AdvancedModelContextProtocol');

        $this->assertSame(7, $schema->getSchemaVersion('AdvancedModelContextProtocol'));
        $this->assertSame(
            $hash,
            $this->container['db']->table(McpTokenModel::TABLE)->eq('user_id', $userId)->findOneColumn('token')
        );
        $this->assertSame($userId, $this->container['mcpTokenModel']->authenticate($plain));
    }

    public function testRenamedPluginReplaysSchemaAndExistingTokenStillAuthenticates(): void
    {
        $userId = $this->createUser('schema-rename-user');
        $plain = $this->container['mcpTokenModel']->regenerateForUser($userId);
        $hash = $this->container['db']->table(McpTokenModel::TABLE)->eq('user_id', $userId)->findOneColumn('token');

        $versions = $this->container['db']->table(SchemaHandler::TABLE_SCHEMA);
        $this->assertTrue($versions->insert([
            'plugin' => 'modelcontextprotocol',
            'version' => 7,
        ]));
        $versions->eq('plugin', 'advancedmodelcontextprotocol')->remove();

        $schema = new SchemaHandler($this->container);
        $this->assertSame(7, $schema->getSchemaVersion('ModelContextProtocol'));
        $this->assertSame(0, $schema->getSchemaVersion('AdvancedModelContextProtocol'));

        $schema->loadSchema('AdvancedModelContextProtocol');

        $this->assertSame(7, $schema->getSchemaVersion('AdvancedModelContextProtocol'));
        $this->assertSame(
            $hash,
            $this->container['db']->table(McpTokenModel::TABLE)->eq('user_id', $userId)->findOneColumn('token')
        );
        $this->assertSame($userId, $this->container['mcpTokenModel']->authenticate($plain));
    }
}

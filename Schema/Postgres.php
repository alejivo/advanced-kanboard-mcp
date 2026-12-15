<?php

namespace Kanboard\Plugin\AdvancedModelContextProtocol\Schema;

require_once __DIR__ . '/../Core/McpCatalog.php';

const VERSION = 7;

function version_1($pdo)
{
    $pdo->exec('
        CREATE TABLE IF NOT EXISTS mcp_tokens (
            id SERIAL PRIMARY KEY,
            token VARCHAR(255) NOT NULL UNIQUE,
            is_active BOOLEAN DEFAULT TRUE,
            created_at INTEGER NOT NULL
        )
    ');

    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_mcp_token ON mcp_tokens (token)');
    // A renamed install replays this against the current table, which no
    // longer has is_active. Creating the index then aborts the plugin load.
    if (mcp_postgres_column_exists($pdo, 'mcp_tokens', 'is_active')) {
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_mcp_active ON mcp_tokens (is_active)');
    }
}

function version_2($pdo)
{
    if (!mcp_postgres_table_exists($pdo, 'mcp_tokens')) {
        mcp_postgres_create_tokens($pdo);
        return;
    }

    if (mcp_postgres_column_exists($pdo, 'mcp_tokens', 'user_id')) {
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_mcp_token ON mcp_tokens (token)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_mcp_user  ON mcp_tokens (user_id)');
        return;
    }

    // Drop legacy global tokens; they are not tied to any user.
    $pdo->exec('DELETE FROM mcp_tokens');
    $pdo->exec('DROP TABLE mcp_tokens');
    mcp_postgres_create_tokens($pdo);
}

function version_3($pdo)
{
    if (!mcp_postgres_table_exists($pdo, 'mcp_tokens')) {
        mcp_postgres_create_tokens($pdo);
        return;
    }

    if (!mcp_postgres_column_exists($pdo, 'mcp_tokens', 'token_plain')) {
        return;
    }

    $pdo->exec('ALTER TABLE mcp_tokens DROP COLUMN token_plain');
}

function version_4($pdo)
{
    version_3($pdo);

    // A grants table from an earlier build already holds the backfill. A second
    // run would turn writes on for tokens created after that build.
    if (mcp_postgres_table_exists($pdo, 'mcp_endpoint_grants')) {
        return;
    }

    $pdo->exec('
        CREATE TABLE IF NOT EXISTS mcp_endpoint_grants (
            user_id  INTEGER     NOT NULL,
            endpoint VARCHAR(64) NOT NULL,
            enabled  SMALLINT    NOT NULL,
            PRIMARY KEY (user_id, endpoint)
        )
    ');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_mcp_endpoint_grants_user ON mcp_endpoint_grants (user_id)');

    $insert = $pdo->prepare(
        'INSERT INTO mcp_endpoint_grants (user_id, endpoint, enabled) VALUES (:user_id, :endpoint, 1) ON CONFLICT (user_id, endpoint) DO NOTHING'
    );
    mcp_backfill_write_grants($pdo, $insert);
}

/**
 * Enable every write-class catalog endpoint for users who already have a token.
 * Names come from the catalog constant. user_id and endpoint are bound parameters.
 */
function mcp_backfill_write_grants($pdo, $insert)
{
    $users = $pdo->query('SELECT user_id FROM mcp_tokens');
    if ($users === false) {
        return;
    }

    foreach ($users->fetchAll(\PDO::FETCH_ASSOC) as $row) {
        foreach (\Kanboard\Plugin\AdvancedModelContextProtocol\Core\McpCatalog::ENDPOINTS as $endpoint) {
            if ($endpoint['defaultEnabled'] === true) {
                continue;
            }
            $insert->execute([
                ':user_id' => (int) $row['user_id'],
                ':endpoint' => $endpoint['name'],
            ]);
        }
    }
}

/**
 * Insert enabled=0 for the v1.2.8 read tools for users who already have grants.
 * Existing rows are left alone (INSERT IGNORE / OR IGNORE / ON CONFLICT).
 */
function mcp_opt_out_new_read_grants($pdo, $insert)
{
    $users = $pdo->query('SELECT DISTINCT user_id FROM mcp_endpoint_grants');
    if ($users === false) {
        return;
    }

    $endpoints = [
        'get_subtasks',
        'get_subtask',
        'get_task_files',
        'get_task_file',
        'download_task_file',
    ];

    foreach ($users->fetchAll(\PDO::FETCH_ASSOC) as $row) {
        foreach ($endpoints as $endpoint) {
            $insert->execute([
                ':user_id' => (int) $row['user_id'],
                ':endpoint' => $endpoint,
            ]);
        }
    }
}

function mcp_postgres_create_tokens($pdo)
{
    $pdo->exec('
        CREATE TABLE IF NOT EXISTS mcp_tokens (
            id          SERIAL  PRIMARY KEY,
            user_id     INTEGER NOT NULL,
            token       CHAR(64) NOT NULL,
            created_at  INTEGER NOT NULL,
            CONSTRAINT uq_mcp_user  UNIQUE (user_id),
            CONSTRAINT uq_mcp_token UNIQUE (token)
        )
    ');

    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_mcp_token ON mcp_tokens (token)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_mcp_user  ON mcp_tokens (user_id)');
}

function version_5($pdo)
{
    if (!mcp_postgres_table_exists($pdo, 'mcp_tokens')) {
        mcp_postgres_create_tokens($pdo);
    }
    if (!mcp_postgres_column_exists($pdo, 'mcp_tokens', 'expires_at')) {
        $pdo->exec('ALTER TABLE mcp_tokens ADD COLUMN expires_at INTEGER');
    }
    if (!mcp_postgres_column_exists($pdo, 'mcp_tokens', 'rotation_notified_on')) {
        $pdo->exec('ALTER TABLE mcp_tokens ADD COLUMN rotation_notified_on INTEGER');
    }
}

function version_6($pdo)
{
    version_5($pdo);
}

function version_7($pdo)
{
    version_6($pdo);

    if (!mcp_postgres_table_exists($pdo, 'mcp_endpoint_grants')) {
        return;
    }

    // Users who already saved the gateway have grant rows. Missing rows for
    // newly catalogued default-on reads would turn those tools on. Opt them
    // out so a locked-down token does not gain download_task_file and the
    // other new reads without an explicit enable.
    $insert = $pdo->prepare(
        'INSERT INTO mcp_endpoint_grants (user_id, endpoint, enabled) VALUES (:user_id, :endpoint, 0) ON CONFLICT (user_id, endpoint) DO NOTHING'
    );
    mcp_opt_out_new_read_grants($pdo, $insert);
}

function mcp_postgres_table_exists($pdo, $table)
{
    $statement = $pdo->prepare('SELECT to_regclass(?)');
    $statement->execute(['public.' . $table]);
    $name = $statement->fetchColumn();

    return $name !== null && $name !== false && $name !== '';
}

function mcp_postgres_column_exists($pdo, $table, $column)
{
    $statement = $pdo->prepare(
        'SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = ? AND column_name = ?'
    );
    $statement->execute([$table, $column]);

    return (int) $statement->fetchColumn() > 0;
}

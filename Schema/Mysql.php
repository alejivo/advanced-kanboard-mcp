<?php

namespace Kanboard\Plugin\AdvancedModelContextProtocol\Schema;

require_once __DIR__ . '/../Core/McpCatalog.php';

const VERSION = 7;

function version_1($pdo)
{
    $pdo->exec('
        CREATE TABLE IF NOT EXISTS mcp_tokens (
            id INT NOT NULL AUTO_INCREMENT,
            token VARCHAR(255) NOT NULL UNIQUE,
            is_active TINYINT(1) DEFAULT 1,
            created_at INT NOT NULL,
            PRIMARY KEY(id),
            KEY idx_token (token),
            KEY idx_active (is_active)
        ) ENGINE=InnoDB CHARSET=utf8
    ');
}

function version_2($pdo)
{
    // MySQL commits DROP TABLE immediately. If CREATE then fails, the schema
    // version stays at 1 and the next boot must be able to create the table.
    if (!mcp_mysql_table_exists($pdo, 'mcp_tokens')) {
        mcp_mysql_create_tokens($pdo);
        return;
    }

    // The per-user table is already in place. Its UNIQUE keys are the indexes.
    if (mcp_mysql_column_exists($pdo, 'mcp_tokens', 'user_id')) {
        return;
    }

    // Drop legacy global tokens; they are not tied to any user.
    $pdo->exec('DELETE FROM mcp_tokens');
    $pdo->exec('DROP TABLE mcp_tokens');
    mcp_mysql_create_tokens($pdo);
}

function version_3($pdo)
{
    if (!mcp_mysql_table_exists($pdo, 'mcp_tokens')) {
        mcp_mysql_create_tokens($pdo);
        return;
    }

    if (!mcp_mysql_column_exists($pdo, 'mcp_tokens', 'token_plain')) {
        return;
    }

    $pdo->exec('ALTER TABLE mcp_tokens DROP COLUMN token_plain');
}

function version_4($pdo)
{
    version_3($pdo);

    // A grants table from an earlier build already holds the backfill. A second
    // run would turn writes on for tokens created after that build.
    if (mcp_mysql_table_exists($pdo, 'mcp_endpoint_grants')) {
        return;
    }

    // MySQL commits CREATE TABLE immediately. The backfill fills a staging
    // table that is renamed last, so a failed backfill runs again next boot.
    $pdo->exec('DROP TABLE IF EXISTS mcp_endpoint_grants_v4');
    $pdo->exec('
        CREATE TABLE mcp_endpoint_grants_v4 (
            user_id  INT         NOT NULL,
            endpoint VARCHAR(64) NOT NULL,
            enabled  TINYINT     NOT NULL,
            PRIMARY KEY (user_id, endpoint),
            KEY idx_mcp_endpoint_grants_user (user_id)
        ) ENGINE=InnoDB CHARSET=utf8
    ');

    $insert = $pdo->prepare(
        'INSERT IGNORE INTO mcp_endpoint_grants_v4 (user_id, endpoint, enabled) VALUES (:user_id, :endpoint, 1)'
    );
    mcp_backfill_write_grants($pdo, $insert);

    $pdo->exec('RENAME TABLE mcp_endpoint_grants_v4 TO mcp_endpoint_grants');
}

function version_5($pdo)
{
    if (!mcp_mysql_table_exists($pdo, 'mcp_tokens')) {
        mcp_mysql_create_tokens($pdo);
    }
    if (!mcp_mysql_column_exists($pdo, 'mcp_tokens', 'expires_at')) {
        $pdo->exec('ALTER TABLE mcp_tokens ADD COLUMN expires_at INT NULL');
    }
    if (!mcp_mysql_column_exists($pdo, 'mcp_tokens', 'rotation_notified_on')) {
        $pdo->exec('ALTER TABLE mcp_tokens ADD COLUMN rotation_notified_on INT NULL');
    }
}

function version_6($pdo)
{
    version_5($pdo);
}

function version_7($pdo)
{
    version_6($pdo);

    if (!mcp_mysql_table_exists($pdo, 'mcp_endpoint_grants')) {
        return;
    }

    // Users who already saved the gateway have grant rows. Missing rows for
    // newly catalogued default-on reads would turn those tools on. Opt them
    // out so a locked-down token does not gain download_task_file and the
    // other new reads without an explicit enable.
    $insert = $pdo->prepare(
        'INSERT IGNORE INTO mcp_endpoint_grants (user_id, endpoint, enabled) VALUES (:user_id, :endpoint, 0)'
    );
    mcp_opt_out_new_read_grants($pdo, $insert);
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

function mcp_mysql_create_tokens($pdo)
{
    $pdo->exec('
        CREATE TABLE IF NOT EXISTS mcp_tokens (
            id          INT          NOT NULL AUTO_INCREMENT,
            user_id     INT          NOT NULL,
            token       VARCHAR(64)  NOT NULL,
            created_at  INT          NOT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY idx_mcp_user  (user_id),
            UNIQUE KEY idx_mcp_token (token)
        ) ENGINE=InnoDB CHARSET=utf8
    ');
}

function mcp_mysql_table_exists($pdo, $table)
{
    $statement = $pdo->prepare(
        'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?'
    );
    $statement->execute([$table]);

    return (int) $statement->fetchColumn() > 0;
}

function mcp_mysql_column_exists($pdo, $table, $column)
{
    $statement = $pdo->prepare(
        'SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?'
    );
    $statement->execute([$table, $column]);

    return (int) $statement->fetchColumn() > 0;
}

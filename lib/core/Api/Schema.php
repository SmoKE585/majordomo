<?php

namespace MajorDoMo\Core\Api;

use MajorDoMo\Core\Database;

/**
 * DDL для API-токенов и публичных webhook-входов.
 * Изменения: 2026-10-23 — тип webhook, сценарий и собственный PHP-код.
 * Изменения: 2026-10-23 — отдельная таблица пользовательских сеансов.
 * Изменения: 2026-10-22 — добавлена схема api_hooks.
 * Изменения: 2026-12-22 — ключи и одноразовые запросы WebAuthn.
 */
final class Schema
{
    public static function sql(bool $sqlite = false): string
    {
        $id = $sqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY';
        $tail = $sqlite ? '' : ' ENGINE=InnoDB ROW_FORMAT=DYNAMIC DEFAULT CHARSET=utf8mb4';
        return "CREATE TABLE IF NOT EXISTS api_tokens (
            ID $id, NAME varchar(190) NOT NULL, TOKEN_HASH char(64) NOT NULL UNIQUE,
            PREFIX varchar(16) NOT NULL, CREATED_AT bigint NOT NULL, EXPIRES_AT bigint DEFAULT NULL,
            REVOKED_AT bigint DEFAULT NULL, LAST_USED_AT bigint DEFAULT NULL
        )$tail";
    }

    /**
     * Публичные webhook-входы. SECRET_HASH — единственная хранимая форма
     * секрета ссылки; HEADER_SECRET_HASH хранит необязательный секрет заголовка.
     *
     * @return string[]
     */
    public static function hooksStatements(bool $sqlite = false): array
    {
        $id = $sqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY';
        $tail = $sqlite ? '' : ' ENGINE=InnoDB ROW_FORMAT=DYNAMIC DEFAULT CHARSET=utf8mb4';
        $moduleIndex = $sqlite ? '' : ",\n                KEY idx_api_hooks_module (MODULE)";
        $statements = array(
            "CREATE TABLE IF NOT EXISTS api_hooks (
                ID $id,
                NAME varchar(190) NOT NULL,
                MODULE varchar(100) NOT NULL,
                HANDLER varchar(255) NOT NULL,
                HANDLER_TYPE varchar(16) NOT NULL DEFAULT 'module',
                SCRIPT_ID int unsigned DEFAULT NULL,
                CODE text DEFAULT NULL,
                SECRET_HASH char(64) NOT NULL UNIQUE,
                SECRET_PREFIX varchar(16) NOT NULL,
                METHODS varchar(64) NOT NULL DEFAULT 'POST',
                HEADER_NAME varchar(100) DEFAULT NULL,
                HEADER_SECRET_HASH char(64) DEFAULT NULL,
                ENABLED tinyint unsigned NOT NULL DEFAULT 1,
                CREATED_AT bigint NOT NULL,
                UPDATED_AT bigint NOT NULL,
                LAST_USED_AT bigint DEFAULT NULL,
                LAST_STATUS int DEFAULT NULL,
                LAST_METHOD varchar(10) DEFAULT NULL$moduleIndex
            )$tail",
        );
        if ($sqlite) {
            $statements[] = 'CREATE INDEX IF NOT EXISTS idx_api_hooks_module ON api_hooks (MODULE)';
        }
        return $statements;
    }

    public static function install(Database $db): void
    {
        $db->requireExec(self::sql());
        $db->requireExec(self::userSessionsSql());
        foreach (self::passkeyStatements() as $statement) $db->requireExec($statement);
        foreach (self::hooksStatements() as $statement) {
            $db->requireExec($statement);
        }
    }

    public static function passkeyStatements(bool $sqlite = false): array
    {
        $id = $sqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY';
        $tail = $sqlite ? '' : ' ENGINE=InnoDB ROW_FORMAT=DYNAMIC DEFAULT CHARSET=utf8mb4';
        return array(
            "CREATE TABLE IF NOT EXISTS auth_passkeys (ID $id, USER_ID int unsigned NOT NULL, USER_STAMP char(64) NOT NULL,
                CREDENTIAL_HASH char(64) NOT NULL UNIQUE, CREDENTIAL_ID text NOT NULL, USER_HANDLE varchar(100) NOT NULL,
                PUBLIC_KEY text NOT NULL, SIGN_COUNT bigint NOT NULL, NAME varchar(190) NOT NULL,
                CREATED_AT bigint NOT NULL, LAST_USED_AT bigint DEFAULT NULL)$tail",
            "CREATE TABLE IF NOT EXISTS auth_passkey_challenges (CHALLENGE_HASH char(64) NOT NULL PRIMARY KEY,
                PURPOSE varchar(16) NOT NULL, ORIGIN varchar(255) NOT NULL, USER_ID int unsigned NOT NULL,
                USER_STAMP char(64) NOT NULL, USER_HANDLE varchar(100) NOT NULL, EXPIRES_AT bigint NOT NULL)$tail",
        );
    }

    public static function userSessionsSql(bool $sqlite = false): string
    {
        $id = $sqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY';
        $tail = $sqlite ? '' : ' ENGINE=InnoDB ROW_FORMAT=DYNAMIC DEFAULT CHARSET=utf8mb4';
        $index = $sqlite ? '' : ', KEY idx_api_user_sessions_expiry (EXPIRES_AT)';
        return "CREATE TABLE IF NOT EXISTS api_user_sessions (
            ID $id, TOKEN_HASH char(64) NOT NULL UNIQUE, USER_ID int unsigned NOT NULL,
            USER_STAMP char(64) NOT NULL, CREATED_AT bigint NOT NULL, LAST_USED_AT bigint NOT NULL,
            EXPIRES_AT bigint NOT NULL, REVOKED_AT bigint DEFAULT NULL$index
        )$tail";
    }

    public static function installHooks(Database $db): void
    {
        foreach (self::hooksStatements() as $statement) {
            $db->requireExec($statement);
        }
    }

    public static function upgradeHookHandlers(Database $db): void
    {
        $columns = array_column($db->select('SHOW COLUMNS FROM api_hooks'), 'Field');
        foreach (array('HANDLER_TYPE' => "varchar(16) NOT NULL DEFAULT 'module'", 'SCRIPT_ID' => 'int unsigned DEFAULT NULL', 'CODE' => 'text DEFAULT NULL') as $name => $definition) {
            if (!in_array($name, $columns, true)) $db->requireExec('ALTER TABLE api_hooks ADD COLUMN ' . $name . ' ' . $definition);
        }
    }
}

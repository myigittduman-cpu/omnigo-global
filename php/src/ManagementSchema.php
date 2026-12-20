<?php
declare(strict_types=1);
namespace Omnigo;

final class ManagementSchema
{
    // Additive migration: existing accounts and commercial records are untouched.
    public static function install(Database $db): void
    {
        $text = $db->mysql() ? 'MEDIUMTEXT' : 'TEXT';
        foreach ([
            "CREATE TABLE IF NOT EXISTS company_profiles (company_id INT PRIMARY KEY, payload $text NOT NULL, logo $text, version INT NOT NULL DEFAULT 1)",
            'CREATE TABLE IF NOT EXISTS account_controls (user_id INT PRIMARY KEY, active INT NOT NULL DEFAULT 1)',
            'CREATE TABLE IF NOT EXISTS password_resets (token_hash VARCHAR(64) PRIMARY KEY, user_id INT NOT NULL, expires BIGINT NOT NULL)',
            "CREATE TABLE IF NOT EXISTS mail_outbox (id VARCHAR(64) PRIMARY KEY, user_id INT NOT NULL, payload $text, state VARCHAR(20) NOT NULL, attempts INT NOT NULL DEFAULT 0, next_run BIGINT NOT NULL, lease_until BIGINT NOT NULL DEFAULT 0, lease_token VARCHAR(64), created VARCHAR(35) NOT NULL)",
        ] as $sql) $db->run($sql.($db->mysql() ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4' : ''));
        if($db->mysql())self::expandProfile($db);
    }

    /** Preserve the existing charset and collation while allowing large SKU alias maps. */
    private static function expandProfile(Database $db):void
    {
        $column=$db->one("SELECT DATA_TYPE AS kind,CHARACTER_SET_NAME AS encoding,COLLATION_NAME AS ordering,
            IS_NULLABLE AS nullable,COLUMN_DEFAULT AS preset,EXTRA AS extra FROM INFORMATION_SCHEMA.COLUMNS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='company_profiles' AND COLUMN_NAME='payload'");
        if(!$column||$column['kind']!=='text')return;
        if($column['nullable']!=='NO'||$column['preset']!==null||$column['extra']!==''
            ||!preg_match('/^[a-z0-9_]+$/iD',$column['encoding'])||!preg_match('/^[a-z0-9_]+$/iD',$column['ordering']))
            throw new \RuntimeException('Firma profili sütunu standart yapıda değil.');
        $db->run("ALTER TABLE company_profiles MODIFY COLUMN payload MEDIUMTEXT CHARACTER SET {$column['encoding']} COLLATE {$column['ordering']} NOT NULL");
    }
}

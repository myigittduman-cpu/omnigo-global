<?php
declare(strict_types=1);
namespace Omnigo;

final class WebsiteSchema
{
    public const TABLES=['website_projects','website_media','website_orders'];
    public const SESSIONS='website_sessions';
    public static function ready(Database $db):bool{return IntegrationImportSchema::tableAvailable($db,'website_projects','project_key')&&IntegrationImportSchema::tableAvailable($db,'website_media','asset_key');}
    public static function ordersReady(Database $db):bool{return IntegrationImportSchema::tableAvailable($db,'website_orders','order_key');}
    public static function sessionsReady(Database $db):bool{return IntegrationImportSchema::tableAvailable($db,'website_sessions','token');}
    public static function installOrders(Database $db):void
    {
        $text=$db->mysql()?'MEDIUMTEXT':'TEXT';
        $suffix=$db->mysql()?' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4':'';
        $db->run("CREATE TABLE IF NOT EXISTS website_orders (project_key CHAR(32) NOT NULL,order_key CHAR(24) NOT NULL,request_id CHAR(32) NOT NULL,request_hash CHAR(64) NOT NULL,method VARCHAR(20) NOT NULL,status VARCHAR(32) NOT NULL,total_cents BIGINT NOT NULL,payload $text NOT NULL,created VARCHAR(35) NOT NULL,updated VARCHAR(35) NOT NULL,PRIMARY KEY(project_key,order_key),UNIQUE(project_key,request_id),FOREIGN KEY(project_key) REFERENCES website_projects(project_key))".$suffix);
    }
    public static function install(Database $db):void
    {
        $text=$db->mysql()?'MEDIUMTEXT':'TEXT';$suffix=$db->mysql()?' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4':'';
        $db->run("CREATE TABLE IF NOT EXISTS website_projects (project_key CHAR(32) PRIMARY KEY,company_id INT NOT NULL,payload $text NOT NULL,version INT NOT NULL DEFAULT 1,published_payload $text NULL,published_version INT NULL,domain VARCHAR(253) NULL,domain_token CHAR(48) NOT NULL,created VARCHAR(35) NOT NULL,updated VARCHAR(35) NOT NULL,UNIQUE(domain),FOREIGN KEY(company_id) REFERENCES companies(id))".$suffix);
        $db->run("CREATE TABLE IF NOT EXISTS website_media (project_key CHAR(32) NOT NULL,asset_key CHAR(64) NOT NULL,payload $text NOT NULL,created VARCHAR(35) NOT NULL,PRIMARY KEY(project_key,asset_key),FOREIGN KEY(project_key) REFERENCES website_projects(project_key))".$suffix);
        self::installOrders($db);
        $db->run("CREATE TABLE IF NOT EXISTS website_sessions (token CHAR(64) PRIMARY KEY,user_id INT NOT NULL,csrf CHAR(64) NOT NULL,expires BIGINT NOT NULL,FOREIGN KEY(user_id) REFERENCES users(id))".$suffix);
    }
}

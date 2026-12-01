<?php
declare(strict_types=1);
namespace Omnigo;

/** Yeni pilot tabloları yalnız yetkili kurulumda oluşturulur. */
final class StorefrontSchema
{
    public const TABLES=['storefront_sites','storefront_test_orders','storefront_media'];
    public static function ready(Database $db):bool
    {
        return IntegrationImportSchema::tableAvailable($db,'storefront_sites','company_id')
            &&IntegrationImportSchema::tableAvailable($db,'storefront_test_orders','request_id')
            &&IntegrationImportSchema::tableAvailable($db,'storefront_media','asset_key');
    }
    public static function install(Database $db):void
    {
        $text=$db->mysql()?'MEDIUMTEXT':'TEXT';$suffix=$db->mysql()?' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4':'';
        $id=$db->mysql()?'BIGINT AUTO_INCREMENT PRIMARY KEY':'INTEGER PRIMARY KEY AUTOINCREMENT';
        $db->run("CREATE TABLE IF NOT EXISTS storefront_sites (company_id INT PRIMARY KEY,payload $text NOT NULL,version BIGINT NOT NULL DEFAULT 1,updated VARCHAR(35) NOT NULL,FOREIGN KEY(company_id) REFERENCES companies(id))".$suffix);
        $db->run("CREATE TABLE IF NOT EXISTS storefront_test_orders (id $id,company_id INT NOT NULL,request_id CHAR(32) NOT NULL,request_hash CHAR(64) NOT NULL,payload $text NOT NULL,created VARCHAR(35) NOT NULL,UNIQUE(company_id,request_id),FOREIGN KEY(company_id) REFERENCES companies(id))".$suffix);
        $db->run("CREATE TABLE IF NOT EXISTS storefront_media (company_id INT NOT NULL,asset_key CHAR(64) NOT NULL,payload $text NOT NULL,created VARCHAR(35) NOT NULL,PRIMARY KEY(company_id,asset_key),FOREIGN KEY(company_id) REFERENCES companies(id))".$suffix);
    }
}

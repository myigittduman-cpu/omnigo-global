<?php
declare(strict_types=1);
namespace Omnigo;

final class DeliveryTrackingSchema
{
    public const TABLE = 'delivery_tracking_codes';

    public static function install(Database $db): void
    {
        $tail=$db->mysql()?' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4':'';
        $db->run('CREATE TABLE IF NOT EXISTS '.self::TABLE.' (
            code CHAR(8) PRIMARY KEY, company_id INT NOT NULL, document_key CHAR(64) NOT NULL,
            order_ids TEXT NOT NULL, created VARCHAR(35) NOT NULL,
            UNIQUE(company_id,document_key), FOREIGN KEY(company_id) REFERENCES companies(id)
        )'.$tail);
    }
}

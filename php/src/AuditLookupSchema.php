<?php
declare(strict_types=1);
namespace Omnigo;

/** Bounded audit reads for catalog history and shipment notifications. */
final class AuditLookupSchema
{
    public static function install(Database $db): void
    {
        if(!$db->mysql()){
            $db->run('CREATE INDEX IF NOT EXISTS audit_company_action_id ON audit(company_id,action,id)');
            return;
        }
        $exists=$db->one("SELECT 1 FROM information_schema.STATISTICS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='audit' AND INDEX_NAME='audit_company_action_id'");
        if(!$exists)$db->run('ALTER TABLE audit ADD INDEX audit_company_action_id(company_id,action,id), ALGORITHM=INPLACE, LOCK=NONE');
    }
}

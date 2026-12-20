<?php
declare(strict_types=1);
namespace Omnigo;

/** Read only the store's job checkpoints, never scan products or orders on a heartbeat. */
final class InventoryWorkspaceRevision
{
    public static function read(Database $db, int $company): ?string
    {
        try {
            $rows = $db->all("SELECT 'stock' AS kind, '' AS provider, last_success AS checkpoint, cursor_id AS progress FROM inventory_jobs WHERE company_id=?
                UNION ALL SELECT 'catalog', provider, last_success, page_no FROM inventory_catalog_jobs WHERE company_id=?
                UNION ALL SELECT 'metadata', provider, last_success, page_no FROM inventory_metadata_jobs WHERE company_id=?
                UNION ALL SELECT 'identity', '', version, 0 FROM company_profiles WHERE company_id=?
                ORDER BY kind, provider", [$company, $company, $company, $company]);
            return hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR));
        } catch (\PDOException $error) {
            // Older installations without the inventory module still have the audit revision.
            if (($db->mysql() && (int)($error->errorInfo[1] ?? 0) === 1146)
                || (!$db->mysql() && str_contains($error->getMessage(), 'no such table'))) return null;
            throw $error;
        }
    }
}

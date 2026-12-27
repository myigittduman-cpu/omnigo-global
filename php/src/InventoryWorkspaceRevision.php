<?php
declare(strict_types=1);
namespace Omnigo;

/** Read only the store's job checkpoints, never scan products or orders on a heartbeat. */
final class InventoryWorkspaceRevision
{
    /** Check persisted transfer state only. Leases, retries and poll schedules are not data changes. */
    public static function transfers(Database $db, int $company): ?string
    {
        $kinds = [];
        foreach (MarketplaceCatalog::IMPORT_LABELS as $provider => $_) {
            $kinds[] = 'sync_'.$provider;
            $kinds[] = 'sync_'.$provider.'_questions';
        }
        $keys = [KoctasQuestionAdapter::stateKey($company)];
        foreach (DirectMarketplaceTransfers::LABELS as $provider => $_) {
            foreach (DirectMarketplaceTransfers::allJobs($provider) as $type => $_label) {
                $keys[] = DirectMarketplaceSyncAdapter::stateKey($company, $provider, $type);
            }
        }
        $kindSlots = implode(',', array_fill(0, count($kinds), '?'));
        $keySlots = implode(',', array_fill(0, count($keys), '?'));
        // Separate optional modules so an older schema cannot suppress other checkpoints.
        $queries = [
            'sync' => ["SELECT id,kind,version FROM records WHERE company_id=? AND kind IN ($kindSlots) ORDER BY id", [$company,...$kinds]],
            'direct' => ["SELECT preference_key,version FROM application_preferences WHERE preference_key IN ($keySlots) ORDER BY preference_key", $keys],
            'finance' => ['SELECT provider,version FROM finance_sync WHERE company_id=? ORDER BY provider', [$company]],
            'tables' => ['SELECT table_key,source_key,through_at FROM table_sync_checkpoints WHERE company_id=? ORDER BY table_key,source_key', [$company]],
            'imports' => ["SELECT run_id,finished_at FROM integration_import_runs WHERE company_id=? AND state='complete' ORDER BY run_id", [$company]],
            'jobs' => ['SELECT id,CASE WHEN error IS NULL THEN 0 ELSE 1 END AS has_error FROM jobs WHERE company_id=? ORDER BY id', [$company]],
        ];
        $state = [];
        foreach ($queries as $source => [$sql, $args]) {
            try {
                $state[$source] = $db->all($sql, $args);
            } catch (\PDOException $error) {
                if (($db->mysql() && (int)($error->errorInfo[1] ?? 0) === 1146)
                    || (!$db->mysql() && str_contains($error->getMessage(), 'no such table'))) continue;
                throw $error;
            }
        }
        return $state ? hash('sha256', json_encode([$company,$state], JSON_THROW_ON_ERROR)) : null;
    }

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

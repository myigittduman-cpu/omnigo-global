<?php
declare(strict_types=1);
namespace Omnigo;

/** Stock visibility is derived from current snapshots, without any restock approval state. */
final class InventoryProductFilter
{
    public static function name(string $filter): string
    {
        return in_array($filter,['stocked','depleted','all','removed','legacy','catalog-removed'],true)?$filter:'stocked';
    }

    public static function where(int $company, string $filter, string $mode,array $cutoffs=[]): array
    {
        $filter=self::name($filter);
        $removed='EXISTS (SELECT 1 FROM inventory_removed_products r WHERE r.company_id=p.company_id AND r.product_key=p.product_key)';
        $where=$filter==='removed'?$removed:'NOT '.$removed;
        if ($filter==='depleted') {[$depleted,$params]=InventoryHorozFilter::depleted($company,$mode,$cutoffs);return [$where.' AND '.$depleted,$params];}
        if ($filter!=='stocked') return [$where,[]];
        if ($mode==='store') return [$where.' AND p.quantity>0',[]];
        if ($mode==='horoz') {[$stocked,$params]=InventoryHorozFilter::stocked($company,$cutoffs);return [$where.' AND '.$stocked,$params];}

        [$presence,$seen]=InventoryMarketplaceFilter::presentWhere($cutoffs,'l');
        $case='CASE s.provider'; $params=[$company,...$seen,$company];
        foreach (InventoryCatalogPage::LABELS as $provider=>$label) {
            $case.=' WHEN ? THEN ?'; array_push($params,$label,$provider);
        }
        $case.=' END';
        // Filter before pagination. The selected reference must have a fresh,
        // positive, sale-open source; disagreement elsewhere does not hide it.
        $stocked="p.product_key IN (SELECT s.product_key FROM (
            SELECT product_key,provider,source_quantity,observed_at,evidence FROM inventory_listings l
              WHERE company_id=? AND remote_id NOT LIKE 'order-sku:%' $presence
            ) s LEFT JOIN inventory_catalog_jobs j ON j.company_id=? AND j.provider=$case
            GROUP BY s.product_key HAVING SUM(CASE WHEN s.source_quantity>0
              AND JSON_EXTRACT(s.evidence,'$.saleActive')=1 AND s.observed_at>=?
              AND j.last_success>=? AND COALESCE(j.error,'')='' THEN 1 ELSE 0 END)>0)";
        $cutoff=gmdate('c',time()-1800); array_push($params,$cutoff,$cutoff);
        // A separate manual-only product can be stocked without a marketplace listing.
        // Manual stock must not make a sale-closed marketplace product appear active.
        if ($mode==='both') $stocked='('.$stocked." OR (p.quantity>0
            AND NOT EXISTS (SELECT 1 FROM inventory_listings l WHERE l.company_id=p.company_id AND l.product_key=p.product_key AND l.remote_id NOT LIKE 'order-sku:%')))";
        return [$where.' AND '.$stocked,$params];
    }
}

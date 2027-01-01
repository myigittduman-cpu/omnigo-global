<?php
declare(strict_types=1);
namespace Omnigo;

/** Bounded, non-financial health evidence for the background monitor. */
final class TransferSnapshot
{
    private const LIMIT = 200;
    private const JOB_LIMIT = 32000;
    private const STATES = [
        'inactive','not_configured','ready','running','missing_queue','waiting','probe','retry','error',
        'stale','no_records','manual','partial','unsupported','disabled','blocked','failed','pending',
        'no_listing','stock_only','price_only','price_closed','uncertain','checking','succeeded','queued',
        'not_supported','unavailable','unverified','complete','catalog_running','external','delayed','seller_panel','unused','updating',
    ];

    public static function collect(Database $db): array
    {
        $ownsTransaction = $db->mysql() && !$db->pdo->inTransaction();
        if ($ownsTransaction) $db->run('START TRANSACTION READ ONLY');
        try {
            return self::read($db);
        } finally {
            if ($ownsTransaction && $db->pdo->inTransaction()) $db->pdo->rollBack();
        }
    }

    private static function read(Database $db): array
    {
        $now = time();
        $complete = true;
        $stores = [];
        foreach (PortalCompanies::all($db,limit:self::LIMIT+1) as $row) {
            if (count($stores) === self::LIMIT) { $complete = false; break; }
            $stores[(int)$row['id']] = [
                'channels'=>[], 'queueErrors'=>[], 'skippedLegacy'=>0, 'skippedCatalogReads'=>0, 'unconfigured'=>0, 'inactive'=>0,
            ];
        }
        // Both flags are required to suppress reconciliation side effects and grace updates.
        $health = new ConnectionHealth($db);
        $collect = new \ReflectionMethod($health, 'collect');
        $providers = array_flip(MarketplaceCatalog::LABELS);
        $page = 0;
        do {
            $batch = $collect->invoke($health, ['role'=>'system'], $page++, null, true, true);
            foreach ($batch['items'] as $item) {
                $id = (int)$item['companyId'];
                if (!isset($stores[$id])) { $complete = false; continue; }
                if (empty($item['active'])) { ++$stores[$id]['inactive']; continue; }
                if (($item['configured'] ?? true) === false || ($item['status'] ?? null) === 'not_configured') {
                    ++$stores[$id]['unconfigured'];
                    continue;
                }
                $key = $providers[$item['channel']] ?? $item['provider'] ?? '';
                if (!isset(MarketplaceCatalog::LABELS[$key]) || isset($stores[$id]['channels'][$key])) {
                    $complete = false;
                    continue;
                }
                $catalog = $item['catalogRead'] ?? [];
                $services = $item['services'] ?? [];
                $channel = ['orders'=>self::service($item)];
                foreach (['catalog','questions','requests','payouts'] as $type) {
                    $service = $services[$type] ?? $item['transfers'][$type] ?? [];
                    if ($type === 'catalog') $service['lastSuccessAt'] ??= $catalog['last_success'] ?? null;
                    $channel[$type] = self::service($service);
                    if ($key==='idefix' && $type==='payouts' && isset($service['panelLastSuccessAt'])) {
                        $channel[$type]['panelLastSuccessAt']=self::service(['lastSuccessAt'=>$service['panelLastSuccessAt']])['lastSuccessAt'];
                    }
                }
                $channel['catalogFailure'] = !empty($catalog['error'])
                    || in_array($channel['catalog']['status'], ['failed','error','retry','blocked'], true);
                $channel['mer2'] = $key === 'pazarama' && self::mer2($services['payouts']['message'] ?? null);
                $channel['updates'] = isset($item['updateResult']) ? self::status($item['updateResult']) : null;
                $stores[$id]['channels'][$key] = $channel;
            }
        } while ($batch['hasMore'] && $page < self::LIMIT / 20);
        if ($batch['hasMore']) $complete = false;

        $scope = PortalCompanies::related($db,'company_id');
        $query = "SELECT company_id,provider,state,attempts,error,next_run FROM jobs
            WHERE $scope AND (state IN ('failed','blocked') OR (state='pending' AND (next_run<? OR attempts>0 OR COALESCE(error,'')<>''))
            OR (state='running' AND (lease_until IS NULL OR lease_until<?)) OR provider LIKE '% Hakediş')
            ORDER BY company_id,id LIMIT ".(self::JOB_LIMIT + 1);
        $rows = $db->all($query, [$now - 120, $now]);
        $finance = new MarketplaceServiceHealth($db);
        $emptyPeriods = [];
        $jobServices = self::jobServices();
        foreach ($rows as $index=>$row) {
            $id = (int)$row['company_id'];
            if ($index === self::JOB_LIMIT || !isset($stores[$id])) { $complete = false; break; }
            $name = (string)$row['provider'];
            if (PaymentPolicy::automaticJob($name)) { ++$stores[$id]['skippedLegacy']; continue; }
            if (self::protectedCatalogRead($db,$id,$name)) { ++$stores[$id]['skippedCatalogReads']; continue; }
            // A scheduled empty-period probe is not a failed transfer. Recheck current sales evidence.
            if (in_array($name, [PazaramaCommissionAdapter::JOB, UpcomingPayoutAdapter::JOBS['pazarama']], true)
                && $row['state'] === 'pending' && (int)$row['attempts'] === 0
                && $row['error'] === PazaramaFinanceFailure::NO_CONTENT && (int)$row['next_run'] >= $now - 120
                && ($emptyPeriods[$id] ??= $finance->emptyPazaramaPeriod($id))) continue;
            $key = $jobServices[$name]['provider'] ?? self::jobProvider($name);
            $mer2 = $key === 'pazarama' && self::mer2($row['error']);
            if ($mer2 && isset($stores[$id]['channels'][$key])) $stores[$id]['channels'][$key]['mer2'] = true;
            if (count($stores[$id]['queueErrors']) >= 160) { $complete = false; continue; }
            $stores[$id]['queueErrors'][] = [
                ...($jobServices[$name] ?? ['provider'=>$key]),
                'state'=>self::status($row['state']),'attempts'=>(int)$row['attempts'],'mer2'=>$mer2,
            ];
        }
        return ['capturedAt'=>gmdate('c',$now),'complete'=>$complete,'stores'=>$stores];
    }

    /** Mirror the warehouse guard in CustomerSetupSelection without suppressing a provider's other jobs. */
    public static function protectedCatalogRead(Database $db, int $company, string $job): bool
    {
        static $catalogReads = null;
        if ($catalogReads === null) {
            $catalogReads = [];
            foreach (array_keys(DirectMarketplaceTransfers::LABELS) as $provider) {
                foreach (DirectMarketplaceTransfers::allJobs($provider) as $type=>$name) {
                    if (in_array($type,['stock','workspaceCatalog'],true)) $catalogReads[$name] = true;
                }
            }
        }
        return isset($catalogReads[$job]) && FiestaParasutCards::protectedStock($db,$company);
    }

    /** Only exact job names may share an alert with the matching service. */
    private static function jobServices(): array
    {
        $jobs = [];
        foreach (MarketplaceCatalog::IMPORT_LABELS as $provider=>$name) {
            $jobs[$name] = ['provider'=>$provider, 'service'=>'orders'];
            $questions = match ($provider) {
                'hepsiburada'=>HepsiburadaQuestionClient::JOB,
                'pttavm'=>PttavmQuestionClient::JOB,
                'trendyol'=>TrendyolQuestionClient::JOB,
                'koctas'=>KoctasQuestionAdapter::JOB,
                default=>$name.' Sorular',
            };
            $jobs[$questions] = ['provider'=>$provider, 'service'=>'questions'];
        }
        $jobs[TrendyolClaimAdapter::JOB] = ['provider'=>'trendyol', 'service'=>'requests'];
        $jobs[TrendyolPaymentOrderSync::JOB] = ['provider'=>'trendyol', 'service'=>'payouts'];
        foreach ([UpcomingPayoutAdapter::JOBS, MarketplaceFinanceRead::JOBS] as $payouts) {
            foreach ($payouts as $provider=>$name) {
                $jobs[$name] = ['provider'=>$provider, 'service'=>'payouts'];
            }
        }
        foreach (DirectMarketplaceTransfers::LABELS as $provider=>$_) {
            foreach (DirectMarketplaceTransfers::allJobs($provider) as $type=>$name) {
                $service = match ($type) {
                    'orders'=>'orders', 'stock'=>'catalog',
                    'requests','amazonReturns','amazonFbaReturns'=>'requests',
                    'productQuestions','orderQuestions'=>'questions',
                    'finance'=>'payouts',
                    default=>null,
                };
                if ($service !== null) $jobs[$name] = compact('provider','service');
            }
        }
        return $jobs;
    }

    private static function jobProvider(string $name): string
    {
        if ($name === PazaramaCommissionAdapter::JOB) return 'pazarama';
        foreach (MarketplaceCatalog::LABELS as $slug=>$label) {
            if ($name === $label || str_starts_with($name, $label.' ') || $name === 'Yaklaşan: '.$label) return $slug;
        }
        return 'unknown';
    }

    private static function mer2(mixed $message): bool
    {
        return is_string($message) && preg_match('/\bMER-2\b/', $message) === 1;
    }

    private static function status(mixed $value): string
    {
        return in_array($value, self::STATES, true) ? $value : 'unknown';
    }

    private static function service(array $item): array
    {
        $at = $item['lastSuccessAt'] ?? null;
        $time = is_numeric($at) ? (int)$at : (is_string($at) ? strtotime($at) : false);
        return ['status'=>self::status($item['status'] ?? null), 'lastSuccessAt'=>$time > 0 ? gmdate('c',$time) : null];
    }
}

<?php
declare(strict_types=1);
namespace Omnigo;

/** Each queue lease reads one closed-date window and never creates payout records. */
final class PazaramaCommissionAdapter implements ScheduledReadAdapter
{
    public const JOB = 'Komisyon: Pazarama';
    private int $delay = 60;

    public function __construct(
        private Database $db,
        private IntegrationVault $vault,
        private ?FinanceClient $finance = null,
        private ?PazaramaAuthClient $auth = null,
    ) {}

    public function nextDelay(): int { return $this->delay; }

    public static function schedule(Database $db, IntegrationVault $vault, SyncQueue $queue): void
    {
        if (!PazaramaCommissionStore::available($db)) return;
        self::resumeAfterFirstOrder($db);
        $candidates = $db->all("SELECT r.company_id FROM records r
            LEFT JOIN jobs j ON j.company_id=r.company_id AND j.provider=?
            WHERE r.kind='integration_pazarama' AND j.id IS NULL ORDER BY r.company_id", [self::JOB]);
        foreach ($candidates as $row) {
            $company = (int)$row['company_id'];
            try {
                if (!empty($vault->get($company, 'pazarama')['enabled'])) $queue->enqueue($company, self::JOB);
            } catch (\Throwable $error) {
                error_log('Omnigo komisyon bağlantısı: '.get_class($error));
            }
        }
    }

    /** Wake only independently verified idle probes. Never clear a diagnostic before a successful read. */
    public static function resumeAfterFirstOrder(Database $db): void
    {
        if (!RecentOrderSchema::available($db)) return;
        // A reconciled order can precede the live order stream.
        $financialOrders = IntegrationImportSchema::tableAvailable($db,'profitability_orders','ordered_at')
            ? " OR EXISTS (SELECT 1 FROM profitability_orders f WHERE f.company_id=jobs.company_id AND f.provider='pazarama')"
            : '';
        $now = time();
        $db->run("UPDATE jobs SET next_run=?,error=?
            WHERE provider IN (?,?) AND state='pending' AND attempts=0 AND error=?
              AND lease_token IS NULL AND lease_until IS NULL AND next_run>?
              AND (EXISTS (SELECT 1 FROM recent_orders o WHERE o.company_id=jobs.company_id AND o.provider='pazarama')
                OR EXISTS (SELECT 1 FROM records r WHERE r.company_id=jobs.company_id AND r.kind='order_pazarama')$financialOrders)",
            [$now,PazaramaFinanceFailure::MESSAGE,self::JOB,UpcomingPayoutAdapter::JOBS['pazarama'],PazaramaFinanceFailure::NO_CONTENT,$now]);
    }

    public function syncReadOnly(int $companyId, int $deadline): void
    {
        $this->delay = 60;
        $identity = new PazaramaCommissionStore($this->db);
        $sourceVersion = $identity->sourceVersion($companyId);
        $connection = $this->vault->get($companyId, 'pazarama');
        if (!$sourceVersion || empty($connection['enabled'])) throw new SyncFailure(403);
        $store = new FinanceStore($this->db);
        $before = $store->state($companyId, PazaramaCommissionStore::PROVIDER);
        $state = json_decode($before['payload'] ?? '{}', true, 32, JSON_THROW_ON_ERROR);
        $scan = $state['scan'] ?? [];
        $today = new \DateTimeImmutable('today', new \DateTimeZone('Europe/Istanbul'));
        $start = $today->modify('-90 days')->format('Y-m-d');
        $end = $today->modify('-1 day')->format('Y-m-d');
        // Restart older partial scans so that every published day has component evidence.
        if (($scan['sourceVersion'] ?? null) !== $sourceVersion || ($scan['from'] ?? null) !== $start || isset($state['retryWindow'])
            || !isset($scan['checks'],$scan['refundEvents'],$scan['totals'])
            || !is_array($scan['components'] ?? null) || array_keys($scan['components']) !== array_keys($scan['days'] ?? [])) {
            $anchor = PazaramaDateWindow::financeStart($state['retryWindow'] ?? [], $sourceVersion, $start, $end, 30);
            $scan = ['sourceVersion'=>$sourceVersion,'from'=>$start,'to'=>$end,'window'=>$anchor,'anchor'=>$anchor,
                'days'=>[],'components'=>[],'checks'=>[],'refundEvents'=>[],'totals'=>[],'unreconciled'=>[]];
        }
        $from = $scan['window'];
        $to = min((new \DateTimeImmutable($from))->modify('+29 days')->format('Y-m-d'), $scan['to']);
        $credentials = PazaramaCredentials::fromArray($connection);
        $token = ($this->auth ?? new PazaramaAuthClient())->authenticate($credentials, $deadline)['accessToken'];
        PazaramaSellerIdentity::verify($token, $credentials->sellerId);
        $next = PazaramaDateWindow::financeNext($start, $end, $to);
        try {
            $window = ($this->finance ?? new FinanceClient())->pazaramaCommission($token, $from, $to, $deadline);
        } catch (PazaramaFinanceFailure $error) {
            if ($error->noContent) {
                $state['retryWindow'] = ['connection'=>$sourceVersion,'first'=>$start,'window'=>$next];
                $this->save($companyId, $sourceVersion, $before, $state, $store, $identity);
            }
            throw $error;
        }
        unset($state['retryWindow']);
        $scan['days'] += $window['days'];
        $scan['components'] += $window['components'];
        $scan['checks'] += $window['checks'];
        $scan['totals'][] = ['from'=>$from,'to'=>$to,'matched'=>$window['totals']];
        foreach ($window['refundEvents'] as $key=>$events) {
            $scan['refundEvents'][$key] = array_merge($scan['refundEvents'][$key]??[], $events);
        }
        $scan['unreconciled'] ??= [];
        if (!$window['reconciled']) $scan['unreconciled'][] = ['from'=>$from,'to'=>$to];
        if ($next === ($scan['anchor'] ?? $start)) {
            unset($state['scan'], $scan['window'], $scan['anchor']);
            ksort($scan['days']);
            ksort($scan['components']);
            $state['published'] = [...$scan, 'updatedAt'=>gmdate('c')];
            $this->delay = 21600;
        } else {
            $scan['window'] = $next;
            $state['scan'] = $scan;
        }
        $this->save($companyId, $sourceVersion, $before, $state, $store, $identity);
    }

    private function save(int $companyId, string $sourceVersion, ?array $before, array $state, FinanceStore $store, PazaramaCommissionStore $identity): void
    {
        $this->db->transaction(function () use ($companyId, $sourceVersion, $before, $state, $store, $identity): void {
            $this->db->one('SELECT id FROM companies WHERE id=?'.$this->db->lock(), [$companyId]);
            $current = $store->state($companyId, PazaramaCommissionStore::PROVIDER);
            if (($before['version'] ?? 0) !== ($current['version'] ?? 0) || $sourceVersion !== $identity->sourceVersion($companyId)) {
                throw new SyncFailure(409);
            }
            $store->writeState($companyId, PazaramaCommissionStore::PROVIDER, $state, $current);
        });
    }
}

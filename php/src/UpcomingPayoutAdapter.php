<?php
declare(strict_types=1);
namespace Omnigo;

/** Advances one bounded page per lease and publishes only complete accounting reads. */
final class UpcomingPayoutAdapter implements ScheduledReadAdapter
{
    public const JOB = 'Yaklaşan: n11';
    public const PROVIDER = 'upcoming_n11';
    public const JOBS = [
        'n11' => self::JOB,
        'hepsiburada' => 'Yaklaşan: Hepsiburada',
        'pazarama' => 'Yaklaşan: Pazarama',
    ];
    public const REFRESH_INTERVAL = 1800;
    private const HB_MOVEMENT_TYPES = [
        'Payment','Refund','TotalPayment','Stoppage','StoppageRefund','ShipmentCostSharingExpense',
        'PaymentServiceCostReflectionRefund','CampaignDiscountRefund','Commission','CampaignDiscount',
        'PaymentServiceCostReflection','ProcessingFeeExpense',
    ];
    private int $delay = 60;

    public function __construct(
        private Database $db,
        private IntegrationVault $vault,
        private ?N11FinanceClient $reader = null,
        private string $provider = 'n11',
        private ?FinanceClient $finance = null,
        private ?PazaramaAuthClient $pazaramaAuth = null,
    ) {
        if (!isset(self::JOBS[$provider])) throw new \InvalidArgumentException('Hakediş kaynağı geçersiz.');
    }

    public function nextDelay(): int { return $this->delay; }

    public static function run(Database $db, IntegrationVault $vault, int $deadline): void
    {
        if (!PazaramaCommissionStore::available($db)) return;
        $adapters = [];
        foreach (self::JOBS as $provider => $job) {
            $adapters[$job] = new self($db,$vault,provider:$provider);
        }
        $queue = new SyncQueue($db,$adapters);
        self::schedule($db,$vault,$queue);
        $jobs = array_keys($adapters);
        while (time()+3 < $deadline && $queue->runOne(null,$jobs,$deadline)) {}
    }

    public static function schedule(Database $db, IntegrationVault $vault, SyncQueue $queue): void
    {
        foreach (self::JOBS as $provider => $job) {
            $candidates = $db->all('SELECT DISTINCT r.company_id FROM records r
                LEFT JOIN jobs j ON j.company_id=r.company_id AND j.provider=?
                WHERE r.kind=? AND j.id IS NULL',[$job,'integration_'.$provider]);
            foreach ($candidates as $row) {
                $company = (int)$row['company_id'];
                try {
                    if (!empty($vault->get($company,$provider)['enabled'])) $queue->enqueue($company,$job);
                } catch (\Throwable $error) {
                    error_log('Omnigo hakediş bağlantısı '.$provider.': '.get_class($error));
                }
            }
        }
    }

    public function syncReadOnly(int $companyId, int $deadline): void
    {
        $this->delay = 60;
        $store = new UpcomingPayoutStore($this->db);
        $pilot = $companyId === $store->pilot();
        $groupByTuesday = $this->provider === 'hepsiburada';
        $connection = $store->connection($companyId,$this->provider);
        $settings = $this->vault->get($companyId,$this->provider);
        if (!$connection || empty($settings['enabled'])) throw new SyncFailure(403);
        $today = new \DateTimeImmutable('today',new \DateTimeZone('Europe/Istanbul'));
        $start = $today->format('Y-m-d');
        [$first,$last] = $this->range($today,$groupByTuesday);
        $limit = $last->format('Y-m-d');
        $finance = new FinanceStore($this->db);
        $before = $finance->state($companyId,self::stateKey($this->provider));
        $payload = json_decode($before['payload'] ?? '{}',true,64,JSON_THROW_ON_ERROR);
        $scan = $payload['scan'] ?? [];
        if ($groupByTuesday && !$scan && !empty($payload['historyScan'])
            && ($payload['published']['connection'] ?? null) === $connection
            && ($payload['published']['transactionTotals']['from'] ?? null) === $first->format('Y-m-d')
            && $payload['published']['checkedAt'] + self::REFRESH_INTERVAL > time()) {
            $this->historyPage($payload,$settings,$deadline);
            $this->save($store,$finance,$companyId,$before,$connection,$payload);
            return;
        }
        $pazarama = $this->provider === 'pazarama';
        $windowDays = $pazarama ? 14 : 30;
        if (($scan['connection'] ?? null) !== $connection || ($scan['today'] ?? '') !== $start
            || ($groupByTuesday && empty($scan['weekly']))
            || ($pazarama && isset($payload['retryWindow']))
            || time()-(int)($scan['startedAt'] ?? 0) >= self::REFRESH_INTERVAL) {
            $scan = ['weekly'=>$groupByTuesday, 'connection'=>$connection, 'today'=>$start, 'window'=>$first->format('Y-m-d'),
                'cursor'=>0, 'count'=>null, 'seen'=>[], 'days'=>[],'startedAt'=>time()];
            // Only scans started with component amounts can publish a complete breakdown.
            if ($this->provider === 'n11') $scan['settlements'] = [];
            if ($this->provider === 'hepsiburada') $scan['transactions'] = ['seen'=>[],'days'=>[],'skipped'=>0];
            if ($pazarama) {
                $scan['anchor'] = $scan['window'] = PazaramaDateWindow::financeStart(
                    $payload['retryWindow'] ?? [], $connection, $start, $limit, $windowDays);
            }
        }
        $from = $scan['window'];
        $through = min($limit,(new \DateTimeImmutable($from))->modify('+'.($windowDays-1).' days')->format('Y-m-d'));
        $following = $pazarama ? PazaramaDateWindow::financeNext($start, $limit, $through) : null;
        try {
            $page = $this->page($settings,$from,$through,$scan['cursor'],$deadline);
            $this->collect($scan,$page,$start,$limit,$groupByTuesday);
            if ($this->provider === 'hepsiburada' && isset($scan['transactions'])) {
                if (isset($page['movements'])) self::collectMovements($scan['transactions'],$page['movements'],$from,$through);
                else unset($scan['transactions']);
            }
        } catch (SyncFailure $error) {
            if ($pazarama && $error instanceof PazaramaFinanceFailure && $error->noContent) {
                // Retry a different interval first, but never treat an empty gateway error as a completed page.
                $payload['retryWindow'] = ['connection'=>$connection,'first'=>$start,'window'=>$following];
                $this->save($store,$finance,$companyId,$before,$connection,$payload);
            }
            // Changed pagination must restart from the first page, never merge two snapshots.
            if ($error->httpStatus === 409) {
                unset($payload['scan']);
                $this->save($store,$finance,$companyId,$before,$connection,$payload);
            }
            throw $error;
        }
        $next = $page['cursor'];
        if ($pazarama) unset($payload['retryWindow']);
        $complete = $next === null && ($pazarama ? $following === ($scan['anchor'] ?? $start) : $through === $limit);
        if ($complete) {
            if ($pazarama) ksort($scan['days']);
            unset($payload['scan']);
            $known=[...($payload['knownDates']??[]),...array_keys($payload['published']['days']??[]),...array_keys($scan['days'])];
            $payload['knownDates']=array_values(array_unique(array_filter($known,static fn(string $day):bool=>$day>=$start)));
            $payload['published'] = ['weekly'=>$groupByTuesday, 'connection'=>$connection, 'checkedAt'=>time(),
                'days'=>array_filter($scan['days'],static fn(int $amount): bool => $amount > 0)];
            if ($this->provider === 'n11' && isset($scan['settlements'])) {
                ksort($scan['settlements']);
                $payload['published']['settlementTotals'] = ['version'=>1,'from'=>$first->format('Y-m-d'),
                    'to'=>$limit,'days'=>$scan['settlements']];
            }
            if ($this->provider === 'hepsiburada' && isset($scan['transactions'])) {
                ksort($scan['transactions']['days']);
                $payload['published']['transactionTotals'] = ['version'=>1,'from'=>$first->format('Y-m-d'),
                    'to'=>$limit,'days'=>$scan['transactions']['days'],'skipped'=>$scan['transactions']['skipped']];
                $stop = $first->modify('-1 day')->format('Y-m-d');
                $startDay = $today->modify('first day of last month')->format('Y-m-d');
                foreach (['historyScan','history'] as $slot) {
                    $saved=$payload[$slot]??[];
                    if (($saved['connection']??null)!==$connection || ($saved['to']??null)!==$stop
                        || ($saved['from']??null)!==$startDay) unset($payload[$slot]);
                }
                if (($payload['history']['checkedAt']??0)+21600 < time()) {
                    $payload['historyScan'] ??= ['connection'=>$connection,'from'=>$startDay,'to'=>$stop,
                        'window'=>$startDay,'offset'=>0,'seen'=>[],'days'=>[],'skipped'=>0,'startedAt'=>time()];
                }
            }
            $this->delay = $groupByTuesday && isset($payload['historyScan']) ? 60 : self::REFRESH_INTERVAL;
        } else {
            if ($next === null) {
                $scan['window'] = $following ?? (new \DateTimeImmutable($through))->modify('+1 day')->format('Y-m-d');
                $scan['count'] = null;
            }
            $scan['cursor'] = $next ?? 0;
            $payload['scan'] = $scan;
        }
        $this->save($store,$finance,$companyId,$before,$connection,$payload);
        if ($complete && !$pilot && UpcomingPayoutReviewStore::available($this->db)) {
            (new UpcomingPayoutReviewService($this->db))->observe($companyId);
        }
    }

    public static function stateKey(string $provider): string
    {
        return 'upcoming_'.$provider;
    }

    /** Separate caller-owned progress for a new-dates-only check. */
    public function readNewDatePage(int $company,array $cursor,int $deadline): array
    {
        $store=new UpcomingPayoutStore($this->db);
        $connection=$store->connection($company,$this->provider);
        $settings=$this->vault->get($company,$this->provider);
        if(!$connection||empty($settings['enabled']))throw new SyncFailure(403);
        if(($cursor['connection']??$connection)!==$connection)throw new SyncFailure(409);
        $groupByTuesday=$this->provider==='hepsiburada';
        $today=new \DateTimeImmutable('today',new \DateTimeZone('Europe/Istanbul'));
        $date=$today->format('Y-m-d');
        [$first,$last]=$this->range($today,$groupByTuesday);
        $limit=$last->format('Y-m-d');
        if(($cursor['today']??null)!==$date||($groupByTuesday&&empty($cursor['weekly']))){
            $cursor=['weekly'=>$groupByTuesday,'connection'=>$connection,'today'=>$date,'window'=>$first->format('Y-m-d'),
                'page'=>0,'count'=>null,'seen'=>[],'days'=>[]];
        }
        $from=$cursor['window'];
        $windowDays=$this->provider==='pazarama'?14:30;
        $through=min($limit,(new \DateTimeImmutable($from))->modify('+'.($windowDays-1).' days')->format('Y-m-d'));
        $page=$this->page($settings,$from,$through,$cursor['page'],$deadline);
        $this->collect($cursor,$page,$date,$limit,$groupByTuesday);
        $next=$page['cursor'];
        if($next===null&&$through===$limit)return ['cursor'=>$cursor,'complete'=>true];
        if($next===null){
            $cursor['window']=(new \DateTimeImmutable($through))->modify('+1 day')->format('Y-m-d');
            $cursor['count']=null;
        }
        $cursor['page']=$next??0;
        return ['cursor'=>$cursor,'complete'=>false];
    }

    private function range(\DateTimeImmutable $today,bool $groupByTuesday): array
    {
        if ($this->provider === 'hepsiburada') {
            if (!$groupByTuesday) return [$today,$today->modify('+41 days')];
            $firstPayment = self::hepsiburadaPaymentDay($today);
            return [$firstPayment->modify('-6 days'),$firstPayment->modify('+5 weeks')];
        }
        if ($this->provider === 'pazarama') return [$today,$today->modify('+55 days')];
        return [$today->modify('first day of last month'),$today->modify('last day of +2 months')];
    }

    private function page(array $settings,string $from,string $through,int $cursor,int $deadline): array
    {
        if ($this->provider === 'hepsiburada') {
            return ($this->finance ?? new FinanceClient())->hepsiburada(
                HepsiburadaCredentials::fromArray($settings),$from,$through,$cursor,$deadline);
        }
        if ($this->provider === 'pazarama') {
            $credentials = PazaramaCredentials::fromArray($settings);
            $auth = ($this->pazaramaAuth ?? new PazaramaAuthClient())->authenticate($credentials,$deadline);
            PazaramaSellerIdentity::verify($auth['accessToken'],$credentials->sellerId);
            return ($this->finance ?? new FinanceClient())->pazaramaUpcoming($auth['accessToken'],$from,$through,$deadline);
        }
        return ($this->reader ?? new N11FinanceClient())->settlements(
            N11Credentials::fromArray($settings),$from,$through,$cursor,$deadline);
    }

    private static function hepsiburadaPaymentDay(\DateTimeImmutable $due): \DateTimeImmutable
    {
        // Group the signed Wednesday-to-Tuesday movements under Tuesday.
        $days = (9-(int)$due->format('N'))%7;
        return $due->modify('+'.$days.' days');
    }

    private function collect(array &$scan, array $page, string $today, string $limit, bool $groupByTuesday): void
    {
        $count = $page['count'] ?? null;
        if ($scan['count'] !== null && $scan['count'] !== $count) throw new SyncFailure(409);
        $scan['count'] = $count;
        foreach ($page['entries'] as $entry) {
            $key = $entry['key'];
            if (isset($scan['seen'][$key])) throw new SyncFailure(409);
            $scan['seen'][$key] = true;
            if ($this->provider === 'n11' && isset($scan['settlements'])) {
                // Settlement dates and remittance dates describe different events.
                $day = $entry['transactionDate'];
                $state = $entry['state'];
                $scan['settlements'][$day][$state] = N11SettlementPage::totals(
                    $scan['settlements'][$day][$state] ?? [], $entry);
            }
            if ($entry['state'] !== 'pending') continue;
            $day = $entry['expectedDate'];
            if ($day !== '' && $groupByTuesday) {
                $day = self::hepsiburadaPaymentDay(new \DateTimeImmutable($day))->format('Y-m-d');
            }
            if ($day === '' || $day < $today || $day > $limit) continue;
            $sum = ($scan['days'][$day] ?? 0) + $entry['netCents'];
            if (!is_int($sum)) throw new SyncFailure(422);
            $scan['days'][$day] = $sum;
        }
        if (count($scan['seen']) > 10000) throw new SyncFailure(422);
    }

    /** Use idle leases between forecasts. Never feed past entries back into the Tuesday calendar. */
    private function historyPage(array &$payload,array $settings,int $deadline):void
    {
        $scan=$payload['historyScan'];
        $remaining=max(60,$payload['published']['checkedAt']+self::REFRESH_INTERVAL-time());
        try {
            if ($scan['startedAt']+21600<time()) throw new SyncFailure(409);
            $from=$scan['window'];
            $to=min($scan['to'],(new \DateTimeImmutable($from))->modify('+29 days')->format('Y-m-d'));
            $page=$this->page($settings,$from,$to,$scan['offset'],$deadline);
            if (($scan['count']??$page['count'])!==$page['count']) throw new SyncFailure(409);
            self::collectMovements($scan,$page['movements'],$from,$to);
            if ($page['cursor']!==null) {
                $scan['offset']=$page['cursor'];
                $scan['count']=$page['count'];
            } elseif ($to<$scan['to']) {
                $scan['window']=(new \DateTimeImmutable($to))->modify('+1 day')->format('Y-m-d');
                $scan['offset']=0;
                unset($scan['count']);
            } else {
                $payload['history']=array_intersect_key($scan,array_flip(['connection','from','to','days','skipped']))+['checkedAt'=>time()];
                unset($payload['historyScan'],$payload['historyError']);
                $this->delay=$remaining;
                return;
            }
            $payload['historyScan']=$scan;
        } catch (SyncFailure $error) {
            if ($error->httpStatus===429) throw $error;
            unset($payload['historyScan']);
            $payload['historyError']=['at'=>time(),'status'=>$error->httpStatus];
            $this->delay=$remaining;
        }
    }

    /** Keep signed statement components distinct from transfers and from the Tuesday forecast. */
    private static function collectMovements(array &$scan,array $movements,string $from,string $through):void
    {
        foreach ($movements as $movement) {
            $key = $movement['key'];
            $day = $movement['day'];
            $status = $movement['status'];
            $amount = $movement['amountCents'];
            $type = $movement['type'];
            // TotalPayment is seller income but a debit on the marketplace ledger.
            $transfer = $type === 'TotalPayment' && $status === 'Paid' && $amount <= 0;
            if (isset($scan['seen'][$key]) || $day < $from || $day > $through || !is_int($amount)
                || (!$transfer && ($movement['income'] ? $amount < 0 : $amount > 0)) || !is_string($type) || trim($type) === '') {
                $scan['skipped']++;
                continue;
            }
            $scan['seen'][$key] = true;
            if (in_array($type,self::HB_MOVEMENT_TYPES,true)) {
                $bucket = &$scan['days'][$day][$status][$type];
            } else {
                // Unknown labels can contain arbitrary source text. Only retain the direction.
                $direction = $movement['income'] ? 'income' : 'expense';
                $bucket = &$scan['days'][$day][$status]['unknown'][$direction];
            }
            $bucket = ['amountCents'=>($bucket['amountCents']??0)+$amount,'count'=>($bucket['count']??0)+1];
            unset($bucket);
        }
    }

    private function save(UpcomingPayoutStore $store, FinanceStore $finance, int $company,
        ?array $before, string $connection, array $payload): void
    {
        $this->db->transaction(function () use ($store,$finance,$company,$before,$connection,$payload) {
            $this->db->one('SELECT id FROM companies WHERE id=?'.$this->db->lock(),[$company]);
            $key = self::stateKey($this->provider);
            $current = $finance->state($company,$key);
            if (($before['version'] ?? 0) !== ($current['version'] ?? 0)
                || $store->connection($company,$this->provider) !== $connection) throw new SyncFailure(409);
            $finance->writeState($company,$key,$payload,$current);
        });
    }
}

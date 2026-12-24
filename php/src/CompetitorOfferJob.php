<?php
declare(strict_types=1);

namespace Omnigo;

/** One read-only seller batch per tick. Only numeric cursors and safe counters persist. */
final class CompetitorOfferJob
{
    private const PROVIDERS = ['trendyol','hepsiburada','amazontr','koctas','teknosa','mediamarkt'];
    private const PAGE_SIZE = 100;

    public function __construct(
        private readonly Database $db,
        private readonly \Closure $connected,
        private readonly \Closure $products,
        private readonly \Closure $revision,
        private readonly \Closure $read,
        private readonly \Closure $save,
        private readonly ?\Closure $recentChecks = null,
        private readonly ?\Closure $checkTimes = null,
        private readonly bool $amazonBatchEnabled = false,
    ) {}

    public static function create(Database $db): self
    {
        $coverage = new InventoryStatusCoverage($db);
        $market = new InventoryMarketplaceStatus($db);
        $cache = new CompetitorOfferCache($db);
        return new self($db, $coverage->homeConnected(...), $market->products(...), $cache->revision(...),
            static function (int $company, string $provider, array $keys, int $end) use ($db): array {
                $remaining = in_array($provider, ['amazontr','koctas','teknosa','mediamarkt'], true) ? 2 : 1;
                $gate = static function (int $deadline, bool $writes, \Closure $send) use (&$remaining, $end): array {
                    if ($writes || --$remaining < 0 || $deadline > $end) throw new SyncFailure(403);
                    if (time() >= $deadline) throw new SyncFailure(408);
                    return $send();
                };
                return (new CompetitorOfferReader($db, $company, new StockGatewayHttp(gate: $gate)))
                    ->read($provider, $keys, $end, allowPartial: true);
            }, $cache->save(...), $cache->recentChecks(...), $cache->checkTimes(...), amazonBatchEnabled:true);
    }

    public function run(array &$state, int $deadline): array
    {
        $now = time();
        $deadline = min($deadline, $now + 20);
        $pairs = [];
        $unavailable = 0;
        foreach ($this->db->all('SELECT id FROM companies ORDER BY id') as $row) {
            if (time() >= $deadline) return ['state'=>'deadline'];
            $company = (int)$row['id'];
            if ($company <= 0) continue;
            try {
                $labels = ($this->connected)($company);
            } catch (\Throwable) {
                ++$unavailable;
                continue;
            }
            foreach (self::PROVIDERS as $provider) {
                if (($labels[$provider] ?? null) === MarketplaceCatalog::LABELS[$provider]) {
                    $pairs[$company.':'.$provider] = [$company, $provider];
                }
            }
        }
        $groups = ['amazon'=>[], 'others'=>[]];
        foreach ($pairs as $id => [, $provider]) {
            $groups[$provider === 'amazontr' ? 'amazon' : 'others'][] = $id;
        }
        $turn = $state['turn'] ?? ($groups['others'] ? 0 : 2);
        $state['turn'] = ($turn + 1) % 3;
        $base = ['connected'=>count($pairs), 'unavailable'=>$unavailable];
        // A slightly early cron tick must not cost Amazon another full rotation.
        $amazonDue = ($state['amazonAt'] ?? 0) + 180;
        $due = count($groups['amazon']) === 1 && isset($state['amazonAt']) && $amazonDue <= $now + 3;
        $order = $turn === 2 || $due ? ['amazon','others'] : ['others','amazon'];
        $report = ['state'=>'idle'] + $base;
        $inspected = 0;
        foreach ($order as $group) {
            $ids = $groups[$group];
            $last = array_search($state['last'][$group] ?? null, $ids, true);
            if ($last !== false) $ids = [...array_slice($ids,$last+1), ...array_slice($ids,0,$last+1)];
            foreach ($ids as $candidate) {
                if (($state['pairs'][$candidate]['retryAt'] ?? 0) > $now) continue;
                if ($group === 'amazon' && count($ids) === 1) {
                    $wait = $amazonDue - time();
                    if ($wait > 0) {
                        if ($wait > 3 || $deadline - $amazonDue < 10) continue;
                        sleep($wait);
                        if (time() < $amazonDue) continue;
                    }
                }
                $report = $this->process($state, $candidate, $group, $pairs[$candidate], $deadline, $base);
                // Reuse otherwise idle ticks. At most three sellers and one seller API batch.
                if (++$inspected >= 3 || time() >= $deadline - 2 ||
                    !in_array($report['state'], ['no_eligible_in_page','not_connected','not_fresh'], true)) return $report;
            }
        }
        return $report;
    }

    private function process(array &$state, string $id, string $group, array $pair, int $deadline, array $base): array
    {
        $cursor = $state['pairs'][$id] ?? [];
        if (time() >= $deadline) return ['state'=>'deadline'] + $base;
        [$company, $provider] = $pair;
        $state['last'][$group] = $id;
        $status = compact('company','provider') + $base;
        try {
            $revision = ($this->revision)($company, $provider);
            if (!$revision) return ['state'=>'not_connected'] + $status;
            $page = ($this->products)($company, [
                'provider'=>MarketplaceCatalog::LABELS[$provider], 'filter'=>'active',
                'pageSize'=>self::PAGE_SIZE, 'page'=>$cursor['page'] ?? 0,
            ], false);
            if (($page['ready'] ?? false) !== true) return ['state'=>'not_fresh'] + $status;
            $recent = $this->recentChecks && $provider !== 'amazontr'
                ? ($this->recentChecks)($company,$provider,$revision,time()) : [];
            if ($provider === 'amazontr' && $this->checkTimes && $page['total'] <= 2 * self::PAGE_SIZE) {
                // Compare both pages locally and issue one offers request.
                $items = $page['items'];
                if ($page['total'] > self::PAGE_SIZE) {
                    $other = ($this->products)($company, [
                        'provider'=>MarketplaceCatalog::LABELS[$provider], 'filter'=>'active',
                        'pageSize'=>self::PAGE_SIZE, 'page'=>1-(int)$page['page'],
                    ], false);
                    if (($other['ready'] ?? false) !== true || $other['total'] !== $page['total']
                        || $other['page'] === $page['page']) return ['state'=>'not_fresh'] + $status;
                    $items = $page['page'] ? array_merge($other['items'],$items) : array_merge($items,$other['items']);
                }
                $times = ($this->checkTimes)($company,$provider,$revision,time());
                $next = $this->amazonBatch($company,$items,$cursor,$times);
            } else {
                $next = $this->batch($company, $provider, $page, $cursor, $recent);
            }
            $keys = $next['keys'];
            unset($next['keys']);
            if (!$keys) {
                $state['pairs'][$id] = $next;
                return ['state'=>'no_eligible_in_page'] + $status;
            }
            if (time() >= $deadline - 1) throw new SyncFailure(408);
            if ($provider === 'amazontr') $state['amazonAt'] = time();
            $summaries = ($this->read)($company, $provider, $keys, $deadline - 1);
            if (!$summaries || array_diff_key($summaries,array_flip($keys))) throw new SyncFailure(502);
            $missing = count($keys) - count($summaries);
            foreach ($summaries as $summary) {
                if (($summary['autoPricingAllowed'] ?? null) !== false
                    || ($missing && ($summary['listingChecked'] ?? false) !== true)) throw new SyncFailure(502);
            }
            if (time() >= $deadline) throw new SyncFailure(408);
            if (($this->revision)($company, $provider) !== $revision) throw new SyncFailure(409);
            ($this->save)($company, $provider, $revision, $summaries, time());
            if ($missing && isset($times)) {
                // Retry an unconfirmed SKU using the single endpoint, never within this tick.
                $absent = array_diff($keys,array_keys($summaries));
                $next['singlePosition'] = array_search(reset($absent),array_column($items,'listingKey'),true);
            }
            $state['pairs'][$id] = $next;
            if ($missing) return ['state'=>'partial','count'=>count($summaries),'missing'=>$missing] + $status;
            return ['state'=>'saved', 'count'=>count($keys)] + $status;
        } catch (\Throwable $error) {
            $failures = min(7, 1 + ($cursor['failures'] ?? 0));
            $retry = $error instanceof SyncFailure ? $error->retryAfter : 0;
            $retryAt = time() + min(3600, max($retry, 60 * (2 ** ($failures - 1))));
            // Never let a single bad listing starve the rest of this seller's catalogue.
            $canSplit = $error instanceof SyncFailure && !$retry && in_array($error->httpStatus,[404,409,422,502],true);
            if (isset($times,$next) && count($keys)>1) {
                $cursor['singlePosition'] = array_search($keys[0],array_column($items,'listingKey'),true);
            } elseif (isset($times,$next) && $canSplit && count($keys)===1) {
                // Retry a failed position later, without marking an observation or blocking the catalogue.
                $position = $next['page'] * self::PAGE_SIZE + $next['offset'];
                $next['deferred'][$position === 0 ? count($items)-1 : $position-1] = time() + 3600;
                $cursor = $next;
                $failures = 0;
            } elseif (isset($next) && $canSplit && count($keys)>1) {
                $cursor['limit'] = intdiv(count($keys),2);
            } elseif (isset($next) && $canSplit && $failures >= 2) {
                $cursor = $next;
                // The next batch is independent of the isolated listing.
                $failures = 0;
            }
            $state['pairs'][$id] = compact('failures','retryAt') + $cursor;
            return ['state'=>'backoff', 'retryAt'=>$retryAt] + $status;
        }
    }

    private function batch(int $company, string $provider, array $page, array $cursor, array $recent): array
    {
        $number = (int)$page['page'];
        $offset = ($cursor['page'] ?? 0) === $number ? ($cursor['offset'] ?? 0) : 0;
        $items = $page['items'];
        if ($offset >= count($items)) $offset = 0;
        $limit = $provider === 'amazontr' ? 1 : max(1,min(10,$cursor['limit'] ?? 10));
        $positions = $this->positions($company,$provider,$items,$offset,$recent);
        $keys = array_slice(array_keys($positions),0,$limit);
        if (count($keys) === $limit) {
            $index = $positions[end($keys)];
            if ($index + 1 < count($items)) return ['page'=>$number, 'offset'=>$index + 1, 'keys'=>$keys];
        }
        $more = ($number + 1) * self::PAGE_SIZE < $page['total'];
        return ['page'=>$more ? $number + 1 : 0, 'offset'=>0, 'keys'=>$keys];
    }

    private function amazonBatch(int $company,array $items,array $cursor,array $times): array
    {
        $now = time();
        $deferred = array_filter($cursor['deferred'] ?? [],static fn(int $until):bool=>$until>$now);
        $start = ($cursor['page'] ?? 0) * self::PAGE_SIZE + ($cursor['offset'] ?? 0);
        $priorities = [];
        foreach ($this->positions($company,'amazontr',$items,0,[]) as $key=>$index) {
            if (isset($deferred[$index])) continue;
            $priorities[$key] = [($cursor['singlePosition'] ?? null)!==$index, $times[$key] ?? 0, $index < $start, $index];
        }
        if (!$priorities) return ['page'=>0,'offset'=>0,'keys'=>[],'deferred'=>$deferred];
        asort($priorities);
        $keys = [array_key_first($priorities)];
        if ($this->amazonBatchEnabled && !isset($cursor['singlePosition'])) {
            $due = array_filter($priorities,static fn(array $row):bool=>$row[1] <= $now-7200);
            if (count($due)>=5) $keys = array_slice(array_keys($due),0,10);
        }
        $next = ($priorities[end($keys)][3]+1) % count($items);
        return ['page'=>intdiv($next,self::PAGE_SIZE),'offset'=>$next % self::PAGE_SIZE,
            'keys'=>$keys,'deferred'=>$deferred];
    }

    private function positions(int $company,string $provider,array $items,int $offset,array $recent): array
    {
        $positions = [];
        foreach ($items as $index => $item) {
            $key = $item['listingKey'] ?? null;
            if ($index >= $offset && ($item['status'] ?? null) === 'active' && ($item['quantity'] ?? 0) > 0
                && is_string($key) && !isset($recent[$key]) && preg_match('/^[a-f0-9]{64}$/D', $key)) $positions[$key] = $index;
        }
        if ($positions) {
            $marks = implode(',', array_fill(0, count($positions), '?'));
            $rows = $this->db->all("SELECT listing_key,sku,evidence,remote_id FROM inventory_listings
                WHERE company_id=? AND provider=? AND listing_key IN ($marks)
                AND remote_id NOT LIKE 'order-sku:%' AND source_quantity>0",
                [$company, MarketplaceCatalog::LABELS[$provider], ...array_keys($positions)]);
            $byKey = array_column($rows, null, 'listing_key');
            foreach ($positions as $key => $index) {
                $row = $byKey[$key] ?? null;
                if (!$row || !self::eligible($provider, $row)) unset($positions[$key]);
            }
        }
        return $positions;
    }

    private static function eligible(string $provider, array $row): bool
    {
        $e = json_decode((string)$row['evidence'], true, 64);
        if (($e['identityVerified'] ?? false) !== true || !in_array($e['saleActive'] ?? null, [1,true], true)
            || !empty($e['deleted']) || !empty($e['catalogRemoved'])) return false;
        $id = match ($provider) {
            'trendyol' => CompetitorOfferReader::trendyolBarcode($row, $e),
            'hepsiburada' => $e['sourceCatalogId'] ?? null,
            'amazontr' => $row['sku'],
            default => $e['displayIdentifiers']['catalogId'] ?? $e['invoiceCatalogId'] ?? null,
        };
        return is_string($id) && trim($id) === $id && strlen($id) <= 180
            && !in_array($id, ['', '.', '..'], true) && !preg_match('/[,\x00-\x1F\x7F]/', $id);
    }
}

<?php
declare(strict_types=1);
namespace Omnigo;

/** Optional, local-only projection. Never place marketplace responses or credentials on disk. */
final class CompetitorOfferCache
{
    private const IMPORTED = ['trendyol','hepsiburada','koctas','n11','idefix','pttavm','pazarama'];
    private const DIRECT = ['amazontr','mediamarkt','teknosa','ciceksepeti'];
    public const FEED_CHANNELS = ['n11','idefix','pttavm','pazarama','ciceksepeti'];
    private const TTL = 21600;
    private const MAX_ITEMS = 4096;
    private const MAX_BYTES = 524288;
    private const HISTORY_BYTES = 4194304;
    private const HISTORY_DAYS = 30;
    private const SOLO = 'single-seller';
    private const FIELDS = ['singleSeller','competitorCents','competitorAt','ownOfferRank','buyboxWon',
        'buyboxChange','buyboxChangedAt','competitorDeltaCents','competitorSellerName','competitorHistory'];
    private readonly string $directory;

    public function __construct(private readonly Database $db, ?string $directory = null)
    {
        $this->directory = $directory ?? dirname(__DIR__).'/storage/competitor-offers';
    }

    /** Mirror DirectMarketplaceStore's precedence without reading any credential payload. */
    public function revision(int $company, string $provider): ?string
    {
        $direct = in_array($provider,self::DIRECT,true);
        if ($company <= 0 || (!$direct && !in_array($provider,self::IMPORTED,true))) return null;
        try {
            $scope = $company.':'.$provider.':';
            if ($direct) {
                $preference = $this->db->one('SELECT version,updated FROM application_preferences WHERE preference_key=?',
                    ['direct_marketplace:'.$company.':'.$provider]);
                if ($preference !== null) {
                    if ((int)$preference['version'] < 1 || (int)$preference['updated'] < 1) return null;
                    return hash('sha256',$scope.'direct:'.$preference['version'].':'.$preference['updated']);
                }
                if ($provider === 'teknosa') return null;
            }
            $rows = $this->db->all('SELECT id,version FROM records WHERE company_id=? AND kind=? LIMIT 2',
                [$company,'integration_'.$provider]);
            if (count($rows)!==1 || (int)$rows[0]['id']<1 || (int)$rows[0]['version']<1) return null;
            return hash('sha256',$scope.'record:'.$rows[0]['id'].':'.$rows[0]['version']);
        } catch (\Throwable) {
            return null;
        }
    }

    /** @return array<string,int> Valid observations only, scoped to the seller and connection revision. */
    public function checkTimes(int $company,string $provider,string $revision,int $now): array
    {
        $items = $this->load($this->path($company,$provider),$revision,$provider,$now);
        return array_map(static fn(array $entry):int=>$entry[1],$items);
    }

    /** Skip recent checks while walking other pages. Never extend the six-hour expiry. */
    public function recentChecks(int $company,string $provider,string $revision,int $now): array
    {
        $items = $this->load($this->path($company,$provider),$revision,$provider,$now);
        return array_map(static fn(array $entry):bool=>true,
            array_filter($items,static fn(array $entry):bool=>$entry[1]>$now-7200));
    }

    /** The revision must have been captured before the remote read. */
    public function save(int $company,string $provider,string $revision,array $summaries,int $observedAt): void
    {
        $now = time();
        if (!$summaries || !self::fresh($observedAt,$now) || $this->revision($company,$provider)!==$revision) return;
        $directory = $this->directory;
        if ($directory==='' || is_link($directory) ||
            (!is_dir($directory) && !@mkdir($directory,0700,true) && !is_dir($directory))) {
            throw new \RuntimeException('Offer cache unavailable.');
        }
        $path = $this->path($company,$provider);
        if (is_link($path) || is_link($path.'.lock')) throw new \RuntimeException('Unsafe cache path.');
        $lock = @fopen($path.'.lock','cb');
        if (!$lock) throw new \RuntimeException('Offer cache lock unavailable.');
        try {
            if (!flock($lock,LOCK_EX)) throw new \RuntimeException('Offer cache lock failed.');
            if ($this->revision($company,$provider)!==$revision) return;
            $items = $this->load($path,$revision,$provider,time());
            $history = $this->history($path,$revision,$now);
            foreach ($summaries as $key=>$summary) {
                if (!self::validKey($key) || ($items[$key][1]??0)>$observedAt) continue;
                $days = $history[$key]??[];
                if ($days && end($days)[0]>$observedAt) continue;
                $entry = self::observe($provider,$summary,$observedAt,$items[$key]??null);
                if ($entry===null) unset($items[$key]);
                else $items[$key] = $entry;
                if (isset($entry[0])) {
                    $days[self::day($observedAt)] = [$observedAt,$entry[0]];
                    $history[$key] = $days;
                }
            }
            // Newest first. Account for the larger rows with two independent change timestamps.
            uasort($items,static fn(array $a,array $b): int=>$b[1]<=>$a[1]);
            $bounded = [];
            $budget = self::MAX_BYTES - 128;
            foreach ($items as $key=>$entry) {
                $budget -= 68 + strlen(json_encode($entry,JSON_THROW_ON_ERROR));
                if ($budget<0 || count($bounded)>=self::MAX_ITEMS) break;
                $bounded[$key] = $entry;
            }
            $data = json_encode(['revision'=>$revision,'items'=>$bounded],JSON_THROW_ON_ERROR);
            if (strlen($data)>self::MAX_BYTES) throw new \LengthException('Offer cache exceeds size limit.');
            $this->replace($path,$data);
            // Keep the hot snapshot independent. History is shown only when its tail matches.
            if ($history) {
                uasort($history,static fn(array $a,array $b):int=>end($b)[0]<=>end($a)[0]);
                $history = array_slice($history,0,self::MAX_ITEMS,true);
                $archive = json_encode(['revision'=>$revision,'items'=>array_map('array_values',$history)],JSON_THROW_ON_ERROR);
                if (strlen($archive)<=self::HISTORY_BYTES) $this->replace($path.'.history',$archive);
            } elseif (is_file($path.'.history') && !is_link($path.'.history')) {
                $this->replace($path.'.history','{}');
            }
        } finally {
            fclose($lock);
        }
    }

    /** Only decorate an authorized InventoryMarketplaceStatus::products response. */
    public function decorate(int $company,array $page): array
    {
        unset($page['competitorSource']);
        $feed = in_array(array_search($page['provider']??null,MarketplaceCatalog::LABELS,true),self::FEED_CHANNELS,true);
        if ($feed && ($page['showPrices']??false)===true && ($page['companyId']??$company)===$company
            && ($page['filter']??null)==='active') $page['competitorSource']='waiting';
        if (!is_array($page['items']??null) || !$page['items']) return $page;
        foreach ($page['items'] as $i=>$row) {
            if (is_array($row)) foreach (self::FIELDS as $field) unset($page['items'][$i][$field]);
        }
        if (($page['showPrices']??null)!==true || ($page['ready']??null)!==true || ($page['filter']??null)!=='active'
            || ($page['companyId']??$company)!==$company) return $page;
        try {
            $provider = array_search($page['provider']??null,MarketplaceCatalog::LABELS,true);
            if (!is_string($provider)) return $page;
            $revision = $this->revision($company,$provider);
            if ($revision===null) return $page;
            $path = $this->path($company,$provider);
            $now = time();
            $items = $this->load($path,$revision,$provider,$now);
            if (!$items) return $page;
            if ($feed) $page['competitorSource']='ready';
            $history = $this->history($path,$revision,$now);
            foreach ($page['items'] as $i=>$row) {
                if (!is_array($row) || ($row['companyId']??$company)!==$company
                    || ($row['status']??null)!=='active' || !is_int($row['quantity']??null)
                    || $row['quantity']<=0 || !self::validKey($row['listingKey']??null)) continue;
                $entry = $items[$row['listingKey']]??null;
                if ($entry===null) continue;
                [$price,$at,$rank,$won,$changed,$delta] = $entry;
                $page['items'][$i]['competitorAt'] = gmdate('c',$at);
                if (($entry[7]??null)===self::SOLO && $price===null) $page['items'][$i]['singleSeller'] = true;
                if ($price!==null) {
                    $page['items'][$i]['competitorCents'] = $price;
                    if (isset($entry[7])) $page['items'][$i]['competitorSellerName'] = $entry[7];
                    $days = $history[$row['listingKey']]??[];
                    if ($days && end($days)===[$at,$price]) {
                        $page['items'][$i]['competitorHistory'] = array_map(
                            static fn(array $point):array=>['at'=>gmdate('c',$point[0]),'priceCents'=>$point[1]],array_values($days));
                    }
                }
                if ($rank!==null) $page['items'][$i]['ownOfferRank'] = $rank;
                if ($won!==null) $page['items'][$i]['buyboxWon'] = $won;
                if ($changed!==null) {
                    $page['items'][$i]['buyboxChange'] = $won ? 'won' : 'lost';
                    $page['items'][$i]['buyboxChangedAt'] = gmdate('c',$changed);
                }
                if ($delta!==null) $page['items'][$i]['competitorDeltaCents'] = $delta;
            }
        } catch (\Throwable) {
            // The inventory page remains usable without this optional cache.
        }
        return $page;
    }

    private function path(int $company,string $provider): string
    {
        return $this->directory.'/'.hash('sha256',$company.':'.$provider).'.json';
    }

    private static function validKey(mixed $key): bool
    {
        return is_string($key) && preg_match('/^[0-9a-f]{64}$/D',$key)===1;
    }

    private static function fresh(mixed $at,int $now): bool
    {
        return is_int($at) && $at<=$now && $at>$now-self::TTL;
    }

    private static function validPrice(mixed $price): bool
    {
        return is_int($price) && $price>0 && $price<=100000000000;
    }

    private static function confirmedPrice(mixed $summary): ?int
    {
        if (!is_array($summary) || ($summary['autoPricingAllowed']??null)!==false
            || !self::validPrice($summary['lowestCompetitorCents']??null)
            || !is_array($summary['offers']??null) || !array_is_list($summary['offers'])) return null;
        $minimum = null;
        foreach ($summary['offers'] as $offer) {
            if (($offer['relationship']??null)!=='competitor') continue;
            $price = $offer['priceCents']??null;
            if (!self::validPrice($price)) return null;
            $minimum = min($minimum??$price,$price);
        }
        return $minimum===$summary['lowestCompetitorCents'] ? $minimum : null;
    }

    private static function winner(string $provider,?int $rank,mixed $ownWinner): ?bool
    {
        if ($provider==='trendyol' && $rank!==null) return $rank===1;
        return $provider==='amazontr' && is_bool($ownWinner) ? $ownWinner : null;
    }

    private static function seller(mixed $name): ?string
    {
        if (!is_string($name) || strlen($name)>180 || !preg_match('/^[\pL\pM\pN .,&\x{2019}\x27()_+\-]+$/uD',$name)) return null;
        return trim($name) ?: null;
    }

    private static function uniqueSeller(array $offers,int $minimum): ?string
    {
        $seller = null;
        foreach ($offers as $offer) {
            if (($offer['relationship']??null)!=='competitor' || ($offer['priceCents']??null)!==$minimum) continue;
            if (($offer['identity']??null)!=='identified' || $seller!==null) return null;
            $seller = self::seller($offer['sellerName']??null);
            if ($seller===null) return null;
        }
        return $seller;
    }

    /** @return array{?int,int,?int,?bool,?int,?int,?int,7?:string|true}|null */
    private static function observe(string $provider,mixed $summary,int $at,?array $prior): ?array
    {
        if (!is_array($summary) || ($summary['autoPricingAllowed']??null)!==false) return null;
        $price = self::confirmedPrice($summary);
        $rank = $summary['ownRank']??null;
        if (!is_int($rank) || $rank<1) $rank = null;
        $won = self::winner($provider,$rank,$summary['ownBuyBoxWinner']??null);
        $solo = ($summary['singleSeller']??null)===true && ($summary['listingChecked']??null)===true
            && ($summary['offers']??null)===[] && ($summary['lowestCompetitorCents']??null)===null
            && ($rank===null || $rank===1) && $won!==false;
        if ($rank===null && $price===null && $won===null) {
            // An explicit product response can contain no identifiable rival. Keep only its check time.
            if (($summary['listingChecked']??false)!==true || ($summary['lowestCompetitorCents']??null)!==null
                || !is_array($summary['offers']??null) || !array_is_list($summary['offers'])) return null;
            return [null,$at,null,null,null,null,null,$solo ? self::SOLO : true];
        }

        // Equal observations preserve the times of real changes, not the time of the last poll.
        $changed = $delta = $deltaAt = null;
        if ($won!==null && isset($prior[3])) {
            if ($won===$prior[3]) $changed = $prior[4];
            elseif ($at>$prior[1]) $changed = $at;
        }
        if ($price!==null && isset($prior[0])) {
            if ($price===$prior[0]) {
                $delta = $prior[5];
                $deltaAt = $prior[6];
            } elseif ($at>$prior[1]) {
                $delta = $price-$prior[0];
                $deltaAt = $at;
            }
        }
        $entry = [$price,$at,$rank,$won,$changed,$delta,$deltaAt];
        $seller = $price===null ? null : self::uniqueSeller($summary['offers'],$price);
        if ($solo) $entry[] = self::SOLO;
        if ($seller!==null) $entry[] = $seller;
        return $entry;
    }

    /** Istanbul calendar days (UTC+03:00), including today. */
    private static function day(int $at): int
    {
        return intdiv($at+10800,86400);
    }

    /** @return array<string,array<int,array{int,int}>> */
    private function history(string $path,string $revision,int $now): array
    {
        $file = $path.'.history';
        if (is_link($file) || !is_file($file)) return [];
        $raw = @file_get_contents($file,false,null,0,self::HISTORY_BYTES+1);
        if ($raw===false || strlen($raw)>self::HISTORY_BYTES) return [];
        try {
            $archive = json_decode($raw,true,6,JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [];
        }
        if (($archive['revision']??null)!==$revision || !is_array($archive['items']??null)
            || count($archive['items'])>self::MAX_ITEMS) return [];
        $items = [];
        $first = self::day($now)-self::HISTORY_DAYS+1;
        foreach ($archive['items'] as $key=>$points) {
            if (!self::validKey($key) || !is_array($points) || !array_is_list($points) || count($points)>self::HISTORY_DAYS) continue;
            $days = [];
            foreach ($points as $point) {
                if (!is_array($point) || !array_is_list($point) || count($point)!==2 || !is_int($point[0])
                    || $point[0]<=0 || $point[0]>$now || !self::validPrice($point[1])) continue 2;
                $day = self::day($point[0]);
                if ($day<$first) continue;
                if ($days && $day<=array_key_last($days)) continue 2;
                $days[$day] = $point;
            }
            if ($days) $items[$key] = $days;
        }
        return $items;
    }

    /** @return array<string,array{?int,int,?int,?bool,?int,?int,?int,7?:string|true}> */
    private function load(string $path,string $revision,string $provider,int $now): array
    {
        if ($this->directory==='' || is_link($this->directory) || is_link($path) || !is_file($path)) return [];
        $raw = @file_get_contents($path,false,null,0,self::MAX_BYTES+1);
        if ($raw===false || strlen($raw)>self::MAX_BYTES) return [];
        try {
            $snapshot = json_decode($raw,true,6,JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [];
        }
        if (($snapshot['revision']??null)!==$revision || !is_array($snapshot['items']??null)
            || count($snapshot['items'])>self::MAX_ITEMS) return [];
        $items=[];
        foreach ($snapshot['items'] as $key=>$entry) {
            if (!self::validKey($key) || !is_array($entry) || !array_is_list($entry)
                || !in_array(count($entry),[2,7,8],true) || !self::fresh($entry[1],$now)) continue;
            // Old snapshots only carried a verified price and its observation time.
            [$price,$at,$rank,$won,$changed,$delta,$deltaAt] = array_pad($entry,7,null);
            $solo = ($entry[7]??null)===self::SOLO && $price===null && ($rank===null || $rank===1) && $won!==false;
            if (($price!==null && !self::validPrice($price)) || ($rank!==null && (!is_int($rank) || $rank<1))
                || $won!==self::winner($provider,$rank,$won)
                || ($price===null && $rank===null && $won===null && !$solo && ($entry[7]??false)!==true)) continue;
            if ($won===null || !self::fresh($changed,$now) || $changed>$at) $changed = null;
            if ($price===null || !is_int($delta) || $delta===0 || !self::validPrice($price-$delta)
                || !self::fresh($deltaAt,$now) || $deltaAt>$at) $delta = $deltaAt = null;
            $items[$key] = [$price,$at,$rank,$won,$changed,$delta,$deltaAt];
            if ($solo) $items[$key][] = self::SOLO;
            elseif ($price===null && $rank===null && $won===null) $items[$key][] = true;
            $seller = self::seller($entry[7]??null);
            if ($price!==null && $seller!==null) $items[$key][] = $seller;
        }
        return $items;
    }

    private function replace(string $path,string $data): void
    {
        $tmp = $path.'.'.bin2hex(random_bytes(12)).'.tmp';
        $stream = @fopen($tmp,'xb');
        if (!$stream) throw new \RuntimeException('Offer cache temporary file unavailable.');
        try {
            if (!@chmod($tmp,0600) || fwrite($stream,$data)!==strlen($data) || !fflush($stream)) {
                throw new \RuntimeException('Offer cache write failed.');
            }
            fclose($stream);
            if (!@rename($tmp,$path)) throw new \RuntimeException('Offer cache replace failed.');
        } finally {
            if (is_resource($stream)) fclose($stream);
            if (is_file($tmp)) @unlink($tmp);
        }
    }
}

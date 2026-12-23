<?php
declare(strict_types=1);
namespace Omnigo;

/** Optional, local-only projection. Never place marketplace responses or credentials on disk. */
final class CompetitorOfferCache
{
    private const IMPORTED = ['trendyol','hepsiburada','koctas'];
    private const DIRECT = ['amazontr','mediamarkt','teknosa'];
    private const TTL = 21600;
    private const MAX_ITEMS = 4096;
    private const MAX_BYTES = 524288;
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
            $items = $this->load($path,$revision,time());
            foreach ($summaries as $key=>$summary) {
                if (!self::validKey($key) || ($items[$key][1]??0)>$observedAt) continue;
                $price = self::confirmedPrice($summary);
                if ($price===null) unset($items[$key]);
                else $items[$key] = [$price,$observedAt];
            }
            if (count($items)>self::MAX_ITEMS) {
                uasort($items,static fn(array $a,array $b): int=>$b[1]<=>$a[1]);
                $items = array_slice($items,0,self::MAX_ITEMS,true);
            }
            $data = json_encode(['revision'=>$revision,'items'=>$items],JSON_THROW_ON_ERROR);
            if (strlen($data)>self::MAX_BYTES) throw new \LengthException('Offer cache exceeds size limit.');
            $this->replace($path,$data);
        } finally {
            fclose($lock);
        }
    }

    /** Only decorate an authorized InventoryMarketplaceStatus::products response. */
    public function decorate(int $company,array $page): array
    {
        if (!is_array($page['items']??null) || !$page['items']) return $page;
        foreach ($page['items'] as $i=>$row) {
            if (is_array($row)) unset($page['items'][$i]['competitorCents'],$page['items'][$i]['competitorAt']);
        }
        if (($page['showPrices']??null)!==true || ($page['ready']??null)!==true || ($page['filter']??null)!=='active') return $page;
        try {
            $provider = array_search($page['provider']??null,MarketplaceCatalog::LABELS,true);
            if (!is_string($provider)) return $page;
            $revision = $this->revision($company,$provider);
            if ($revision===null) return $page;
            $items = $this->load($this->path($company,$provider),$revision,time());
            foreach ($page['items'] as $i=>$row) {
                if (!is_array($row) || ($row['status']??null)!=='active' || !is_int($row['quantity']??null)
                    || $row['quantity']<=0 || !self::validKey($row['listingKey']??null)) continue;
                $entry = $items[$row['listingKey']]??null;
                if ($entry===null) continue;
                $page['items'][$i]['competitorCents'] = $entry[0];
                $page['items'][$i]['competitorAt'] = gmdate('c',$entry[1]);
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

    /** @return array<string,array{int,int}> */
    private function load(string $path,string $revision,int $now): array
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
            if (!self::validKey($key) || !is_array($entry) || count($entry)!==2
                || !self::validPrice($entry[0]??null) || !self::fresh($entry[1]??null,$now)) continue;
            $items[$key] = [$entry[0],$entry[1]];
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

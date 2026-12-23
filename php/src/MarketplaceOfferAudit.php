<?php
declare(strict_types=1);
namespace Omnigo;

/** Only private, operator-provisioned feeds are accepted. No marketplace writes. */
final class MarketplaceOfferAudit
{
    public function __construct(private Database $db, private CompetitorOfferCache $cache, private string $directory) {}

    public function scan(int $company, string $provider): array
    {
        if ($company<1 || !in_array($provider,CompetitorOfferCache::FEED_CHANNELS,true)) throw new \InvalidArgumentException();
        $stats=['source'=>'waiting','listings'=>0,'candidate'=>0,'review'=>0,'rejected'=>0,'priced'=>0,'truncated'=>false];
        $revision=$this->cache->revision($company,$provider);
        $base=$this->directory.'/'.$company.'-'.$provider;
        $feed=null;
        try {
            if ($revision && is_file($base.'.json')) {
                $binding=$this->file($base.'.binding.json',4096);
                $data=$this->file($base.'.json',8388608);
                $feed=self::validate($binding,$data,$company,$provider,$revision,time());
                $stats['source']='verified_feed';
            }
        } catch (\Throwable) {
            $stats['source']='invalid_feed';
        }
        $summaries=[];
        $query=$this->db->run("SELECT l.listing_key,l.sku,l.evidence,p.title,p.barcode
            FROM inventory_listings l JOIN inventory_products p ON p.company_id=l.company_id AND p.product_key=l.product_key
            WHERE l.company_id=? AND l.provider=? AND l.source_quantity>0 AND l.remote_id NOT LIKE 'order-sku:%'
            ORDER BY l.listing_key LIMIT 4097",[$company,MarketplaceCatalog::LABELS[$provider]]);
        while ($row=$query->fetch()) {
            if ($stats['listings']>=4096) { $stats['truncated']=true; break; }
            ++$stats['listings'];
            $e=json_decode((string)$row['evidence'],true,64);
            if (!is_array($e) || ($e['identityVerified']??false)!==true || !in_array($e['saleActive']??null,[1,true],true)
                || !empty($e['deleted']) || !empty($e['catalogRemoved']) || isset($e['observedSellerSku'])) {
                ++$stats['review'];
                continue;
            }
            $item=['title'=>$e['sourceTitle']??'', 'barcode'=>$e['barcode']??''];
            $match=CompetitorProductMatch::evaluate(['title'=>$row['title'],'barcode'=>$row['barcode']??''],$item);
            ++$stats[$match['status']];
            $entry=$feed['products'][$row['listing_key']]??null;
            if (!is_array($entry) || $match['status']!=='candidate' || ($entry['sku']??null)!==$row['sku']) continue;
            $result=self::quote($entry,$item,$binding['sellerId']);
            if ($result===null) continue;
            $summaries[$row['listing_key']]=$result;
            if ($result['lowestCompetitorCents']!==null) ++$stats['priced'];
        }
        if ($summaries && $revision && $feed) $this->cache->save($company,$provider,$revision,$summaries,$feed['observedAt']);
        return $stats;
    }

    private function file(string $path,int $limit): array
    {
        if (is_link($this->directory) || is_link($path) || !is_file($path)) throw new \RuntimeException();
        if (PHP_OS_FAMILY!=='Windows') {
            $mode=fileperms($path);
            if ($mode===false || ($mode&0077)!==0) throw new \RuntimeException();
        }
        $body=file_get_contents($path,false,null,0,$limit+1);
        if ($body===false || strlen($body)>$limit) throw new \RuntimeException();
        return json_decode($body,true,16,JSON_THROW_ON_ERROR);
    }

    public static function validate(array $binding,array $data,int $company,string $provider,string $revision,int $now): array
    {
        foreach ([$binding,$data] as $scope) {
            if (($scope['companyId']??null)!==$company || ($scope['provider']??null)!==$provider
                || ($scope['revision']??null)!==$revision || !self::id($scope['sellerId']??null)) throw new \DomainException();
        }
        if ($binding['sellerId']!==$data['sellerId'] || !is_int($data['observedAt']??null)
            || $data['observedAt']>$now || $data['observedAt']<=$now-21600
            || !is_array($data['products']??null) || count($data['products'])>4096) throw new \DomainException();
        return $data;
    }

    private static function id(mixed $id): bool
    {
        return is_string($id) && preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{0,99}$/D',$id)===1
            && !in_array(strtolower($id),['unknown','null','anonymous','masked','none'],true) && !preg_match('/^0/',$id);
    }

    /** Match score alone is never evidence of seller identity or an authorized price. */
    public static function quote(array $entry,array $item,string $seller): ?array
    {
        if (!self::id($seller) || ($entry['complete']??false)!==true || !is_array($entry['offers']??null)
            || !array_is_list($entry['offers']) || count($entry['offers'])>200 || !is_string($entry['gtin']??null)
            || !is_string($item['barcode']??null) || ($gtin=InventoryProductMatch::barcode($item['barcode']))===''
            || $gtin!==InventoryProductMatch::barcode($entry['gtin'])
            || CompetitorProductMatch::evaluate($item,$entry)['status']!=='candidate') return null;
        $low=null; $own=false; $offers=[];
        foreach ($entry['offers'] as $offer) {
            if (!is_array($offer) || !is_bool($offer['active']??null)) return null;
            if (!$offer['active']) continue;
            $id=$offer['sellerId']??null;
            $price=$offer['priceCents']??null;
            if (!self::id($id) || ($offer['currency']??null)!=='TRY' || !is_int($price) || $price<1 || $price>100000000000) return null;
            if (strcasecmp($id,$seller)===0) { $own=true; continue; }
            $low=min($low??$price,$price);
            $offers[]=['priceCents'=>$price,'relationship'=>'competitor','identity'=>'identified'];
        }
        return $own ? ['offers'=>$offers,'lowestCompetitorCents'=>$low,'autoPricingAllowed'=>false] : null;
    }
}

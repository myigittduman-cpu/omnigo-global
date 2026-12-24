<?php
declare(strict_types=1);
namespace Omnigo;

/** Read only the authorized seller's local inventory and revision-bound competitor snapshot. */
final class SmartPriceSource
{
    public function __construct(private readonly Database $db,private readonly ?CompetitorOfferCache $cache=null){}

    /** @param list<string> $listingKeys @return array<string,array> Missing or inactive listings are omitted. */
    public function rows(int $company,string $provider,array $listingKeys):array
    {
        $code=array_search($provider,MarketplaceCatalog::LABELS,true);
        if($company<=0||!is_string($code)||$code==='shopify'||!$listingKeys)return [];
        try {
            $page=(new InventoryMarketplaceStatus($this->db))->simulationProducts($company,$provider,$listingKeys);
            if(!$page['ready']||!$page['items'])return [];
            $page=($this->cache??new CompetitorOfferCache($this->db))->decorate($company,$page);
            $pending=[];
            if(IntegrationImportSchema::tableAvailable($this->db,'marketplace_price_jobs','state')){
                $placeholders=implode(',',array_fill(0,count($listingKeys),'?'));
                $pending=array_fill_keys(array_column($this->db->all(
                    "SELECT DISTINCT listing_key FROM marketplace_price_jobs WHERE company_id=? AND provider=?
                    AND state IN ('queued','checking','uncertain') AND listing_key IN ($placeholders)",
                    [$company,$code,...array_values($listingKeys)]),'listing_key'),true);
            }
        }catch(\InvalidArgumentException){
            return [];
        }catch(\PDOException $error){
            throw new \RuntimeException('Simülasyon için ilan bilgileri okunamadı.',0,$error);
        }
        $result=[];
        foreach($page['items'] as $item){
            $key=$item['listingKey'];
            if(!in_array($key,$listingKeys,true)||$item['status']!=='active')continue;
            $result[$key]=[
                'name'=>$item['name'],'sku'=>$item['sku'],'priceCents'=>$item['priceCents'],
                'competitorCents'=>$item['competitorCents']??null,'competitorAt'=>$item['competitorAt']??null,
                'buyboxWon'=>$item['buyboxWon']??null,'active'=>true,
                'blocked'=>match(true){
                    isset($pending[$key])=>'Önceki fiyat gönderimi henüz doğrulanmadı.',
                    $item['campaign']=>'Kampanyalı ilanın maliyeti kontrol edilmeli.',
                    !$item['priceCents']=>'Geçerli satış fiyatı yok.',
                    $item['sku']===''||isset($result[$key])=>'İlan eşleşmesi doğrulanamadı.',
                    default=>'',
                },
            ];
        }
        return $result;
    }
}

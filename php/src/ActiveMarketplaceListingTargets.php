<?php
declare(strict_types=1);
namespace Omnigo;

/** Resolve batch targets from fresh listing rows without widening the merchant scope. */
final class ActiveMarketplaceListingTargets
{
    private const PROVIDERS=['Hepsiburada'=>'hepsiburada','n11'=>'n11','Trendyol'=>'trendyol','Pazarama'=>'pazarama','PTT AVM'=>'pttavm','Koçtaş'=>'koctas','idefix'=>'idefix','Çiçeksepeti'=>'ciceksepeti','MediaMarkt Türkiye'=>'mediamarkt','Amazon Türkiye'=>'amazontr','Teknosa'=>'teknosa','Shopify'=>'shopify'];
    public function __construct(private Database $db) {}

    public function forRows(int $company,array $rows,array $cutoffs=[],bool $channelScoped=false,bool $automaticStock=false,bool $confirmedPazaramaZero=false): array
    {
        $eligible=array_filter($rows,fn($r)=>isset(self::PROVIDERS[$r['provider']],$r['local_product'])&&trim($r['sku'])!==''&&trim($r['remote_id'])!==''&&ActiveMarketplaceListings::quantity($r)!==null);
        if(!$eligible||!IntegrationImportSchema::tableAvailable($this->db,'marketplace_stock_requests','company_id'))return [];
        $keys=array_values(array_unique(array_column($eligible,'listing_key')));
        $skus=array_values(array_unique(array_column($eligible,'sku')));
        $slots=implode(',',array_fill(0,count($keys),'?'));
        $skuSlots=implode(',',array_fill(0,count($skus),'?'));
        $identities=[];$skuCounts=[];
        $listings=$this->db->all("SELECT listing_key,product_key,provider,sku,observed_at FROM inventory_listings WHERE company_id=? AND remote_id NOT LIKE 'order-sku:%' AND (listing_key IN ($slots) OR sku IN ($skuSlots))",[$company,...$keys,...$skus]);
        foreach($listings as $listing){
            $identity=($channelScoped?$listing['provider'].':':'').$listing['product_key'].':'.$listing['listing_key'];
            $identities[$identity]=1+($identities[$identity]??0);
            // A historical offer cannot collide with a SKU in the verified catalogue pass.
            // Keep listing-key collisions across providers guarded independently above.
            if(isset($cutoffs[$listing['provider']])&&strcmp($listing['observed_at'],$cutoffs[$listing['provider']])<0)continue;
            $sku=$listing['provider'].':'.mb_strtoupper($listing['sku'],'UTF-8');
            $skuCounts[$sku]=1+($skuCounts[$sku]??0);
        }
        $requests=$this->db->all("SELECT request_id,listing_key FROM marketplace_stock_requests WHERE company_id=? AND listing_key IN ($slots) AND state NOT IN ('succeeded','failed')",[$company,...$keys]);
        $pending=[];
        foreach($requests as $request){
            $id=(string)$request['request_id'];
            $provider=str_starts_with($id,'pilot:')?(explode(':',$id,3)[1]??''):'hepsiburada';
            $pending[$provider][$request['listing_key']]=$id;
        }
        $zeroKey=$confirmedPazaramaZero&&$channelScoped&&!$automaticStock
            ?$this->pazaramaZeroKey($company,$eligible,$cutoffs['Pazarama']??null,$pending['pazarama']??[]):null;
        $targets=[];$idefix=null;
        foreach($eligible as $index=>$row){
            $key=$row['listing_key'];$product=$row['product_key'];$provider=$row['provider'];$remote=$row['remote_id'];$sku=$row['sku'];
            if($provider==='idefix'){
                $idefix??=MarketplaceProviderWrites::idefixApproved($this->db,$company)||
                    ($automaticStock&&IdefixStockGrant::approved($this->db,$company));
                if(!$idefix)continue;
            }
            if($provider==='PTT AVM'&&MarketplaceProviderWrites::pttBarcode($this->db,$company,$sku,$remote)===null)continue;
            $evidence=json_decode($row['evidence']??'{}',true)?:[];
            if($provider==='idefix'&&isset($evidence['observedSellerSku']))continue;
            if($provider==='Amazon Türkiye'&&($evidence['stockWriteEligible']??null)!==true)continue;
            if(($identities[($channelScoped?$provider.':':'').$product.':'.$key]??0)!==1)continue;
            $count=$skuCounts[$provider.':'.mb_strtoupper($sku,'UTF-8')]??0;
            if($confirmedPazaramaZero&&$provider==='Pazarama'){
                if($count!==2||$key!==$zeroKey)continue;
            }elseif($count!==1)continue;
            $identity=[];
            if($provider==='Hepsiburada'){
                $catalogSku=HepsiburadaStockIdentity::catalogSku($row);
                if($catalogSku===null)continue;
                $identity=['catalogSku'=>$catalogSku,'identityToken'=>HepsiburadaStockIdentity::confirmation($company,$row,$catalogSku)];
            }
            $price=$evidence['offerPriceCents']??null;
            $targets[$index]=['priceCents'=>is_int($price)&&$price>0?$price:null,'key'=>$key,'productKey'=>$product,'sku'=>$sku,'provider'=>$provider,'quantity'=>ActiveMarketplaceListings::quantity($row),
                'remoteId'=>$remote,'requestId'=>$pending[self::PROVIDERS[$provider]][$key]??null]+$identity;
        }
        return $targets;
    }

    /** Pazarama addresses stock by barcode. The second offer must already be empty on the same card. */
    private function pazaramaZeroKey(int $company,array $rows,?string $cutoff,array $pending):?string
    {
        $pair=array_values(array_filter($rows,static fn(array $row)=>$row['provider']==='Pazarama'));
        if(count($pair)!==2||!$cutoff||!($since=strtotime($cutoff))
            ||(new UpcomingPayoutStore($this->db))->fiesta()!==$company)return null;
        $key=$pair[0]['product_key'];
        $card=$this->db->one('SELECT sku,barcode FROM inventory_products WHERE company_id=? AND product_key=?',[$company,$key]);
        if(!$card||trim($card['barcode']??'')==='')return null;
        $match=null;
        foreach($pair as $row){
            $barcode=$row['remote_id'];
            $proof=json_decode($row['evidence']??'{}',true);
            if($row['product_key']!==$key||$row['sku']!==$card['sku']
                ||$row['listing_key']!==hash('sha256',$barcode)
                ||($proof['identityVerified']??null)!==true||!in_array($proof['skuConfirmed']??null,[1,true],true)
                ||!in_array($proof['saleActive']??null,[true,1,null],true)
                ||($proof['sourceBarcode']??null)!==$barcode)return null;
            foreach([$row['observed_at']??null,$proof['pazaramaSaleCheckedAt']??null] as $stamp){
                if(!is_string($stamp)||($time=strtotime($stamp))===false||$time<$since||$time>time()+300)return null;
            }
            if(strtotime($proof['pazaramaSaleCheckedAt'])>strtotime($row['observed_at']))return null;
            if($barcode===$card['barcode']){
                if($match!==null||ActiveMarketplaceListings::quantity($row)<=0)return null;
                $match=$row['listing_key'];
            }elseif(ActiveMarketplaceListings::quantity($row)!==0||isset($pending[$row['listing_key']]))return null;
        }
        if(!$match)return null;
        $linked=$this->db->one("SELECT COUNT(*) n FROM inventory_listings WHERE company_id=? AND provider='Pazarama'
            AND remote_id NOT LIKE 'order-sku:%' AND (sku=? OR remote_id IN (?,?))",
            [$company,$card['sku'],$pair[0]['remote_id'],$pair[1]['remote_id']]);
        return (int)($linked['n']??0)===2?$match:null;
    }
}

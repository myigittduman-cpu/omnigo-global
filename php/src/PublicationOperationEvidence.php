<?php
declare(strict_types=1);
namespace Omnigo;

/** Display-only history. A successful operation never grants access to another submission. */
final class PublicationOperationEvidence
{
    private const OPERATIONS=[
        'idefix'=>['listing'],
        'koctas'=>['offer'],
        'amazontr'=>['listing','offer'],
        'mediamarkt'=>['listing','offer'],
        'teknosa'=>['listing','offer'],
    ];

    private const TOGGLES=['hepsiburada','pttavm','n11','pazarama','amazontr'];

    public static function read(Database $db,int $company):array
    {
        try{
            if((new UpcomingPayoutStore($db))->fiesta()!==$company||!InventoryWorkflow::enabled($db,$company))return [];
            $versions=[];$result=[];
            $hasPreferences=IntegrationImportSchema::tableAvailable($db,'application_preferences','version');
            foreach(MarketplaceStockJob::CHANNELS as $provider=>$_){
                if($provider==='shopify'||(!$hasPreferences&&isset(MarketplaceStockJob::DIRECT_WRITES[$provider])))continue;
                $version=MarketplaceStockJob::connectionVersion($db,$company,$provider);
                if(!$version||$version<1)continue;
                $versions[$provider]=$version;
                $toggle=in_array($provider,self::TOGGLES,true)?'unverified':'unsupported';
                $result[$provider]=['stock'=>'unverified','price'=>'unverified','open'=>$toggle,'close'=>$toggle];
                if(isset(self::OPERATIONS[$provider]))$result[$provider]+=array_fill_keys(self::OPERATIONS[$provider],'unverified')
                    +['listing'=>'unsupported','offer'=>'unsupported'];
            }
        }catch(\Throwable $error){
            error_log('Publication connection lookup unavailable: '.get_class($error));
            return [];
        }
        if(!$versions)return [];
        foreach(['publications','stock','price','sale'] as $kind){
            try{
                if($kind==='publications')self::publications($db,$company,$versions,$result);
                elseif($kind==='sale')self::sales($db,$company,$versions,$result);
                else self::changes($db,$company,$versions,$result,$kind);
            }catch(\Throwable $error){
                error_log('Publication evidence unavailable for '.$kind.': '.get_class($error));
            }
        }
        return $result;
    }

    private static function publications(Database $db,int $company,array $versions,array &$result):void
    {
        if(!(new MarketplacePublicationQueue($db))->ready())return;
        $where=[];$params=[$company];
        foreach(array_intersect_key($versions,self::OPERATIONS) as $provider=>$version){
            $where[]='(provider=? AND connection_version=?)';
            array_push($params,$provider,$version);
        }
        if(!$where)return;
        $rows=$db->run("SELECT provider,connection_version,barcode,payload,state,receipt FROM marketplace_publications
            WHERE company_id=? AND actor_id>0 AND receipt<>'' AND receipt NOT IN ('catalog-review','catalog-missing','catalog-exists')
            AND (".implode(' OR ',$where).") ORDER BY created DESC,barcode",$params);
        while($row=$rows->fetch()){
            $provider=$row['provider'];
            if(($versions[$provider]??null)!==(int)$row['connection_version'])continue;
            $state=match($row['state']){
                'approved'=>'verified',
                'rejected'=>'rejected',
                'uncertain'=>'uncertain',
                'waiting','action_required','match_waiting','stock_waiting','stock_required'=>'pending',
                default=>null,
            };
            if($state===null)continue;
            try{
                $payload=json_decode($row['payload'],true,64,JSON_THROW_ON_ERROR);
                $operation=is_array($payload)?self::operation($provider,$row,$payload):null;
            }catch(\DomainException|\JsonException|\TypeError){
                continue;
            }
            if($operation===null||!in_array($operation,self::OPERATIONS[$provider],true))continue;
            if($operation==='offer'&&in_array($provider,['teknosa','mediamarkt'],true)&&
                is_array($payload['data']['columns']??null)&&is_string($payload['_catalogReceipt']??null)&&
                preg_match('/^[1-9][0-9]{0,18}$/D',$payload['_catalogReceipt']))
                $result[$provider]['listing']='verified';
            // Keep a confirmed historical success distinct from more recent per-item failures.
            if($state==='verified'||$result[$provider][$operation]==='unverified')$result[$provider][$operation]=$state;
        }
    }

    private static function mutationState(string $state,bool $write,string $message):string
    {
        return match($state){
            'succeeded'=>$write?'verified':'unchanged',
            'queued','waiting','sending','checking','accepted'=>'pending',
            'uncertain'=>'uncertain',
            'rejected'=>'rejected',
            'failed'=>str_contains($message,'reddetti')?'rejected':'failed',
            default=>'unverified',
        };
    }

    /** A matching target without a write receipt is read-back evidence only. */
    private static function changes(Database $db,int $company,array $versions,array &$result,string $kind):void
    {
        $stock=$kind==='stock';
        $table=$stock?'marketplace_stock_requests':'marketplace_price_jobs';
        if(!IntegrationImportSchema::tableAvailable($db,$table,'state'))return;
        $provider='provider';
        if($stock){
            $origin=$db->mysql()?"SUBSTRING_INDEX(SUBSTRING_INDEX(request_id,':',2),':',-1)"
                :"substr(request_id,7,instr(substr(request_id,7),':')-1)";
            $provider="CASE WHEN request_id LIKE 'pilot:%' THEN $origin ELSE 'hepsiburada' END";
        }
        $receipt=$stock?'receipt_id':'receipt';
        $message=$stock?'error':'message';
        // A locally cancelled, never sent price job says nothing about the provider.
        $filter=$stock?'':" AND NOT (state='failed' AND COALESCE(LENGTH(receipt),0)=0 AND HEX(COALESCE(message,''))=HEX(?))";
        $params=$stock?[$company]:[$company,'Kullanıcı isteğiyle fiyat gönderimi durduruldu.'];
        $rows=$db->all("SELECT * FROM (
            SELECT $provider AS channel,request_id,connection_version,state,$receipt AS proof,$message AS reason,
                ROW_NUMBER() OVER (PARTITION BY $provider,connection_version ORDER BY created DESC,
                    CASE WHEN state='succeeded' THEN 1 ELSE 0 END,request_id DESC,listing_key DESC) AS row_num
            FROM $table WHERE company_id=?$filter
        ) AS recent WHERE row_num=1",$params);
        foreach($rows as $row){
            $channel=$row['channel'];
            if(($versions[$channel]??null)!==(int)$row['connection_version'])continue;
            if($stock){
                try{$origin=MarketplaceStockJob::origin($row['request_id'])??'hepsiburada';}
                catch(\DomainException){continue;}
                if($origin!==$channel)continue;
            }
            $sent=trim((string)$row['proof'])!=='';
            $result[$channel][$kind]=self::mutationState($row['state'],$sent,(string)$row['reason']);
        }
    }

    private static function sales(Database $db,int $company,array $versions,array &$result):void
    {
        if(!IntegrationImportSchema::tableAvailable($db,'marketplace_listing_transfers','payload'))return;
        $rows=$db->run("SELECT payload,done FROM marketplace_listing_transfers WHERE company_id=?
            AND JSON_EXTRACT(CASE WHEN JSON_VALID(payload) THEN payload ELSE '{}' END,'$.sale.provider') IS NOT NULL
            ORDER BY created DESC,request_id DESC",[$company]);
        $seen=[];
        while($row=$rows->fetch()){
            $plan=json_decode($row['payload'],true,64);
            $sale=$plan['sale']??null;
            $provider=$sale['provider']??null;
            if(!in_array($provider,self::TOGGLES,true)||!isset($versions[$provider])||
                ($sale['connectionVersion']??null)!==$versions[$provider]||!is_bool($sale['active']??null))continue;
            $kind=$sale['active']?'open':'close';
            if(isset($seen[$provider][$kind]))continue;
            $seen[$provider][$kind]=true;
            $line=$plan['lines'][0]??null;
            if(($line['provider']??null)!==MarketplaceStockJob::CHANNELS[$provider]||count($plan['lines'])!==1)continue;
            $state=$line['state']??'';
            if($state==='succeeded'){
                $detail=$line['details'][0]??null;
                if((int)$row['done']!==1||($detail['kind']??null)!=='sale'||($detail['state']??null)!==$state||
                    empty($sale['sku'])||($detail['sku']??null)!==$sale['sku'])continue;
            }
            // Synchronous providers have no receipt. The worker records the verification window before sending.
            $write=!empty($sale['receipt'])||(in_array($provider,['pttavm','hepsiburada','pazarama'],true)&&
                is_int($sale['verifyUntil']??null)&&$sale['verifyUntil']>0);
            $result[$provider][$kind]=self::mutationState($state,$write,(string)($line['message']??''));
        }
    }

    private static function operation(string $provider,array $row,array $payload):?string
    {
        $receipt=$row['receipt'];
        $barcode=$row['barcode'];
        if(!InventoryCatalog::validGtin($barcode))return null;
        if($provider==='koctas'){
            if(!is_string($payload['matchFingerprint']??null)||!preg_match('/^[0-9a-f]{64}$/D',$payload['matchFingerprint']))return null;
            return self::offerReceipt($receipt,$barcode,$payload,true)?'offer':null;
        }
        if(($payload['barcode']??null)!==$barcode)return null;
        if($provider==='idefix'){
            StockGatewayReceipt::code($payload['vendorStockCode']??null);
            return preg_match('/^[a-zA-Z0-9-]{1,100}$/D',$receipt)?'listing':null;
        }
        $sku=StockGatewayReceipt::code($payload['sku']??null);
        $data=$payload['data']??null;
        if(!is_array($data))return null;
        if($provider==='amazontr'){
            if(!preg_match('/^[a-zA-Z0-9_-]{1,100}$/D',$receipt)||$receipt===($payload['previewId']??null))return null;
            if(($data['requirements']??null)==='LISTING_OFFER_ONLY'){
                AmazonCatalogOfferGrant::fingerprint($payload);
                return 'offer';
            }
            if(($data['requirements']??null)!=='LISTING'||isset($payload['expectedAsin'])||isset($payload['previewId']))return null;
            $identifier=$data['attributes']['externally_assigned_product_identifier'][0]??null;
            return ($identifier['value']??null)===$barcode&&($identifier['marketplace_id']??null)===DirectMarketplaceReadClient::AMAZON_TURKEY
                ?'listing':null;
        }
        $offer=$data['offer']??null;
        if(!is_array($offer)||($offer['shop_sku']??null)!==$sku||($offer['product_id']??null)!==$barcode)return null;
        // Mirakl replaces the import ID with the offer receipt. A catalog hit can skip the import entirely.
        if(str_contains($receipt,'.'))return self::offerReceipt($receipt,$barcode,$offer,false)?'offer':null;
        return $row['state']!=='approved'&&is_array($data['columns']??null)&&preg_match('/^[a-zA-Z0-9_-]{1,100}$/D',$receipt)
            ?'listing':null;
    }

    private static function offerReceipt(string $receipt,string $barcode,array $offer,bool $koctas):bool
    {
        [$id,$quantity]=StockGatewayReceipt::split($receipt);
        StockGatewayReceipt::code($offer['shop_sku']??null);
        return (!$koctas||preg_match('/^[1-9][0-9]{0,18}$/D',$id))&&($offer['product_id_type']??null)==='EAN'&&
            ($offer['product_id']??null)===$barcode&&($offer['quantity']??null)===$quantity;
    }
}

<?php
declare(strict_types=1);
namespace Omnigo;

/** Initial alignment only. Later order movements belong to InventoryCommonStockDispatch. */
final class IdefixStockReconcile
{
    private const LIMIT=5;
    private const PREFIX='pilot:idefix:init-';

    public static function run(Database $db,int $company):array
    {
        $pilot=MarketplaceStockPilot::load();
        if(!(new InventoryCommonStock($db))->enabled($company)||!MarketplaceStockJob::allowed($db,$pilot,$company))
            return ['state'=>'disabled'];
        $version=MarketplaceStockJob::connectionVersion($db,$company,'idefix');
        if(!$version||!IdefixStockGrant::approved($db,$company))return ['state'=>'approval_required'];
        $profile=CustomerSetupSelection::profile($db,$company);
        $aliases=InventoryStockCard::aliases($profile);
        if($aliases===null)return ['state'=>'review'];
        $groups=[];
        $keys=$db->all("SELECT DISTINCT product_key FROM inventory_listings WHERE company_id=? AND provider='idefix'
            AND remote_id NOT LIKE 'order-sku:%' ORDER BY product_key LIMIT 5001",[$company]);
        if(count($keys)>5000)return ['state'=>'review','overflow'=>true];
        foreach($keys as $row){
            $key=$row['product_key'];
            $groups[$aliases[$key]??$key]=true;
        }
        $counts=['aligned'=>0,'verified'=>0,'queued'=>0,'pending'=>0,'review'=>0,'skipped'=>0];
        $queue=new MarketplaceStockQueue($db,new MarketplaceStockPolicy($db),$pilot);
        $actor=null;
        foreach($db->all("SELECT id FROM users WHERE role='admin' ORDER BY id") as $user){
            $actor=MarketplaceStockPolicy::activeOperator($db,$company,(int)$user['id']);
            if($actor)break;
        }
        $attempts=0;
        $submitted=MarketplaceStockSchema::hasSubmissionTiming($db)?'submitted_at':'created,updated';
        foreach(array_chunk(array_keys($groups),100) as $cards){
            $sources=InventoryStockCard::sourceKeys($profile,$cards);
            if(!$sources){$counts['review']+=count($cards);continue;}
            $batches=[];
            foreach(self::snapshots($db,$company,$sources) as $key=>$offers){
                foreach($offers as $id=>$offer)$batches[$aliases[$key]??$key][$id]=$offer+['key'=>$key];
            }
            $in=implode(',',array_fill(0,count($sources),'?'));
            $jobs=$db->all("SELECT product_key,listing_key,request_id,quantity,state,receipt_id,$submitted FROM marketplace_stock_requests
                WHERE company_id=? AND product_key IN ($in) AND (state NOT IN ('failed','succeeded')
                OR (connection_version=? AND request_id LIKE 'pilot:idefix:init-%'))",[$company,...$sources,$version]);
            $blocked=[];$existing=[];
            foreach($jobs as $job){
                $card=$aliases[$job['product_key']]??$job['product_key'];
                if(!in_array($job['state'],['failed','succeeded'],true))$blocked[$card]=true;
                if(str_starts_with($job['request_id'],self::PREFIX))$existing[$job['listing_key']]=$job;
            }
            foreach($db->all("SELECT card_key FROM marketplace_listing_transfers WHERE company_id=? AND done=0 AND card_key IN ($in)",[$company,...$sources]) as $row)
                $blocked[$aliases[$row['card_key']]??$row['card_key']]=true;
            foreach($db->all("SELECT product_key FROM ".InventoryCommonStock::TABLE." WHERE company_id=? AND next_run<>? AND product_key IN ($in)",[$company,PHP_INT_MAX,...$sources]) as $row)
                $blocked[$aliases[$row['product_key']]??$row['product_key']]=true;

            foreach($cards as $card){
                $plan=self::plan($batches[$card]??[]);
                if(isset($plan['state'])){$counts[$plan['state']]++;continue;}
                if(isset($blocked[$card])){$counts['pending']++;continue;}
                $old=$existing[$plan['listingKey']]??null;
                if($plan['quantity']===$plan['sourceQuantity']){
                    $counts['aligned']++;
                    if($old&&self::confirmed($old,$plan))$counts['verified']++;
                    continue;
                }
                if($old||!$actor){$counts['review']++;continue;}
                if($attempts>=self::LIMIT){$counts['pending']++;continue;}
                $common=new InventoryCommonStock($db);
                $stock=$common->pending($company,$card);
                if(!self::consistent($stock,$plan['quantity'])){$counts['review']++;continue;}
                try{
                    $attempts++;
                    $id=self::token($company,$version,$plan,$common->revision($stock));
                    $result=$queue->submit($company,$plan+['provider'=>'idefix','confirmed'=>true,'requestId'=>$id],$actor);
                    $counts[$result['state']==='queued'?'queued':'pending']++;
                }catch(\DomainException|\InvalidArgumentException|\OutOfBoundsException){
                    $counts['review']++;
                }
            }
        }
        $state=$counts['queued']||$counts['pending']?'pending':($counts['review']||!$counts['aligned']?'review':($counts['verified']?'verified':'aligned'));
        return ['state'=>$state]+$counts;
    }

    /** A worker can succeed without posting if its first read already matches. */
    private static function confirmed(array $job,array $plan):bool
    {
        if($job['state']!=='succeeded'||$job['product_key']!==$plan['productKey']
            ||(int)$job['quantity']!==$plan['quantity']||!is_string($job['receipt_id']))return false;
        if(array_key_exists('submitted_at',$job)){
            if((int)$job['submitted_at']<1||(int)$job['submitted_at']>time())return false;
        }else{
            // Legacy workers clear the temporary timestamp on success. Only a posted batch
            // has a receipt, and success on that path requires a matching readback.
            $created=strtotime($job['created']);
            $finished=strtotime($job['updated']);
            if(!$created||!$finished||$finished<$created||$finished>time())return false;
        }
        try{
            [, $quantity]=StockGatewayReceipt::split($job['receipt_id']);
            return $quantity===$plan['quantity'];
        }catch(\DomainException){return false;}
    }

    private static function snapshots(Database $db,int $company,array $keys):array
    {
        return (new InventorySourceStock($db))->forKeys($company,$keys,includeCataloguePresence:true,
            includeVerifiedPazaramaSale:true,preserveListingKeys:true);
    }

    private static function plan(array $offers):array
    {
        $target=null;$peers=[];$unknown=false;
        foreach($offers as $id=>$offer){
            if(!($offer['catalogPresent']??true))continue;
            if($offer['provider']==='idefix'){
                if($target!==null)return ['state'=>'review'];
                $target=$offer+['listingKey'=>substr($id,7)];
            }elseif($offer['saleActive']!==false||($offer['saleState']??'')==='depleted'){
                if($offer['saleActive']===null)$unknown=true;
                $peers[]=$offer;
            }
        }
        if(!$target||$target['saleActive']===false)return ['state'=>'skipped'];
        if($unknown||$target['saleActive']!==true||$target['health']!=='current'||!is_int($target['quantity'])||!$peers)
            return ['state'=>'review'];
        $quantity=InventorySharedStock::calculate($peers,['marketplaceOnly'=>true])['verifiedTotalQuantity'];
        if(!is_int($quantity)||$quantity<0||$quantity>100000000)return ['state'=>'review'];
        return ['productKey'=>$target['key'],'listingKey'=>$target['listingKey'],'quantity'=>$quantity,'sourceQuantity'=>$target['quantity']];
    }

    private static function consistent(?array $stock,int $quantity):bool
    {
        return !$stock||((int)$stock['next_run']===PHP_INT_MAX&&(int)$stock['movement']===0
            &&(!isset($stock['verified_base'])||$stock['verified_base']===$quantity));
    }

    private static function token(int $company,int $version,array $plan,string $revision):string
    {
        return 'init-'.$revision.'-'.substr(hash('sha256',json_encode([$company,$version,$plan],JSON_THROW_ON_ERROR)),0,16);
    }

    /** Recheck store, listing, source consensus and revision before sending, including after network reads. */
    public static function currentWrite(Database $db,int $company,array $job):bool
    {
        $common=new InventoryCommonStock($db);
        if((int)$job['company_id']!==$company||!$common->enabled($company)||!IdefixStockGrant::approved($db,$company))return false;
        $version=MarketplaceStockJob::connectionVersion($db,$company,'idefix');
        if(!$version||$version!==(int)$job['connection_version'])return false;
        $card=InventoryStockCard::primaryKey($db,$company,$job['product_key']);
        $keys=InventoryStockCard::sourceKeys(CustomerSetupSelection::profile($db,$company),[$card]);
        if(!$keys||!in_array($job['product_key'],$keys,true))return false;
        $in=implode(',',array_fill(0,count($keys),'?'));
        if($db->one("SELECT 1 FROM marketplace_listing_transfers WHERE company_id=? AND done=0 AND card_key IN ($in)",[$company,...$keys])
            ||$db->one("SELECT 1 FROM marketplace_stock_requests WHERE company_id=? AND request_id<>?
                AND state NOT IN ('failed','succeeded') AND product_key IN ($in)",[$company,$job['request_id'],...$keys])
            ||$db->one("SELECT 1 FROM ".InventoryCommonStock::TABLE." WHERE company_id=? AND next_run<>? AND product_key IN ($in)",[$company,PHP_INT_MAX,...$keys]))return false;
        $offers=[];
        foreach(self::snapshots($db,$company,$keys) as $key=>$set){
            foreach($set as $id=>$offer)$offers[$id]=$offer+['key'=>$key];
        }
        $plan=self::plan($offers);
        $stock=$common->pending($company,$card);
        return !isset($plan['state'])&&$plan['quantity']===(int)$job['quantity']&&$plan['listingKey']===$job['listing_key']
            &&$plan['productKey']===$job['product_key']&&$plan['sourceQuantity']===(int)$job['source_quantity']
            &&self::consistent($stock,$plan['quantity'])
            &&$job['request_id']==='pilot:idefix:'.self::token($company,$version,$plan,$common->revision($stock));
    }
}

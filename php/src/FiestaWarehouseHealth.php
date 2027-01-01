<?php
declare(strict_types=1);
namespace Omnigo;

/** Selected-store diagnostics only. No marketplace reads, job dispatch, or fallback to archived stock. */
final class FiestaWarehouseHealth
{
    private const EMPTY_CHANNEL=['linked'=>null,'verified'=>null,'pending'=>null,'failed'=>null,'blocked'=>null,'checkedAt'=>null,'permitted'=>null];
    private const VERIFIED_WINDOW=1800;
    private const MAX_JOBS=500;

    private readonly string $storage;

    public function __construct(private Database $db,?string $storage=null)
    {
        $this->storage=$storage??dirname(__DIR__).'/storage';
    }

    public function report(int $company,array $labels,?array $comparison=null):?array
    {
        if(!FiestaWebOrders::matches($company,FiestaWebOrders::PROJECT)||!FiestaParasutCards::protectedStock($this->db,$company))return null;
        $providers=array_intersect_key(array_flip(MarketplaceStockJob::CHANNELS),array_fill_keys($labels,true));
        unset($providers['Shopify']);
        $now=time();
        $result=['state'=>'unavailable','active'=>null,'differences'=>null,'missing'=>null,'checkedAt'=>null,
            'review'=>null,'linked'=>null,'transportEnabled'=>null,'modelEnabled'=>null,'dispatchEnabled'=>null,
            'reservations'=>null,'orderCheckedAt'=>null,
            'bridgeInstalled'=>FiestaParasutBridge::installed($company),
            'watch'=>(new FiestaParasutWatch($this->storage.'/releases/fiesta-parasut-watch.json'))->status($now),
            'channels'=>array_fill_keys(array_values($providers),self::EMPTY_CHANNEL)];
        // Report permission gates separately. Never invoke the transport or fetch channel credentials.
        try{
            $result['transportEnabled']=FiestaParasutStockSync::local($this->db,$now)->enabled();
            $pilot=MarketplaceStockPilot::load();
            $result['modelEnabled']=MarketplaceStockJob::allowed($this->db,$pilot,$company);
            $result['dispatchEnabled']=$result['bridgeInstalled']&&$result['transportEnabled']&&$result['modelEnabled'];
            foreach($providers as $provider){
                $result['channels'][$provider]['permitted']=$result['modelEnabled']
                    &&MarketplaceStockJob::writeScope($this->db,$company,$provider)
                    &&($provider!=='pazarama'||MarketplaceStockJob::pazaramaEnabled($this->db,$pilot,$company))
                    &&($provider!=='idefix'||IdefixStockGrant::parasutApproved($this->db,$company));
            }
        }catch(\Throwable){
            // An unreadable permission stays unknown; warehouse checks remain independent.
        }
        $cipher=new DeliveryCipher($this->storage.'/backup.key');
        try{
            $inventory=new FiestaParasutInventory($this->storage,$cipher);
            if(!$inventory->enabled($company))return $result;
            $snapshot=$inventory->snapshot();
            // Reuse the same comparison as the website card unless a refresh crossed the reads.
            if(($comparison['checkedAt']??null)!==$snapshot['time']){
                $cards=$this->db->all('SELECT p.product_key,p.sku,p.quantity FROM inventory_products p
                    LEFT JOIN inventory_removed_products r ON r.company_id=p.company_id AND r.product_key=p.product_key
                    WHERE p.company_id=? AND r.product_key IS NULL',[$company]);
                $comparison=FiestaWebHealth::compareStock($snapshot,$cards,$now);
            }
            if(($comparison['state']??null)==='unavailable')return $result;
            $result=array_replace($result,array_intersect_key($comparison,array_flip(['state','checkedAt','active','missing','differences'])));
            if(!FiestaParasutInventory::current($snapshot,$now)){
                $result['state']='stale';
                return $result;
            }
            $index=FiestaParasutInventory::skuIndex($snapshot['rows']);
            $review=0;
            foreach($snapshot['rows'] as $card){
                if(!$card['archived']&&(!isset($index[$card['sku']])||FiestaParasutInventory::freeUnits($card,0)===null))++$review;
            }
            $result['review']=$review;
        }catch(\Throwable){
            $result['state']='unavailable';
            return $result;
        }
        try{
            $links=FiestaParasutInventory::links($this->db,$snapshot,array_keys($providers));
            $result['linked']=count($links);
            foreach($providers as $provider)$result['channels'][$provider]['linked']=0;
            foreach($links as $targets){
                foreach($targets as $label=>$_)++$result['channels'][$providers[$label]]['linked'];
            }
        }catch(\Throwable){
            $links=null;
        }
        try{
            $path=$this->storage.'/fiesta-parasut-orders-v1.sqlite';
            if(!is_file($path))return $result;
            $ledger=new \PDO('sqlite:'.$path,null,null,[\PDO::ATTR_ERRMODE=>\PDO::ERRMODE_EXCEPTION,
                \PDO::SQLITE_ATTR_OPEN_FLAGS=>\PDO::SQLITE_OPEN_READONLY,\PDO::ATTR_TIMEOUT=>1]);
            $ledger->beginTransaction();
            try{
                $stock=new FiestaWebStock($this->db,$ledger,$cipher,$snapshot,[],[]);
                $result['reservations']=$stock->reservations();
                $result['orderCheckedAt']=$stock->orderCheckedAt;
                $cutoff=FiestaParasutCards::migrationCutoff($this->db,$company);
                if($cutoff&&$links!==null){
                    $result['channels']=$this->transfers($ledger,$cipher,$stock,$snapshot,$links,$result['channels'],$cutoff,$now);
                }
            }finally{$ledger->rollBack();}
        }catch(\Throwable){
            // Keep other sections available, but never present an unreadable result as zero.
        }
        return $result;
    }

    /** Latest target per card/channel. Only a direct readback matching today's destination and free units counts. */
    private function transfers(\PDO $ledger,DeliveryCipher $cipher,FiestaWebStock $stock,array $snapshot,array $links,
        array $channels,int $cutoff,int $now):array
    {
        $query=$ledger->prepare("SELECT job_key,state,version,payload,updated_at FROM fiesta_parasut_orders
            WHERE company_id=4 AND ((state='syncing' AND updated_at>=?) OR (state='issued' AND updated_at>=?))
            ORDER BY updated_at DESC LIMIT ".(self::MAX_JOBS+1));
        $query->execute([$cutoff,max($cutoff,$now-86400)]);
        $last=[];$count=0;
        while($row=$query->fetch(\PDO::FETCH_ASSOC)){
            if(++$count>self::MAX_JOBS)throw new \RuntimeException('Incomplete transfer window.');
            $job=$cipher->open(4,'fiesta-orders:'.$row['job_key'],$row['payload']);
            if(($job['key']??null)!==$row['job_key']||($job['state']??null)!==$row['state']||
                ($job['version']??null)!==(int)$row['version']||($job['updated']??null)!==(int)$row['updated_at']||
                $job['updated']>$now+60)throw new \RuntimeException('Invalid transfer record.');
            $sync=$job['sync']??null;
            if(!is_array($sync['targets']??null)||!is_bool($sync['enabled']??null)||!is_int($sync['at']??null)||
                $sync['at']>$job['updated'])throw new \RuntimeException('Invalid transfer plan.');
            if($sync['at']<$cutoff)continue;
            foreach($sync['targets'] as $target){
                $provider=$target['provider']??'';
                if(!isset($channels[$provider]))continue;
                $id=$target['product']??'';
                $key=hash('sha256','fiesta:parasut:'.$id);
                $card=$snapshot['rows'][$key]??null;
                if(!$card||$card['archived']||($target['sku']??null)!==$card['sku'])continue;
                $label=MarketplaceStockJob::CHANNELS[$provider];
                $link=$links[$key][$label]??null;
                $state=$target['state']??'';
                $status=match(true){
                    $state==='missing'&&$link===null,$state==='inactive'=>'none',
                    !$sync['enabled']=>'blocked',
                    in_array($state,['uncertain','failed'],true)=>'failed',
                    !$link||$link['listing']!==($target['listing']??null)||$link['remote']!==($target['remote']??null)=>'blocked',
                    in_array($state,['ready','sending','accepted'],true)=>'pending',
                    $state!=='verified'=>'blocked',
                    $sync['at']<max($snapshot['time'],$now-self::VERIFIED_WINDOW)=>'none',
                    !is_int($target['quantity']??null)||$target['quantity']!==FiestaParasutInventory::freeUnits($card,$stock->reservations((string)$id))=>'blocked',
                    default=>'verified'
                };
                $previous=$last[$provider][$key]??null;
                if(!$previous||$sync['at']>$previous[0])$last[$provider][$key]=[$sync['at'],$status,$job['updated']];
                elseif($sync['at']===$previous[0]&&$previous[1]!==$status)$last[$provider][$key][1]='blocked';
            }
        }
        foreach($channels as $provider=>&$channel){
            $channel['verified']=$channel['pending']=$channel['failed']=$channel['blocked']=0;
            foreach($last[$provider]??[] as [, $status,$at]){
                if($status==='none')continue;
                ++$channel[$status];
                $channel['checkedAt']=max($channel['checkedAt']??0,$at);
            }
        }
        unset($channel);
        return $channels;
    }
}

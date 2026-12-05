<?php
declare(strict_types=1);
namespace Omnigo;

/** Fetch one page outside the DB transaction and commit it with its checkpoint. */
final class DirectMarketplaceSyncAdapter implements ScheduledReadAdapter
{
    private const WEEK=604800;
    private int $delay=900;

    public function __construct(
        private Database $db,private DirectMarketplaceStore $store,private string $provider,
        private string $type,private ?DirectMarketplaceReadClient $client=null
    ){}

    public static function stateKey(string $provider,string $type): string
    {
        return 'sync_'.$provider.($type==='stock'?'_stock':'');
    }

    public function nextDelay(): int{return $this->delay;}

    public function syncReadOnly(int $companyId,int $deadline): void
    {
        $this->delay=900;
        $record=$this->store->read($companyId,$this->provider);
        $config=$record['fields']??[];
        if(!isset($config[DirectMarketplaceConnections::PROVIDERS[$this->provider]['fields'][0][0]])
            ||($this->provider==='ciceksepeti'&&($config['environment']??null)!=='production'))throw new SyncFailure(403);
        if($this->type==='orders'&&!RecentOrderSchema::available($this->db))throw new SyncFailure(503);
        $key=self::stateKey($this->provider,$this->type);
        $before=$this->db->one('SELECT id,payload,version FROM records WHERE company_id=? AND kind=?',[$companyId,$key]);
        $state=$before?json_decode($before['payload'],true,64,JSON_THROW_ON_ERROR):[];
        if(($state['connectionVersion']??null)!==$record['version'])$state=['connectionVersion'=>$record['version']];
        $client=$this->client??new DirectMarketplaceReadClient();
        $page=(int)($state['page']??0);
        $cursor=$state['cursor']??null;
        if($this->type==='orders'){
            $through=time()-180;
            $from=$through-self::WEEK;
            if(isset($state['lastThrough'])){
                $last=(int)$state['lastThrough']-300;
                $from=$this->provider==='ciceksepeti'?min($from,$last):$last;
            }
            $start=(int)($state['from']??$from);$end=(int)($state['through']??min($through,$start+self::WEEK));
            $batch=DirectMarketplacePages::orders($this->provider,$client->orders($this->provider,$config,$start,$end,$page,$cursor,$deadline),$page);
            $next=$batch['next'];
            $state['from']=$start;$state['through']=$end;
        }else{
            $batch=DirectMarketplacePages::catalog($this->provider,$client->catalog($this->provider,$config,$page,$cursor,$deadline),$page);
            $next=$batch['next']?($batch['cursor']??($page+1)):null;
        }
        if($next!==null){
            if($page>=10000||($cursor!==null&&$cursor===$next))throw new SyncFailure(422);
            $fingerprint=hash('sha256',json_encode(array_map(static fn($item)=>$item['id']??[
                $item['externalId'],array_column($item['products'],'lineId'),
            ],$batch['items']),JSON_THROW_ON_ERROR));
            if($page>0&&hash_equals($state['fingerprint']??'',$fingerprint))throw new SyncFailure(422);
            $state['fingerprint']=$fingerprint;
            $state['page']=$page+1;$state['cursor']=is_string($next)?$next:null;
            $this->delay=$this->provider==='amazontr'&&$this->type==='orders'?185:60;
        }else{
            if(isset($state['through']))$state['lastThrough']=$state['through'];
            unset($state['page'],$state['cursor'],$state['from'],$state['through'],$state['fingerprint']);
            $state['lastCompletedAt']=gmdate('c');
            $state['watermark']=$state['lastCompletedAt'];
        }
        $this->commit($companyId,$key,$before,$state,$batch['items']);
    }

    private function commit(int $company,string $key,?array $before,array $state,array $items): void
    {
        TransactionRetry::run($this->db,function()use($company,$key,$before,$state,$items){
            if(!$this->db->one('SELECT id FROM companies WHERE id=?'.$this->db->lock(),[$company]))throw new SyncFailure(404);
            $actual=$this->store->read($company,$this->provider);
            $checkpoint=$this->db->one('SELECT id,version FROM records WHERE company_id=? AND kind=?',[$company,$key]);
            if(($actual['version']??null)!==$state['connectionVersion']||($checkpoint['version']??null)!==($before['version']??null))throw new SyncFailure(409);
            if(!CustomerSetupSelection::hasLive($this->db,$company,$this->type==='stock'?'inventory':'orders')
                ||($this->type==='stock'&&!(new InventorySettings($this->db))->marketplaceEnabled($company)))throw new SyncFailure(403);
            if($this->type==='stock'){
                $catalog=new InventoryCatalog($this->db);
                foreach($items as $item)$catalog->ingest($company,DirectMarketplaceTransfers::LABELS[$this->provider],$item);
                if(!isset($state['page']))$this->db->run('UPDATE inventory_catalog_jobs SET last_success=?,error=NULL WHERE company_id=? AND provider=?',[
                    $state['lastCompletedAt'],$company,$this->provider,
                ]);
            }else{
                foreach($items as $order)$this->saveOrder($company,$order);
            }
            $payload=json_encode($state,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
            if($checkpoint)$this->db->run('UPDATE records SET payload=?,updated=?,version=version+1 WHERE id=?',[$payload,gmdate('c'),$checkpoint['id']]);
            else $this->db->run('INSERT INTO records(company_id,kind,payload,updated) VALUES(?,?,?,?)',[$company,$key,$payload,gmdate('c')]);
        });
    }

    private function saveOrder(int $company,array $order): void
    {
        $row=$this->db->one('SELECT id,payload FROM recent_orders WHERE company_id=? AND provider=? AND external_id=?',[
            $company,$this->provider,$order['externalId'],
        ]);
        if($this->provider==='ciceksepeti'){
            $previous=$row?json_decode($row['payload'],true,64,JSON_THROW_ON_ERROR):[];
            $lines=array_replace(array_column($previous['products']??[],null,'lineId'),array_column($order['products'],null,'lineId'));
            if(count($lines)>1000)throw new SyncFailure(422);
            $order['products']=array_values($lines);
            $order['directLineStates']=array_replace($previous['directLineStates']??[],$order['directLineStates']);
            $states=array_unique($order['directLineStates']);
            $order['state']=count($states)===1?reset($states):'MIXED';
        }
        $payload=json_encode($order,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
        if(($row['payload']??null)===$payload)return;
        if($row)$this->db->run('UPDATE recent_orders SET payload=?,updated=? WHERE id=?',[$payload,gmdate('c'),$row['id']]);
        else $this->db->run('INSERT INTO recent_orders(company_id,provider,external_id,payload,updated) VALUES(?,?,?,?,?)',[
            $company,$this->provider,$order['externalId'],$payload,gmdate('c'),
        ]);
    }
}

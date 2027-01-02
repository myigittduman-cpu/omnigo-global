<?php
declare(strict_types=1);
namespace Omnigo;
require_once __DIR__.'/FiestaDepotCatalog.php';

/** Native stock cards keyed by Paraşüt product ID, independent of any historical SKU aliases. */
final class FiestaParasutCards
{
    private const REGISTRY='fiesta-parasut-native:v1';
    private const QUEUE_ARCHIVE='fiesta-parasut-archive:v1';

    public function __construct(private Database $db,private DeliveryCipher $cipher){}

    public static function trial(int $company):bool
    {
        return $company===4&&FiestaParasutBridge::installed(4)
            &&is_file(dirname(__DIR__).'/storage/fiesta-parasut-inventory-v2.enc');
    }

    /** Loss of a local snapshot or bridge must never reverse a committed stock migration. */
    public static function protectedStock(Database $db,int $company):bool
    {
        if($company!==4)return false;
        try{
            if(self::trial($company))return true;
            // Only the existence of either durable marker matters, even with a damaged payload.
            return $db->one('SELECT 1 FROM application_preferences WHERE preference_key IN (?,?) LIMIT 1',
                [hash('sha256',self::REGISTRY),hash('sha256',self::QUEUE_ARCHIVE)])!==null;
        }catch(\Throwable){
            // An unverifiable source cannot authorize a second stock writer.
            return true;
        }
    }

    /** UTC seconds of the one-time archive. Null means unmanaged, zero means no trustworthy cutoff. */
    public static function migrationCutoff(Database $db,int $company):?int
    {
        if(!self::protectedStock($db,$company))return null;
        try{
            $row=$db->one('SELECT updated FROM application_preferences WHERE preference_key=?',[hash('sha256',self::QUEUE_ARCHIVE)]);
            $stamp=filter_var($row['updated']??null,FILTER_VALIDATE_INT);
            return $stamp!==false&&$stamp>0&&$stamp<=time()?$stamp:0;
        }catch(\Throwable){
            return 0;
        }
    }

    public static function requireLegacyWrites(Database $db,int $company):void
    {
        if(self::protectedStock($db,$company))throw new \DomainException('Fiesta stok kartları Paraşüt ana deposundan yönetiliyor.');
    }

    private function record(string $scope,bool $lock=false):?array
    {
        $value=$this->db->one('SELECT preference_value FROM application_preferences WHERE preference_key=?'.($lock?$this->db->lock():''),
            [hash('sha256',$scope)]);
        return $value?$this->cipher->open(4,$scope,$value['preference_value']):null;
    }

    private function save(string $scope,array $value,bool $existing=false):void
    {
        $payload=$this->cipher->seal(4,$scope,$value);
        $key=hash('sha256',$scope);
        if($existing)$this->db->run('UPDATE application_preferences SET preference_value=?,version=version+1,updated=? WHERE preference_key=?',[$payload,time(),$key]);
        else $this->db->run('INSERT INTO application_preferences(preference_key,preference_value,version,updated) VALUES(?,?,1,?)',[$key,$payload,time()]);
        if($this->record($scope)!==$value)throw new CommerceFailure('Kart kaydı doğrulanamadı.');
    }

    private function insertBatch(string $statement,array $rows):void
    {
        foreach(array_chunk($rows,80) as $chunk){
            $row='('.implode(',',array_fill(0,count($chunk[0]),'?')).')';
            $result=$this->db->run($statement.implode(',',array_fill(0,count($chunk),$row)),array_merge(...$chunk));
            if($result->rowCount()!==count($chunk))throw new CommerceFailure('Kart grubu yazılamadı.');
        }
    }

    private function archiveQueue(string $at):int
    {
        $lock=$this->db->lock();
        if($this->db->one("SELECT 1 FROM marketplace_stock_requests WHERE company_id=4 AND (lease_until>? OR state IN ('queued','sending','accepted')) LIMIT 1".$lock,[time()])
            ||$this->db->one('SELECT 1 FROM marketplace_listing_transfers WHERE company_id=4 AND done=0 LIMIT 1'.$lock))
            throw new CommerceFailure('Devam eden aktarım kontrol edilmeli.');
        $queue=$this->db->all('SELECT * FROM inventory_marketplace_stock_sync WHERE company_id=4 ORDER BY product_key'.$lock);
        $details=[];
        if($queue){
            $keys=array_map(static fn(array $r):string=>hash('sha256','inventory-common-stock:4:'.$r['product_key']),$queue);
            $slots=implode(',',array_fill(0,count($keys),'?'));
            $details=$this->db->all("SELECT * FROM application_preferences WHERE preference_key IN ($slots)".$lock,$keys);
        }
        $this->save(self::QUEUE_ARCHIVE,['company'=>4,'time'=>$at,'queue'=>$queue,'details'=>$details]);
        // Remove only the rows locked and verified in the encrypted archive in this same transaction.
        if($this->db->run('DELETE FROM inventory_marketplace_stock_sync WHERE company_id=4')->rowCount()!==count($queue))
            throw new CommerceFailure('Eski kuyruk değişti.');
        return count($queue);
    }

    public function synchronize(array $snapshot,bool $initialize=false):array
    {
        $stamp=$snapshot['time']??null;
        if(!FiestaParasutInventory::current($snapshot,time()))throw new CommerceFailure('Güncel ve tam bir ana depo okuması gerekiyor.');
        $warehouse=FiestaParasutCatalogPlan::id($snapshot['warehouse']??null);
        try{
            return $this->db->transaction(function()use($snapshot,$stamp,$warehouse,$initialize):array{
                $lock=$this->db->lock();
                $this->db->one('SELECT company_id FROM inventory_jobs WHERE company_id=4'.$lock);
                if(!$this->db->one('SELECT id FROM companies WHERE id=4'.$lock))throw new CommerceFailure('Fiesta mağazası bulunamadı.');
                if(!empty($snapshot['multi'])){
                    $latest=FiestaParasutInventory::local()->snapshot();
                    if($latest['time']!==$stamp||($latest['editId']??null)!==($snapshot['editId']??null))
                        throw new CommerceFailure('Ana depo okuması yenilendi. Güncel eşitlemeyi bekleyin.');
                }
                $registry=$this->record(self::REGISTRY,true);
                if(!$registry&&!$initialize)throw new CommerceFailure('İlk aktarım tamamlanmamış.');
                if($registry&&($registry['warehouse']!==$warehouse||$registry['time']>$stamp||(count($snapshot['rows'])<count($registry['active'])*0.8&&!FiestaDepotCatalog::cutover($snapshot,$registry['active']))))
                    throw new CommerceFailure('Ana depo veya kart sayısında beklenmedik değişiklik var.');
                if($this->db->one("SELECT 1 FROM inventory_commands WHERE company_id=4 AND state='pending' LIMIT 1".$lock)
                   ||$this->db->one("SELECT 1 FROM inventory_links WHERE company_id=4 AND state='pending' LIMIT 1".$lock))
                    throw new CommerceFailure('Bekleyen kart işlemi var.');
                $now=gmdate('c',$stamp);
                $queueCount=$registry?$registry['queueCount']:$this->archiveQueue($now);
                $existing=array_column($this->db->all('SELECT * FROM inventory_products WHERE company_id=4 ORDER BY product_key'.$lock),null,'product_key');
                $removed=array_fill_keys(array_column($this->db->all('SELECT product_key FROM inventory_removed_products WHERE company_id=4'.$lock),'product_key'),true);
                $new=$journal=$archive=$active=$restore=[];
                $owned=$registry['owned']??[];
                $changed=0;
                foreach($snapshot['rows'] as $key=>$item){
                    $id=FiestaParasutCatalogPlan::id($item['parasutId']??null);
                    if($key!==hash('sha256','fiesta:parasut:'.$id)||$key!==$item['key']||mb_strlen($item['title'])>500
                        ||mb_strlen($item['sku'])>180||mb_strlen($item['barcode'])>32
                        ||(isset($existing[$key])&&($owned[$key]??null)!==$id))throw new CommerceFailure('Ürün kimliği veya alan uzunluğu geçersiz.');
                    $qty=$item['quantity'];
                    if($qty!==null&&(!is_int($qty)||abs($qty)>1000000000))throw new CommerceFailure('Geçersiz stok miktarı.');
                    $owned[$key]=$active[$key]=$id;
                    $old=$existing[$key]??null;
                    $prev=isset($old['quantity'])?(int)$old['quantity']:null;
                    if(isset($removed[$key]))$restore[]=$key;
                    if(!$old){
                        $new[]=[4,$key,$item['title'],$item['sku'],$item['barcode'],'',$qty,$qty===null?null:$now,1,$now];
                    }elseif($qty!==$prev||$item['sku']!==$old['sku']||$item['title']!==$old['title']||$item['barcode']!==$old['barcode']){
                        $this->db->run('UPDATE inventory_products SET title=?,sku=?,barcode=?,quantity=?,baseline_at=?,version=version+1,updated=? WHERE company_id=4 AND product_key=?',
                            [$item['title'],$item['sku'],$item['barcode'],$qty,$qty===null?null:$now,$now,$key]);
                        ++$changed;
                    }
                    if($qty!==null&&$qty!==$prev){
                        $event=hash('sha256','parasut:4:'.$stamp.':'.$key.':'.($old['version']??0));
                        $journal[]=[4,$event,$key,'parasut_snapshot',$qty-($prev??0),$qty,$event,null,'Paraşüt · ANA DEPO',$now];
                    }
                }
                foreach($existing as $key=>$old)if(!isset($active[$key])&&!isset($removed[$key]))$archive[]=[4,$key,$now,0];
                $this->insertBatch('INSERT INTO inventory_removed_products(company_id,product_key,removed_at,actor_id) VALUES ',$archive);
                if($restore){
                    $slots=implode(',',array_fill(0,count($restore),'?'));
                    $this->db->run("DELETE FROM inventory_removed_products WHERE company_id=4 AND product_key IN ($slots)",$restore);
                }
                $this->insertBatch('INSERT INTO inventory_products(company_id,product_key,title,sku,barcode,image_url,quantity,baseline_at,version,updated) VALUES ',$new);
                $this->insertBatch('INSERT INTO inventory_ledger(company_id,event_key,product_key,kind,delta,quantity_after,request_hash,actor_id,note,created) VALUES ',$journal);
                $this->db->run("UPDATE inventory_alerts SET state='suppressed' WHERE company_id=4 AND state='pending' AND product_key IN (SELECT product_key FROM inventory_removed_products WHERE company_id=4)");
                $current=$this->db->all('SELECT p.product_key,p.sku,p.title,p.barcode,p.quantity FROM inventory_products p LEFT JOIN inventory_removed_products r ON r.company_id=p.company_id AND r.product_key=p.product_key WHERE p.company_id=4 AND r.product_key IS NULL');
                if(count($current)!==count($active))throw new CommerceFailure('Etkin stok kartı sayısı uyuşmuyor.');
                foreach($current as $row){
                    $item=$snapshot['rows'][$row['product_key']]??null;
                    if(!$item||$item['sku']!==$row['sku']||$item['title']!==$row['title']||$item['barcode']!==$row['barcode']||
                       $item['quantity']!==($row['quantity']===null?null:(int)$row['quantity']))throw new CommerceFailure('Kartlar ana depo ile uyuşmuyor.');
                }
                $state=['company'=>4,'warehouse'=>$warehouse,'time'=>$stamp,'queueCount'=>$queueCount,'owned'=>$owned,'active'=>$active];
                if($state!==$registry)$this->save(self::REGISTRY,$state,$registry!==null);
                if(!empty($snapshot['multi'])){
                    FiestaDepotCatalog::mirror($this->db,$snapshot);
                    FiestaChannels::observe($this->db,$snapshot);
                }
                return ['active'=>count($current),'new'=>count($new),'updated'=>$changed,'archived'=>count($archive),'archivedQueue'=>$queueCount,'movements'=>count($journal)];
            });
        }catch(CommerceFailure $e){throw $e;}
        catch(\Throwable $error){throw new \RuntimeException('Stok kartı geçişi geri alındı.',0,$error);}
    }
}

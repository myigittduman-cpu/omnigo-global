<?php
declare(strict_types=1);
namespace Omnigo;
require_once __DIR__.'/FiestaDepotCatalog.php';

/** This read model is isolated from historical marketplace cards and orders. */
final class FiestaParasutInventory
{
    public const SCOPE='fiesta:parasut:inventory:v2';
    public const INTERVAL=7200;
    private const FILE='fiesta-parasut-inventory-v2.enc';

    public function __construct(private string $storage,private DeliveryCipher $cipher){}

    public static function local():self
    {
        $dir=dirname(__DIR__).'/storage';
        return new self($dir,new DeliveryCipher($dir.'/backup.key'));
    }

    public function enabled(int $company):bool
    {
        return $company===4&&is_file($this->storage.'/'.self::FILE);
    }

    public function snapshot():array
    {
        try{
            $sealed=file_get_contents($this->storage.'/'.self::FILE);
            if(!is_string($sealed)||$sealed==='')throw new \RuntimeException();
            $snapshot=$this->cipher->open(4,self::SCOPE,$sealed);
            if(($snapshot['company']??null)!==4||empty($snapshot['rows'])||!is_int($snapshot['time']??null))throw new \RuntimeException();
            return $snapshot;
        }catch(\Throwable){throw new CommerceFailure('Paraşüt ana depo kaydı doğrulanamadı.');}
    }

    /** Single freshness window for the warehouse, the storefront and the billing worker. */
    public static function current(array $snapshot,int $now):bool
    {
        $at=$snapshot['time']??null;
        return ($snapshot['company']??null)===4&&is_int($at)&&$at>0&&$at<=$now+60
            &&$at>$now-self::INTERVAL-1800&&!empty($snapshot['rows'])
            &&count($snapshot['rows'])===($snapshot['stats']['total']??null);
    }

    /** Physical stock never includes a local deduction. Only sellable stock subtracts holds. */
    public static function freeUnits(array $card,int $held):?int
    {
        $quantity=$card['quantity']??null;
        if(($card['archived']??null)!==false||($card['inWarehouse']??null)!==true||
           ($card['reasons']??null)!==[]||!is_int($quantity)||$quantity<0||
           $quantity!==($card['available']??null)||$held<0)return null;
        return max(0,$quantity-$held);
    }

    /** Only an authenticated management read for the enrolled project may receive this projection. */
    public function management(int $company,string $project,array $user,?Database $db=null):array
    {
        if(!FiestaWebOrders::matches($company,$project))return [];
        if(($user['role']??null)!=='admin'&&!(($user['role']??null)==='client'
            &&(int)($user['company_id']??0)===$company&&($user['websiteSessionCompany']??null)===$company))return [];
        $view=['current'=>false,'checkedAt'=>null,'rows'=>[]];
        try{
            if(!$this->enabled($company))return ['mainWarehouse'=>$view];
            $snapshot=$this->snapshot();
            if(!empty($snapshot['multi']))return ['mainWarehouse'=>FiestaDepotCatalog::view($snapshot,$user,$db?FiestaWebPrice::listing($db,$snapshot):[])];
            $current=self::current($snapshot,time());
            $rows=[];
            foreach($snapshot['rows'] as $row){
                $rows[]=['sku'=>$row['sku'],'name'=>$row['title'],'archived'=>$row['archived'],
                    'quantity'=>$current?$row['quantity']:null,'review'=>!$current||!empty($row['reasons'])];
            }
            $view=['current'=>$current,'checkedAt'=>gmdate('c',$snapshot['time']),'rows'=>$rows];
        }catch(\Throwable){
            error_log('Main warehouse management view unavailable.');
        }
        return ['mainWarehouse'=>$view];
    }

    /** Never infer a warehouse ID from an old alias, a title, or the position of an offer. */
    public static function skuIndex(array $rows):array
    {
        $index=$codes=[];
        foreach($rows as $key=>$card){
            $sku=trim($card['sku']);
            if($sku==='')continue;
            $code=InventoryLiveSkuIdentity::normalize($sku);
            if($code==='')continue;
            if(isset($codes[$code])){
                $index[$codes[$code]]=null;
                $index[$sku]=null;
                continue;
            }
            $codes[$code]=$sku;
            $index[$sku]=$card['archived']?null:$key;
        }
        return $index;
    }

    public static function matchesOffer(array $card,array $row,array $evidence):bool
    {
        if($card['archived']||$card['sku']===''||$card['sku']!==($row['sku']??null)||
           !in_array($evidence['identityVerified']??null,[true,1],true)||
           !in_array($evidence['skuConfirmed']??null,[true,1],true)||
           !empty($evidence['deleted'])||!empty($evidence['catalogRemoved'])||
           empty($row['remote_id'])||str_starts_with($row['remote_id'],'order-sku:'))return false;
        foreach(['barcode','sourceBarcode'] as $field){
            if(!empty($card['barcode'])&&!empty($evidence[$field])&&trim((string)$evidence[$field])!==$card['barcode'])return false;
        }
        return true;
    }

    /** Bind existing remote addresses only. A matching row is never a source for stock or prices. */
    public static function links(Database $db,array $snapshot,array $providers,?array $keys=null):array
    {
        if(!$providers||!self::current($snapshot,time()))return [];
        $index=self::skuIndex($snapshot['rows']);
        $enabled=array_fill_keys($providers,true);
        $matched=$seen=[];
        $params=[];$scope='';
        if($keys!==null){
            $params=array_values(array_diff(array_column(array_intersect_key($snapshot['rows'],array_fill_keys($keys,true)),'sku'),['']));
            if(!$params)return [];
            $scope=' AND sku IN ('.implode(',',array_fill(0,count($params),'?')).')';
        }
        try{
            $rows=$db->run("SELECT provider,sku,listing_key,remote_id,evidence FROM inventory_listings
                WHERE company_id=4 AND sku<>'' AND remote_id<>'' AND remote_id NOT LIKE 'order-sku:%' $scope",$params);
            while($row=$rows->fetch()){
                $provider=$row['provider'];
                $key=$index[$row['sku']]??null;
                if($key===null||!isset($enabled[$provider]))continue;
                $evidence=json_decode((string)$row['evidence'],true,48);
                if(isset($seen[$key][$provider])){
                    unset($matched[$key][$provider]);
                    continue;
                }
                $seen[$key][$provider]=true;
                if(!is_array($evidence)||!$row['listing_key']||
                   !self::matchesOffer($snapshot['rows'][$key],$row,$evidence))continue;
                $matched[$key][$provider]=['sku'=>$row['sku'],'remote'=>$row['remote_id'],'listing'=>$row['listing_key']];
            }
        }catch(\Throwable){
            throw new CommerceFailure('Ana depo kanal eşleşmeleri okunamadı.');
        }
        return array_filter($matched);
    }

    public static function build(array $products,array $levels,array $warehouses,int $at):array
    {
        $main=FiestaParasutCatalogPlan::mainWarehouse(FiestaParasutCatalogPlan::complete($warehouses));
        $items=array_column(FiestaParasutCatalogPlan::complete($products),null,'id');
        $active=array_filter($items,static fn(array $row):bool=>($row['archived']??null)===false);
        if(!$active)throw new CommerceFailure('Etkin ürün listesi doğrulanamadı.');
        $items=$active;
        $counts=$stock=$rows=$stats=$prices=[];
        foreach(FiestaParasutCatalogPlan::complete($levels) as $entry){
            $id=FiestaParasutCatalogPlan::id($entry['product']??null);
            if(($entry['warehouse']??null)!==$main||array_key_exists($id,$stock))throw new CommerceFailure('Ana depo stok satırı tekil değil.');
            $stock[$id]=$entry['quantity']??null;
            $related=$entry['card']??null;
            if($related!==null&&(!is_array($related)||($related['id']??null)!==$id))
                throw new CommerceFailure('Ana depo satırı başka bir ürüne ait.');
            if(!isset($items[$id])){
                if(!$related||!is_bool($related['archived']??null))throw new CommerceFailure('Ana depodaki ek kartın bilgileri eksik.');
                $items[$id]=$related;
            }elseif($related&&($related['archived']??null)!==false){
                throw new CommerceFailure('Okuma sırasında ürünün arşiv durumu değişti.');
            }
        }
        $entryIds=array_fill_keys(array_keys($stock),true);
        foreach($items as $row){
            $code=mb_strtoupper(trim($row['code']??''));
            $counts[$code]=($counts[$code]??0)+1;
        }
        $stats=['positive'=>0,'zero'=>0,'negative'=>0,'missing'=>0,'units'=>0,'issues'=>0,'matchedLevels'=>0,'archived'=>0,'archivedUnits'=>0];
        foreach($items as $item){
            $id=FiestaParasutCatalogPlan::id($item['id']);
            $sku=trim($item['code']??'');$norm=mb_strtoupper($sku);$qty=$stock[$id]??null;
            if(!is_int($qty))$qty=null;
            if(array_key_exists($id,$stock))$stats['matchedLevels']++;
            unset($stock[$id]);
            $stats[match(true){$qty===null=>'missing',$qty<0=>'negative',$qty===0=>'zero',default=>'positive'}]++;
            $stats['units']+=max(0,$qty??0);
            $issues=[];
            if(!is_string($item['name']??null)||trim($item['name'])==='')throw new CommerceFailure('Ürün adı okunamadı.');
            if($item['archived']){
                $issues[]='Paraşüt’te arşivli';
                ++$stats['archived'];
                $stats['archivedUnits']+=max(0,$qty??0);
            }
            if($sku==='')$issues[]='Stok kodu boş';
            elseif($counts[$norm]!==1)$issues[]='Stok kodu tekrarlı';
            if(($item['tracked']??null)!==true)$issues[]='Stok takibi kapalı';
            if($qty===null)$issues[]='Ana depoda miktar doğrulanamadı';
            elseif($qty<0)$issues[]='Negatif stok';
            if($norm==='FA113430046')$issues[]='Satış engeli';
            if($norm==='FA40109235'&&$qty!==0)$issues[]='Fiziksel sayım kontrolü';
            if($issues)$stats['issues']++;
            $key=hash('sha256','fiesta:parasut:'.$id);
            $money=static fn(mixed $n):?int=>is_int($n)&&$n>0&&$n<=999999999?$n:null;
            $prices[$key]=['purchaseCents'=>$money($item['purchaseCents']??null),'saleCents'=>$money($item['saleCents']??null)];
            $rows[$key]=['key'=>$key,'parasutId'=>$id,'sku'=>$sku,'title'=>$item['name'],'barcode'=>(string)($item['barcode']??''),
                'archived'=>$item['archived'],'inWarehouse'=>isset($entryIds[$id]),'unit'=>$item['unit']??'','vat'=>$item['vat']??null,'quantity'=>$qty,'reasons'=>$issues,'available'=>$issues?0:$qty];
        }
        if(!$rows||!$stats['matchedLevels'])throw new CommerceFailure('Ana depo ve ürün listesi eşleşmedi.');
        $stats['unlistedLevels']=count($stock);
        $stats['total']=count($rows);
        $depot=array_intersect_key($prices,array_filter($rows,static fn($row)=>$row['inWarehouse']));
        $stats['purchasePrices']=count(array_filter(array_column($depot,'purchaseCents')));
        $stats['salePrices']=count(array_filter(array_column($depot,'saleCents')));
        $stats['bothPrices']=count(array_filter($depot,static fn($p)=>$p['purchaseCents']&&$p['saleCents']));
        return ['company'=>4,'time'=>$at,'warehouse'=>$main,'rows'=>$rows,'stats'=>$stats,'prices'=>$prices];
    }

    private static function pages(FiestaParasutBridge $client,string $resource):array
    {
        $list=[];$last=1;
        for($i=1;$i<=$last;$i++){
            usleep(1400000);
            try{$page=$client->page($resource,$i);}
            catch(CommerceFailure $failure){
                if(!$failure->retry&&$failure->status!==400)throw $failure;
                sleep($failure->status===429?30:3);
                $page=$client->page($resource,$i);
            }
            if($i===1)$last=$page['pages'];
            if($last<1||$last>40||$page['pages']!==$last)throw new CommerceFailure('Paraşüt sayfa sayısı değişti.');
            $list[]=$page;
        }
        return $list;
    }

    public function sync(FiestaParasutBridge $client,?int $changedSnapshot=null):array
    {
        $path=$this->storage.'/'.self::FILE;
        $handle=fopen($path.'.lock','c');
        if(!$handle)throw new CommerceFailure('Okuma kilidi oluşturulamadı.');
        $tmp=null;
        try{
            if(!flock($handle,LOCK_EX|LOCK_NB))throw new CommerceFailure('Başka bir okuma çalışıyor.');
            $prior=$this->enabled(4)?$this->snapshot():null;
            // A newer full scan supersedes any pending change signal.
            if($changedSnapshot!==null&&(!$prior||$changedSnapshot!==$prior['time']))throw new CommerceFailure('Depo kaydı değişti.');
            if($changedSnapshot===null&&$prior&&isset($prior['stats']['archived'],$prior['prices'])&&$prior['time']>time()-self::INTERVAL+(!empty($prior['multi'])?1500:300))return $prior['stats'];
            $status=$client->status();
            if(!$status['offline'])throw new CommerceFailure('Çevrimdışı erişimi kontrol edin.');
            $depots=self::pages($client,'warehouses');
            if(!empty($prior['multi']))$snapshot=FiestaDepotCatalog::fetch($client,$depots,$prior);
            else{
                $products=self::pages($client,'products');
                $levels=self::pages($client,'mainLevels');
                $snapshot=self::build($products,$levels,$depots,time());
            }
            if($prior&&($snapshot['warehouse']!==$prior['warehouse']||count($snapshot['rows'])<count($prior['rows'])*0.8))
                throw new CommerceFailure('Kaynak depo veya ürün sayısı kontrol gerektiriyor.');
            $value=$this->cipher->seal(4,self::SCOPE,$snapshot);
            $tmp=tempnam($this->storage,'fa-cards-');
            if(!$tmp||!chmod($tmp,0600)||file_put_contents($tmp,$value,LOCK_EX)!==strlen($value)
                ||$this->cipher->open(4,self::SCOPE,(string)file_get_contents($tmp))!==$snapshot||!rename($tmp,$path))
                throw new CommerceFailure('Ana depo kaydı doğrulanamadı.');
            $tmp=null;
            return $snapshot['stats'];
        }catch(CommerceFailure $e){throw $e;}
        catch(\Throwable){throw new CommerceFailure('Ana depo okuması tamamlanamadı.');}
        finally{
            if($tmp&&is_file($tmp))unlink($tmp);
            flock($handle,LOCK_UN);fclose($handle);
        }
    }

    /** The editor owns the exclusive snapshot lock. Partial edits never extend the full scan lifetime. */
    public function storeVerified(array $snapshot,mixed $lock):void
    {
        $path=$this->storage.'/'.self::FILE;
        if(!is_resource($lock)||stream_get_meta_data($lock)['uri']!==$path.'.lock'||!flock($lock,LOCK_EX|LOCK_NB)
            ||!self::current($snapshot,time()))throw new CommerceFailure('Depo güncellemesi kilitlenemedi.');
        $tmp=tempnam($this->storage,'fa-update-');
        if(!$tmp)throw new CommerceFailure('Geçici kayıt oluşturulamadı.');
        try{
            $sealed=$this->cipher->seal(4,self::SCOPE,$snapshot);
            if(!chmod($tmp,0600)||file_put_contents($tmp,$sealed,LOCK_EX)!==strlen($sealed)
                ||$this->cipher->open(4,self::SCOPE,(string)file_get_contents($tmp))!==$snapshot||!rename($tmp,$path))
                throw new CommerceFailure('Ana depo güncellemesi doğrulanamadı.');
        }finally{if(is_file($tmp))unlink($tmp);}
    }

    public function listing(int $company,array $input,bool $viewPurchase=false):array
    {
        if(!$this->enabled($company))throw new \DomainException('Mağazaya erişilemiyor.');
        $snapshot=$this->snapshot();
        $aged=!self::current($snapshot,time());
        $filter=in_array($input['filter']??null,['depleted','all','review','archived','warehouse','missing','negative'],true)?$input['filter']:'stocked';
        $term=mb_strtoupper(trim((string)($input['query']??'')));
        $sort=InventorySort::name((string)($input['sort']??'stable'));
        $size=TablePageSize::resolve((int)($input['pageSize']??10),10);
        $rows=[];
        foreach($snapshot['rows'] as $entry){
            if(!empty($snapshot['multi'])){
                $entry['depots']=[];
                foreach($entry['levels'] as $id=>$qty)if((string)$id!==$snapshot['warehouse'])$entry['depots'][]=['name'=>$snapshot['warehouses'][$id],'quantity'=>$aged?null:$qty];
                if($viewPurchase){$entry['purchase']=$entry['master']['purchase'];$entry['purchaseUnit']=$entry['master']['purchaseUnit'];}
                $entry['group']=$entry['master']['group'];$entry['sale']=$entry['master']['sale'];$entry['saleUnit']=$entry['master']['saleUnit'];
                unset($entry['master'],$entry['webKey'],$entry['levels'],$entry['depotTotal']);
            }
            if($aged){$entry['quantity']=null;$entry['available']=0;$entry['reasons'][]='Ana depo güncellenemedi';}
            $quantity=$entry['quantity'];
            if(($filter==='archived'&&empty($entry['archived']))||($filter==='warehouse'&&empty($entry['inWarehouse']))||($filter==='missing'&&$quantity!==null))continue;
            if($filter==='negative'&&($quantity??0)>=0)continue;
            if($filter==='review'&&!$entry['reasons']||$filter==='stocked'&&($quantity??0)<=0||$filter==='depleted'&&$quantity!==0)continue;
            if($term!==''&&!str_contains(mb_strtoupper(implode(' ',[$entry['sku'],$entry['barcode'],$entry['title'],$entry['parasutId'],$entry['group']??'',implode(' ',array_column($entry['depots']??[],'name'))])),$term))continue;
            $rows[]=$entry;
        }
        $by=in_array($sort,['name_asc','name_desc'],true)?'title':'sku';
        $order=$sort==='name_desc'?-1:1;
        usort($rows,static fn($a,$b)=>$order*strnatcasecmp($a[$by],$b[$by])?:strcmp($a['parasutId'],$b['parasutId']));
        $total=count($rows);$page=max(0,min((int)($input['page']??0),(int)ceil($total/$size)-1));
        $items=[];
        foreach(array_slice($rows,$page*$size,$size) as $row){
            $items[]=$row+['stockQuantity'=>$row['quantity'],'marketplaceQuantity'=>null,'verifiedTotalQuantity'=>null,
                'totalQuantity'=>$row['quantity'],'pending'=>true,'listedOn'=>[],'marketplaceStocks'=>[],'marketplaceIdentifiers'=>[],
                'markets'=>[],'updated'=>gmdate('c',$snapshot['time']),'version'=>0,'imageUrl'=>''];
        }
        return ['parasut'=>['warehouse'=>'ANA DEPO','aged'=>$aged,'stats'=>$snapshot['stats'],'readOnly'=>true],
          'settings'=>['mode'=>'parasut','marketplaceStockReadOnly'=>true],'categories'=>[],'providers'=>[],'catalogs'=>[],
          'sync'=>['enabled'=>true,'lastSuccess'=>gmdate('c',$snapshot['time']),'error'=>null],
          'items'=>$items,'page'=>$page,'pageSize'=>$size,'total'=>$total,'filter'=>$filter,'category'=>'',
          'pendingProducts'=>[],'issues'=>0,'pendingSkuListings'=>0,'skuOnly'=>false,'countListEnabled'=>false];
    }
}

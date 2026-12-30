<?php
declare(strict_types=1);
namespace Omnigo;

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
            if($changedSnapshot===null&&$prior&&isset($prior['stats']['archived'],$prior['prices'])&&$prior['time']>time()-self::INTERVAL+300)return $prior['stats'];
            $status=$client->status();
            if(!$status['offline'])throw new CommerceFailure('Çevrimdışı erişimi kontrol edin.');
            $depots=self::pages($client,'warehouses');
            $products=self::pages($client,'products');
            $levels=self::pages($client,'mainLevels');
            $snapshot=self::build($products,$levels,$depots,time());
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

    public function listing(int $company,array $input):array
    {
        if(!$this->enabled($company))throw new \DomainException('Mağazaya erişilemiyor.');
        $snapshot=$this->snapshot();
        $aged=time()-$snapshot['time']>self::INTERVAL+1800;
        $filter=in_array($input['filter']??null,['depleted','all','review','archived','warehouse','missing'],true)?$input['filter']:'stocked';
        $term=mb_strtoupper(trim((string)($input['query']??'')));
        $sort=InventorySort::name((string)($input['sort']??'stable'));
        $size=TablePageSize::resolve((int)($input['pageSize']??10),10);
        $rows=[];
        foreach($snapshot['rows'] as $entry){
            $quantity=$entry['quantity'];
            if(($filter==='archived'&&empty($entry['archived']))||($filter==='warehouse'&&empty($entry['inWarehouse']))||($filter==='missing'&&$quantity!==null))continue;
            if($filter==='review'&&!$entry['reasons']||$filter==='stocked'&&($quantity??0)<=0||$filter==='depleted'&&$quantity!==0)continue;
            if($term!==''&&!str_contains(mb_strtoupper(implode(' ',[$entry['sku'],$entry['barcode'],$entry['title'],$entry['parasutId']])),$term))continue;
            if($aged)$entry['available']=0;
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

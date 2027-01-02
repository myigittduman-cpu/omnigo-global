<?php
declare(strict_types=1);
namespace Omnigo;

/** Read a verified warehouse snapshot and subtract active reservations once per order. */
final class FiestaWebStock
{
    private array $cards=[];
    private array $held=[];
    private readonly array $warehouseRows;
    public readonly int $orderCheckedAt;

    public static function locked(\Closure $place):array
    {
        $lock=fopen(dirname(__DIR__).'/storage/fiesta-orders.lock','c');
        if(!$lock)Http::fail(503,'Stok kontrolü yapılamadı.');
        try{
            if(!flock($lock,LOCK_SH|LOCK_NB))Http::fail(409,'Stok güncelleniyor. Lütfen tekrar deneyin.');
            return $place();
        }finally{fclose($lock);}
    }

    public static function local(Database $db,array $bundles,array $blocks,bool $write=false):self
    {
        $storage=dirname(__DIR__).'/storage';
        $ledgerPath=$storage.'/fiesta-parasut-orders-v1.sqlite';
        if(!is_file($ledgerPath)||!FiestaParasutCards::trial(4))throw new \RuntimeException('Stock service unavailable.');
        $ledger=new \PDO('sqlite:'.$ledgerPath,null,null,[\PDO::ATTR_ERRMODE=>\PDO::ERRMODE_EXCEPTION,
            \PDO::SQLITE_ATTR_OPEN_FLAGS=>\PDO::SQLITE_OPEN_READONLY,\PDO::ATTR_TIMEOUT=>2]);
        $cipher=new DeliveryCipher($storage.'/backup.key');
        return new self($db,$ledger,$cipher,FiestaParasutInventory::local()->snapshot(),$bundles,$blocks,$write);
    }

    private FiestaWebReservations $registry;

    public function __construct(Database $db,\PDO $ledger,DeliveryCipher $cipher,array $snapshot,
        private array $bundles,private array $blocks,bool $write=false)
    {
        if(!FiestaParasutInventory::current($snapshot,time()))
            throw new \RuntimeException('Warehouse unavailable.');
        $this->warehouseRows=$snapshot['rows'];
        $overrides=!empty($snapshot['multi'])?FiestaWebPrice::overrides($db)+FiestaWebPrice::automatic($snapshot):[];
        foreach($this->warehouseRows as $card){
            if(isset($overrides[$card['webKey']??''])){
                $card['master']['sale']=$overrides[$card['webKey']]/100;
                $card['master']['saleUnit']='TRL';
            }
            $this->cards[trim($card['sku'])][]=$card;
        }
        $this->registry=new FiestaWebReservations($db,$cipher,$write);
        $pending=$this->registry->pending($ledger);
        $stmt=$ledger->query("SELECT job_key,version,state,payload FROM fiesta_parasut_orders
            WHERE company_id=4 AND state NOT IN ('manual','cancelled','issued','syncing')");
        $checked=0;
        while($r=$stmt->fetch(\PDO::FETCH_ASSOC)){
            $key=$r['job_key'];
            $job=$cipher->open(4,'fiesta-orders:'.$key,$r['payload']);
            if($job['key']!==$key||$job['state']!==$r['state']||$job['version']!==(int)$r['version'])
                throw new \RuntimeException('Invalid order record.');
            if($key==='activation'&&$r['state']==='control'){$checked=$job['checked']??0;continue;}
            foreach($job['hold']??[] as $id=>$qty){
                if(!is_int($qty)||$qty<1)throw new \RuntimeException('Invalid hold.');
                $pending[$key][$id]=max($pending[$key][$id]??0,$qty);
            }
        }
        if(!is_int($checked)||$checked<time()-600||$checked>time()+60)throw new \RuntimeException('Order sync unavailable.');
        $this->orderCheckedAt=$checked;
        foreach($pending as $units)foreach($units as $id=>$qty){
            if(!is_int($qty)||$qty<1)throw new \RuntimeException('Invalid reservation.');
            $this->held[$id]=($this->held[$id]??0)+$qty;
        }
    }

    /** Reuse the checkout calculation without exposing order identifiers. */
    public function reservations(?string $product=null):int
    {
        return $product===null?array_sum($this->held):($this->held[$product]??0);
    }

    /** Validate a queued offer against one snapshot and the same holds used at checkout. */
    public function matchesOfferQuantity(string $key,string $sku,string $barcode,int $quantity):bool
    {
        $card=$this->warehouseRows[$key]??null;
        if(!$card||($card['key']??null)!==$key||empty($card['parasutId'])
            ||$key!==hash('sha256','fiesta:parasut:'.$card['parasutId'])
            ||(FiestaParasutInventory::skuIndex($this->warehouseRows)[$sku]??null)!==$key
            ||$barcode===''||trim((string)($card['barcode']??''))!==$barcode)return false;
        $held=$this->reservations((string)$card['parasutId']);
        return $quantity===FiestaParasutInventory::freeUnits($card,$held);
    }

    private function resolve(string $sku):array
    {
        if($sku===''||isset($this->blocks['sku:'.$sku]))return [];
        $set=[];
        foreach($this->bundles[$sku]??[$sku] as $part){
            $list=$this->cards[$part]??[];
            if(count($list)!==1||isset($this->blocks['sku:'.$part]))return [];
            $c=$list[0];$id=$c['parasutId'];
            if(isset($c['master'])&&(!in_array($c['master']['saleUnit'],['TRL','TRY'],true)||round((float)$c['master']['sale']*100)<1))return [];
            if(!$id||isset($set[$id])||$c['key']!==hash('sha256','fiesta:parasut:'.$id)||isset($this->blocks['card:'.$c['key']])||
                FiestaParasutInventory::freeUnits($c,0)===null||!is_int($c['vat'])||$c['vat']<0||$c['vat']>100)return [];
            $set[$id]=$c;
        }
        return $set;
    }

    private function free(array $card):int
    {
        return FiestaParasutInventory::freeUnits($card,$this->held[$card['parasutId']]??0)??0;
    }

    public function availability(array $skus):array
    {
        $out=[];
        foreach(array_unique($skus) as $sku){
            $parts=$this->resolve(trim((string)$sku));
            if(!$parts){$out[$sku]=[0,WebsiteOrderStock::HELD];continue;}
            $q=min(array_map($this->free(...),$parts));
            $out[$sku]=[$q,(count($parts)>1?'Set · ':'').($q>0?'Stokta':'Stok yok')];
        }
        return $out;
    }

    /** Check the complete basket, including a kit and its components bought together. */
    public function plan(array $lines):array
    {
        $units=[];$parts=[];
        foreach($lines as $line){
            $sku=trim($line['sku']);
            $cards=$this->resolve($sku);
            $qty=$line['quantity'];
            if(!$cards||!is_int($qty)||$qty<1||$qty>10000)return [];
            foreach($cards as $id=>$card){
                $units[$id]=($units[$id]??0)+$qty;
                if($this->free($card)<$units[$id])return [];
                $parts[$sku][$id]=['sku'=>$card['sku'],'id'=>(string)$id,'vat'=>$card['vat']];
            }
        }
        foreach($parts as &$components)$components=array_values($components);
        unset($components);
        return $units?['origin'=>FiestaWebReservations::SOURCE,'units'=>$units,'parts'=>$parts]:[];
    }

    public function reserve(string $order,array $lines):array
    {
        $plan=$this->plan($lines);
        if(!$plan)Http::fail(409,'Sepetteki ürünler için doğrulanmış stok yetersiz.');
        $this->registry->add($order,$plan['units']);
        return $plan;
    }

    /** Freeze card IDs at checkout. Allocate equal-VAT kits by their published component prices. */
    public static function offerLines(array $lines,array $parts,array $catalog):array
    {
        $prices=[];
        foreach($catalog as $item)$prices[trim($item['sku'])][]=$item['priceCents'];
        $out=[];
        foreach($lines as $line){
            $cards=$parts[trim($line['sku'])]??[];
            if(!$cards||count(array_unique(array_column($cards,'vat')))!==1)return [];
            $weights=[];
            foreach($cards as $i=>$c){
                $values=$prices[$c['sku']]??[];
                if(count($cards)>1&&(count($values)!==1||!is_int($values[0])||$values[0]<1||$values[0]>999999999))return [];
                $weights[$i]=count($cards)>1?$values[0]:1;
            }
            $sum=array_sum($weights);
            $unit=$line['unitCents'];$remaining=$unit;
            if(!is_int($unit)||$unit<1||$unit>999999999)return [];
            foreach($cards as $i=>$c){
                $cents=$i===array_key_last($cards)?$remaining:intdiv($unit*$weights[$i]+intdiv($sum,2),$sum);
                if($cents<1)return [];
                $remaining-=$cents;
                $out[]=['sku'=>$c['sku'],'quantity'=>$line['quantity'],'grossCents'=>$cents*$line['quantity'],
                    'expectedCard'=>$c['id'],'expectedVat'=>$c['vat']];
            }
        }
        return $out;
    }

}

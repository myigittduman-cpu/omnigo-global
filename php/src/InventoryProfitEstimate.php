<?php
declare(strict_types=1);
namespace Omnigo;

/** Read-only inputs for the administrator's margin simulation. */
final class InventoryProfitEstimate
{
    public function __construct(
        private Database $db,
        private string $referenceFile=__DIR__.'/../storage/fiesta-desi-v1.json'
    ) {}

    public function listing(int $company,array $query): array
    {
        if($company===4&&FiestaParasutBridge::installed(4)&&FiestaPaytrPayouts::matches($this->db,4)){
            try{return $this->fromWarehouse(FiestaParasutInventory::local()->snapshot(),$query);}
            catch(\Throwable $e){throw new \DomainException('Paraşüt kartları okunamadı. Bağlantıyı kontrol edin.',0,$e);}
        }
        if(FiestaParasutCards::protectedStock($this->db,$company))throw new \DomainException('Ana depo doğrulanamadı.');
        $page=(new InventoryRead($this->db))->productPage(
            $company,is_string($query['query']??null)?$query['query']:'',(int)($query['page']??0),
            'all',pageSize:TablePageSize::resolve($query['pageSize']??null,20),includeCategoryOptions:false
        );
        $keys=array_column($page['rows'],'product_key');
        $prices=(new InventoryPurchasePrices($this->db))->forKeys($company,$keys);
        $offers=(new InventorySourceStock($this->db))->forKeys($company,$keys,true,includeCataloguePresence:true);
        $local=[];
        if($keys&&IntegrationImportSchema::tableAvailable($this->db,'inventory_local_prices','version')){
            $in=implode(',',array_fill(0,count($keys),'?'));
            foreach($this->db->all("SELECT product_key,amount_cents FROM inventory_local_prices
                WHERE company_id=? AND product_key IN ($in) AND amount_cents>0",[$company,...$keys]) as $row){
                $local[$row['product_key']][]=(int)$row['amount_cents'];
            }
        }
        $reference=(new UpcomingPayoutStore($this->db))->fiesta()===$company?$this->reference():[];
        $items=[];
        foreach($page['rows'] as $row){
            $key=$row['product_key'];
            $items[]=[
                'key'=>$key,'sku'=>$row['sku'],'title'=>$row['title'],
                'purchaseCents'=>$prices[$key]['purchaseGrossCents']??$prices[$key]['purchasePriceCents']??null,
                'saleCents'=>self::sale($local[$key]??[],$offers[$key]??[]),
                'desi'=>self::desi($row['title'],$reference)
            ];
        }
        return ['items'=>$items,'total'=>$page['total'],'page'=>$page['page'],'pageSize'=>$page['pageSize']];
    }

    public function fromWarehouse(array $stock,array $query):array
    {
        if(($stock['company']??null)!==4)throw new \DomainException('Firma uyuşmuyor.');
        $term=self::normalize(is_string($query['query']??null)?$query['query']:'');
        $size=TablePageSize::resolve($query['pageSize']??null,20);
        $rows=[];
        foreach($stock['rows'] as $row){
            if(!$row['inWarehouse'])continue;
            if($term!==''&&!str_contains(self::normalize($row['sku'].' '.$row['title'].' '.$row['barcode']),$term))continue;
            $rows[]=$row;
        }
        usort($rows,static fn($a,$b)=>($a['archived']<=>$b['archived'])?:strnatcasecmp($a['sku'],$b['sku'])?:strcmp($a['key'],$b['key']));
        $total=count($rows);
        $page=max(0,min((int)($query['page']??0),(int)ceil($total/$size)-1));
        $reference=$this->reference();
        $items=[];
        foreach(array_slice($rows,$page*$size,$size) as $row){
            $price=$stock['prices'][$row['key']]??[];
            $items[]=['key'=>$row['key'],'sku'=>$row['sku'],'title'=>$row['title'].($row['archived']?' · Arşiv':''),
                'desi'=>self::desi($row['title'],$reference),'purchaseCents'=>$price['purchaseCents']??null,
                'saleCents'=>$price['saleCents']??null,'vat'=>$row['vat']];
        }
        return ['items'=>$items,'total'=>$total,'page'=>$page,'pageSize'=>$size,'source'=>'parasut',
            'readAt'=>$stock['time'],'aged'=>time()-$stock['time']>FiestaParasutInventory::INTERVAL+1800];
    }

    public static function sale(array $local,array $offers): ?int
    {
        if(!$local){
            foreach($offers as $offer){
                if($offer['health']==='current'&&($offer['catalogPresent']??true)&&($offer['saleActive']??true)
                    &&($offer['offerPriceCents']??0)>0)$local[]=$offer['offerPriceCents'];
            }
        }
        return count(array_unique($local))===1?$local[0]:null;
    }

    private static function normalize(string $name): string
    {
        $ascii=strtr($name,['İ'=>'I','ı'=>'I','ş'=>'S','Ş'=>'S','ğ'=>'G','Ğ'=>'G','ü'=>'U','Ü'=>'U',
            'ç'=>'C','Ç'=>'C','ö'=>'O','Ö'=>'O']);
        return trim((string)preg_replace('/[^A-Z0-9]+/',' ',strtoupper($ascii)));
    }

    private function reference(): array
    {
        try{
            $raw=@file_get_contents($this->referenceFile);
            if($raw===false)throw new \RuntimeException();
            $rows=json_decode($raw,true,8,JSON_THROW_ON_ERROR);
            if(!is_array($rows)||!array_is_list($rows)||!$rows)throw new \UnexpectedValueException();
            $index=[];
            foreach($rows as $row){
                if(!is_array($row)||!is_string($row[0]??null)||(!is_int($row[1]??null)&&!is_float($row[1]??null))
                    ||!is_finite($row[1])||$row[1]<=0)throw new \UnexpectedValueException();
                $name=str_replace(' ','',self::normalize($row[0]));
                if($name==='')continue;
                $index[$name]=array_key_exists($name,$index)&&$index[$name]!== (float)$row[1]?null:(float)$row[1];
            }
            return $index;
        }catch(\Throwable $e){
            throw new \DomainException('Desi listesi okunamadı. Lütfen listeyi kontrol edin.',0,$e);
        }
    }

    private static function desi(string $title,array $index): ?float
    {
        if(!$index)return null;
        $name=self::normalize($title);
        $exact=str_replace(' ','',$name);
        if(array_key_exists($exact,$index))return $index[$exact];
        // Only complete token spans may identify a model embedded in a longer title.
        $tokens=explode(' ',$name);
        $match=null;
        for($i=0,$n=count($tokens);$i<$n;$i++){
            $part='';
            for($j=$i;$j<$n;$j++){
                $part.=$tokens[$j];
                if(strlen($part)>96)break;
                if(strlen($part)<4||!array_key_exists($part,$index)||!preg_match('/[0-9]/',$part)||!preg_match('/[A-Z]/',$part))continue;
                if($index[$part]===null||($match!==null&&$match!==$part))return null;
                $match=$part;
            }
        }
        return $match===null?null:$index[$match];
    }
}

<?php
declare(strict_types=1);
namespace Omnigo;

/** Read-only stock-card projection for an already authorized website manager. */
final class WebsiteSharedCatalog
{
    private const BATCH_SIZE=400;

    /** @return array{current:bool,checkedAt:string,rows:list<array{key:string,sku:string,title:string,barcode:string,quantity:?int,priceCents:?int,archived:false,review:bool}>} */
    public static function read(Database $db,int $company):array
    {
        $unavailable=['current'=>false,'checkedAt'=>gmdate('c'),'rows'=>[]];
        // Fiesta has a separate Paraşüt catalogue. Never fall back to its legacy inventory.
        if($company<=0||$company===4)return $unavailable;
        try{
            $read=static function()use($db,$company,$unavailable):array{
                if(!PortalCompanies::find($db,$company))return $unavailable;
                $profile=CustomerSetupSelection::profile($db,$company);
                if(($profile[CustomerSetupOperations::STOCK_SOURCE]??null)==='parasut')return $unavailable;
                $aliases=InventoryStockCard::aliases($profile);
                if($aliases===null)return $unavailable;
                $mode=(new InventorySettings($db))->preferences($company,$profile)['mode'];
                $rows=self::rows($db,$company,$mode,$aliases);
                return ['current'=>true,'checkedAt'=>gmdate('c'),'rows'=>$rows];
            };
            return $db->pdo->inTransaction()?$read():$db->transaction($read);
        }catch(\Throwable){
            // A missing table or unreadable mapping is not an authoritative empty catalogue.
            return $unavailable;
        }
    }

    private static function rows(Database $db,int $company,string $mode,array $aliases):array
    {
        $cutoffs=[];
        if($mode!=='store'){
            $providers=$db->all('SELECT DISTINCT provider FROM inventory_listings WHERE company_id=?',[$company]);
            $cutoffs=InventoryMarketplaceFilter::cutoffs($db,$company,array_column($providers,'provider'));
        }
        [$active,$bindings]=InventoryProductFilter::where($company,'all',$mode,$cutoffs);
        [$visible,$params]=InventoryMarketplaceFilter::catalogVisibility($db,$cutoffs,false,false,$company);
        $statement=$db->run("SELECT p.product_key,p.sku,p.title,p.barcode,p.quantity
            FROM inventory_products p WHERE p.company_id=? AND TRIM(p.sku)<>'' AND $active $visible
            ORDER BY p.product_key",[$company,...$bindings,...$params]);
        $cards=[];$indexes=[];$duplicates=[];
        while($product=$statement->fetch()){
            $key=$product['product_key'];
            if(!is_string($key)||!preg_match('/^[0-9a-f]{64}$/D',$key)||isset($aliases[$key]))continue;
            $sku=self::text($product['sku'],180);
            $title=self::text($product['title'],500);
            if($sku===''||$title==='')continue;
            $code=InventoryLiveSkuIdentity::normalize($sku);
            $index=$indexes[$code]??count($cards);
            if(isset($cards[$index])){
                // Match InventoryLiveSkuIdentity::key without another query per card.
                // Ambiguous stock must still be reviewed, even when the primary key is known.
                $duplicates[$index]=true;
                $primary=InventoryLiveSkuIdentity::skuKey($sku);
                if($cards[$index]['key']===$primary||($key!==$primary&&
                    ($cards[$index]['quantity']!==null||$product['quantity']===null)))continue;
            }
            $indexes[$code]=$index;
            $barcode=self::text($product['barcode'],32);
            $cards[$index]=['key'=>$key,'sku'=>$sku,'title'=>$title,'barcode'=>$barcode,
                'quantity'=>self::quantity($product['quantity']),
                // Only the requesting web project may supply its own sales price.
                'priceCents'=>null,'archived'=>false,'review'=>$barcode===''];
        }
        $statement->closeCursor();
        unset($indexes);
        $source=new InventorySourceStock($db);
        $shared=new InventorySharedStock($db);
        $count=count($cards);
        for($start=0;$start<$count;$start+=self::BATCH_SIZE){
            $keys=array_column(array_slice($cards,$start,self::BATCH_SIZE),'key');
            // Reuse the strict offer validation for deleted or rejected listing evidence.
            $snapshots=$mode==='store'?[]:$source->forKeys($company,$keys,fileCenter:true);
            $overlays=$mode==='horoz'?$shared->forKeys($company,$keys):[];
            foreach($keys as $offset=>$key){
                $index=$start+$offset;
                $quantity=isset($duplicates[$index])?null:self::verifiedQuantity(
                    $mode,$cards[$index]['quantity'],$snapshots[$key]??[],$overlays[$key]??[],$cutoffs
                );
                $cards[$index]['quantity']=$quantity;
                if($quantity===null)$cards[$index]['review']=true;
            }
        }
        return $cards;
    }

    private static function verifiedQuantity(string $mode,?int $store,array $offers,array $overlay,array $cutoffs):?int
    {
        if($mode==='store')return $store;
        $visible=[];
        foreach($offers as $offer){
            $observed=strtotime($offer['observedAt']);
            if($observed===false||$observed>time()+300)return null;
            if($observed<($cutoffs[$offer['provider']]??0))continue;
            if($offer['quantity']!==null&&self::quantity($offer['quantity'])===null)return null;
            $visible[]=$offer;
        }
        $total=InventoryTotals::calculate($mode,$store,$visible,$overlay);
        return self::quantity($total['verifiedTotalQuantity']);
    }

    private static function text(mixed $value,int $limit):string
    {
        if(!is_string($value)||preg_match('/[<>\p{Cc}]/u',$value)!==0||mb_strlen($value,'UTF-8')>$limit)return '';
        return trim($value);
    }

    private static function quantity(mixed $value):?int
    {
        if(!is_int($value)&&!is_string($value))return null;
        $quantity=filter_var($value,FILTER_VALIDATE_INT,['options'=>['min_range'=>0,'max_range'=>100000000]]);
        return $quantity===false?null:$quantity;
    }
}

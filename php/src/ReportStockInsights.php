<?php
declare(strict_types=1);
namespace Omnigo;

/** Two closed Istanbul weeks and a separate, current, verified stock observation. No monetary fields. */
final class ReportStockInsights
{
    public function __construct(private readonly Database $db) {}

    public function report(array $user,int $company):array
    {
        $policy=new CustomerPermissions($this->db,$company);
        $policy->require($user,'analytics');
        $policy->require($user,'inventory','viewSales');
        $policy->require($user,'inventory','viewMarketplaceStocks');
        if(($user['role']??null)!=='admin'&&(($user['role']??null)!=='client'||(int)($user['company_id']??0)!==$company)){
            Http::fail(403,'Bu mağazaya erişemezsiniz.');
        }
        $clock=new \DateTimeImmutable('now',new \DateTimeZone('Europe/Istanbul'));
        $day=static fn(int $n):string=>$clock->modify("-$n days")->format('Y-m-d');
        $ranges=[[$day(14),$day(8)],[$day(7),$day(1)]];
        return $this->db->transaction(function()use($company,$user,$clock,$ranges){
            $analytics=new SalesAnalytics($this->db,archive:new HistoricalSalesArchive($this->db));
            $channels=[];$excluded=[];$products=[];
            foreach(CustomerMarketplaces::pageChannels($this->db,$company,$user,'all') as $market){
                $name=$market['name'];
                if(!MarketplaceVisibility::visible($name)||!CustomerMarketplaces::shown($market)||$market['status']!=='active'||isset($channels[$name]))continue;
                $units=[];
                foreach($ranges as [$from,$to]){
                    $report=$analytics->report($user,$company,$name,$from,$to,0,5000,$clock);
                    if(!self::complete($report,$to)){
                        $excluded[$name]=true;
                        continue 2;
                    }
                    $visible=CustomerSensitiveVisibility::financial($this->db,$user,$company,
                        ['products'=>$report['products'],'to'=>$to],salesAmounts:true,page:'analytics');
                    $totals=self::quantities($visible['products']);
                    if($totals===null){
                        $excluded[$name]=true;
                        continue 2;
                    }
                    $units[]=$totals;
                }
                $channels[$name]=['channel'=>$name,'previous'=>0,'recent'=>0];
                foreach(['previous','recent'] as $index=>$field){
                    foreach($units[$index] as $key=>$product){
                        $products[$key]??=['sku'=>$product['sku'],'title'=>$product['title'],'previous'=>0,'recent'=>0];
                        $products[$key][$field]+=$product['units'];
                        $channels[$name][$field]+=$product['units'];
                    }
                }
            }
            $sold=array_filter($products,static fn(array $row):bool=>$row['recent']>0);
            $stock=$sold?$this->stock($company,array_column($sold,'sku')):[];
            foreach($products as $key=>$row)$products[$key]['stock']=$stock[$key]??null;
            return ['company'=>$company,'ranges'=>$ranges,'asOf'=>$clock->format(DATE_ATOM),
                'channels'=>array_values($channels),'excluded'=>array_keys($excluded),'products'=>array_values($products)];
        });
    }

    public static function complete(array $report,string $to):bool
    {
        if(($report['available']??false)!==true||($report['hasMore']??true)||($report['partialHistory']??true)
            ||($report['missingProductOrders']??null)!==0||($report['unknownQuantities']??null)!==0
            ||empty($report['asOf'])||!is_array($report['products']??null))return false;
        // An order-only channel cannot prove that a missing day was a zero.
        if(isset(DirectOrderSales::PROVIDERS[$report['channel']])&&count($report['days']??[])!==7)return false;
        return new \DateTimeImmutable($report['asOf'])>=new \DateTimeImmutable($to.' 23:59:59',new \DateTimeZone('Europe/Istanbul'));
    }

    public static function quantities(array $products):?array
    {
        $result=[];
        foreach($products as $row){
            $sku=$row['sku']??null;
            $units=$row['netQuantity']??null;
            if($units===0)continue;
            if(!is_int($units)||$units<0||!is_string($sku)||trim($sku)===''||trim($sku)!==$sku)return null;
            $key='sku:'.$sku;
            if(isset($result[$key]))return null;
            $result[$key]=['sku'=>$sku,'title'=>$row['title']??$sku,'units'=>$units];
        }
        return $result;
    }

    private function stock(int $company,array $skus):array
    {
        $profile=CustomerSetupSelection::profile($this->db,$company);
        $mode=(new InventorySettings($this->db))->preferences($company,$profile)['mode'];
        if($mode==='store')return [];
        [$primary,$primaryArgs]=InventoryStockCard::primaryProductFilter($this->db,$profile);
        [$visible,$visibleArgs]=InventoryProductFilter::where($company,'all',$mode);
        $cutoffs=InventoryMarketplaceFilter::cutoffs($this->db,$company,InventoryCatalogPage::LABELS);
        [$catalog,$catalogArgs]=InventoryMarketplaceFilter::catalogVisibility($this->db,$cutoffs,false,false,$company);
        $matches=[];
        foreach(array_chunk($skus,100) as $batch){
            $marks=implode(',',array_fill(0,count($batch),'?'));
            $cards=$this->db->all("SELECT p.product_key,p.sku,p.quantity FROM inventory_products p
                WHERE p.company_id=? AND ($primary) AND ($visible) $catalog AND p.sku IN ($marks)",
                [$company,...$primaryArgs,...$visibleArgs,...$catalogArgs,...$batch]);
            foreach($cards as $card)$matches['sku:'.$card['sku']][$card['product_key']]=$card;
        }
        $cards=array_map(static fn(array $rows):array=>reset($rows),array_filter($matches,static fn(array $rows):bool=>count($rows)===1));
        $result=[];
        foreach(array_chunk($cards,100,true) as $batch){
            $keys=array_column($batch,'product_key');
            $marks=implode(',',array_fill(0,count($keys),'?'));
            $blocked=array_fill_keys(array_column($this->db->all("SELECT product_key FROM inventory_commands
                WHERE company_id=? AND state='pending' AND product_key IN ($marks)",[$company,...$keys]),'product_key'),true);
            foreach($this->db->all("SELECT product_key,evidence FROM inventory_listings
                WHERE company_id=? AND product_key IN ($marks)",[$company,...$keys]) as $listing){
                if((json_decode($listing['evidence'],true)['identityVerified']??null)!==true)$blocked[$listing['product_key']]=true;
            }
            $sources=(new InventorySourceStock($this->db))->forKeys($company,$keys,
                includeCataloguePresence:true,includeVerifiedPazaramaSale:true);
            $shared=$mode==='horoz'?(new InventorySharedStock($this->db))->forKeys($company,$keys):[];
            foreach($batch as $key=>$card){
                $id=$card['product_key'];
                if(isset($blocked[$id]))continue;
                $snapshots=array_values(array_filter($sources[$id]??[],static fn($s)=>($s['catalogPresent']??true)!==false));
                if(!$snapshots)continue;
                $store=$card['quantity']===null?null:(int)$card['quantity'];
                $totals=InventoryTotals::calculate($mode,$store,$snapshots,$shared[$id]??[]);
                $quantity=$totals['verifiedTotalQuantity'];
                if($totals['marketplaceHealth']==='current'&&!$totals['marketplaceStockDifferent']
                    &&is_int($quantity)&&$quantity>=0)$result[$key]=$quantity;
            }
        }
        return $result;
    }
}

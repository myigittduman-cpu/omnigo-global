<?php
declare(strict_types=1);
namespace Omnigo;

/** Two closed Istanbul weeks and a separate, current, verified stock observation. No monetary fields. */
final class ReportStockInsights
{
    public function __construct(private readonly Database $db) {}

    public function report(array $user,int $company,bool $includeZeroStock=false):array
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
        return $this->db->transaction(function()use($company,$user,$clock,$ranges,$includeZeroStock){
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
                        $key=$name.':'.$key;
                        $products[$key]??=['sku'=>$product['sku'],'title'=>$product['title'],'previous'=>0,'recent'=>0];
                        $products[$key][$field]+=$product['units'];
                        $channels[$name][$field]+=$product['units'];
                    }
                }
            }
            $alerts=[];
            $stock=$channels||($includeZeroStock&&$excluded)?$this->stock($company,$products,$channels+$excluded,!$excluded,$alerts):[];
            foreach($products as $key=>$row)$products[$key]['stock']=$stock[$key]??null;
            // Verified stock is independent of sales coverage. Never synthesize sales for missing SKUs.
            $extra=[];
            if($includeZeroStock){
                $extra['zeroStock']=[];
                foreach($stock as $key=>$quantity)if($quantity===0)$extra['zeroStock'][]=substr($key,4);
            }
            return $extra+['company'=>$company,'ranges'=>$ranges,'asOf'=>$clock->format(DATE_ATOM),
                'alerts'=>$alerts,'channels'=>array_values($channels),'excluded'=>array_keys($excluded),'products'=>array_values($products)];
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

    private function stock(int $company,array &$products,array $allowed,bool $complete,array &$alerts):array
    {
        $profile=CustomerSetupSelection::profile($this->db,$company);
        $mode=(new InventorySettings($this->db))->preferences($company,$profile)['mode'];
        if($mode==='store')return [];
        [$primary,$primaryArgs]=InventoryStockCard::primaryProductFilter($this->db,$profile);
        [$visible,$visibleArgs]=InventoryProductFilter::where($company,'all',$mode);
        $cutoffs=InventoryMarketplaceFilter::cutoffs($this->db,$company,InventoryCatalogPage::LABELS);
        [$catalog,$catalogArgs]=InventoryMarketplaceFilter::catalogVisibility($this->db,$cutoffs,false,false,$company);
        $matches=[];
        $visibleCards=$this->db->all("SELECT p.product_key,p.sku,p.quantity FROM inventory_products p
            WHERE p.company_id=? AND ($primary) AND ($visible) $catalog ORDER BY p.sku,p.product_key",
            [$company,...$primaryArgs,...$visibleArgs,...$catalogArgs]);
        foreach($visibleCards as $card){
            if(trim((string)$card['sku'])!=='')$matches['sku:'.$card['sku']][$card['product_key']]=$card;
        }
        $cards=array_map(static fn(array $rows):array=>reset($rows),array_filter($matches,static fn(array $rows):bool=>count($rows)===1));
        $result=[];
        $sales=[];
        $aliases=InventoryStockCard::aliases($profile);
        $legacy=$aliases===null;
        $members=[];
        foreach($aliases??[] as $source=>$target)$members[$target][]=$source;
        foreach(array_chunk($cards,300,true) as $batch){
            $targets=array_column($batch,'product_key');
            $keys=$targets;
            foreach($targets as $target)foreach($members[$target]??[] as $member)$keys[]=$member;
            if($legacy){
                $resolved=InventoryStockCard::productKeySql($this->db,'p');
                $in=implode(',',array_fill(0,count($targets),'?'));
                $keys=[];
                foreach($this->db->all("SELECT p.product_key,$resolved AS target FROM inventory_products p
                    WHERE p.company_id=? AND $resolved IN ($in)",[$company,...$targets]) as $row){
                    $keys[]=$row['product_key'];
                    $aliases[$row['product_key']]=$row['target'];
                }
                if(!$keys)continue;
            }
            $marks=implode(',',array_fill(0,count($keys),'?'));
            $pending=[];
            foreach($this->db->all("SELECT product_key FROM inventory_commands
                WHERE company_id=? AND state='pending' AND product_key IN ($marks)",[$company,...$keys]) as $command){
                $id=$command['product_key'];
                $pending[$aliases[$id]??$id]=true;
            }
            $unverified=[];
            foreach($this->db->all("SELECT product_key,provider,listing_key,evidence FROM inventory_listings
                WHERE company_id=? AND product_key IN ($marks)",[$company,...$keys]) as $listing){
                if((json_decode($listing['evidence'],true)['identityVerified']??null)!==true)
                    $unverified[$aliases[$listing['product_key']]??$listing['product_key']][$listing['provider'].':'.$listing['listing_key']]=true;
            }
            $sources=(new InventorySourceStock($this->db))->forKeys($company,$keys,
                includeCataloguePresence:true,includeVerifiedPazaramaSale:true,preserveListingKeys:true);
            $grouped=[];
            foreach($sources as $source=>$offers){
                $target=$aliases[$source]??$source;
                $grouped[$target]=($grouped[$target]??[])+$offers;
            }
            $shared=$mode==='horoz'?(new InventorySharedStock($this->db))->forKeys($company,$targets):[];
            foreach($batch as $key=>$card){
                $id=$card['product_key'];
                foreach($grouped[$id]??[] as $ref=>$offer){
                    $code=$offer['provider'].':sku:'.$offer['sku'];
                    if(!isset($products[$code]))continue;
                    $direct=$matches['sku:'.$offer['sku']]??[];
                    $verified=!isset($unverified[$id][$ref])&&($offer['catalogPresent']??true);
                    $sales[$code][$key]=($sales[$code][$key]??true)&&$verified
                        &&(!$direct||(count($direct)===1&&isset($direct[$id])));
                }
                if(isset($pending[$id]))continue;
                $snapshots=array_filter($grouped[$id]??[],static fn($s)=>($s['catalogPresent']??true)!==false);
                if(!$snapshots)continue;
                $checked=[];
                foreach($snapshots as $ref=>$s){
                    if(!isset($allowed[$s['provider']])||$s['health']!=='current')continue;
                    $info=['sku'=>$card['sku'],'channel'=>$s['provider']];
                    if(isset($unverified[$id][$ref])){
                        $alerts[]=$info+['kind'=>'identity'];
                        continue;
                    }
                    if($s['saleActive']===false&&$s['quantity']>0)$alerts[]=$info+['kind'=>'closed'];
                    $checked[]=$s;
                }
                if(isset($unverified[$id])||count($checked)!==count($snapshots))continue;
                $snapshots=$checked;
                $store=$card['quantity']===null?null:(int)$card['quantity'];
                $totals=InventoryTotals::calculate($mode,$store,$snapshots,$shared[$id]??[]);
                $quantity=$totals['verifiedTotalQuantity'];
                $target=$shared[$id]['verifiedStock']['quantity']??null;
                $commonMismatch=is_int($target)&&$target>=0&&array_filter($snapshots,
                    static fn($s)=>$s['saleActive']===true&&$s['quantity']!==$target);
                if(empty($totals['marketplaceStockSynchronizing'])&&($commonMismatch||count(array_unique(array_column($snapshots,'quantity')))>1))
                    $alerts[]=['sku'=>$card['sku'],'channel'=>implode(', ',array_unique(array_column($snapshots,'provider'))),'kind'=>'different'];
                if($complete&&!array_filter($snapshots,static fn($s)=>isset($products[$s['provider'].':'.$key]))&&$quantity>0&&array_filter($snapshots,static fn($s)=>$s['saleActive']===true)
                    &&!array_filter($snapshots,static fn($s)=>$s['sku']!==$card['sku']))
                    $alerts[]=['sku'=>$card['sku'],'channel'=>implode(', ',array_unique(array_column($snapshots,'provider'))),'kind'=>'idle'];
                if(!$commonMismatch&&$totals['marketplaceHealth']==='current'&&!$totals['marketplaceStockDifferent']
                    &&is_int($quantity)&&$quantity>=0)$result[$key]=$quantity;
            }
        }
        // Retain unmatched sales by channel without assigning an unproven stock balance.
        $merged=[];
        foreach($products as $source=>$row){
            $links=$sales[$source]??[];
            $key=count($links)===1&&reset($links)?array_key_first($links):$source;
            if(isset($cards[$key]))$row['sku']=$cards[$key]['sku'];
            if(!isset($merged[$key]))$merged[$key]=$row;
            else{
                $merged[$key]['previous']+=$row['previous'];
                $merged[$key]['recent']+=$row['recent'];
            }
        }
        $products=$merged;
        return $result;
    }
}

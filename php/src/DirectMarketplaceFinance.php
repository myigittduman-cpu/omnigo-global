<?php
declare(strict_types=1);
namespace Omnigo;

final class DirectMarketplaceFinance
{
    public static function page(string $provider,array $raw,array $config): array
    {
        if($provider==='shopify')return self::shopify($raw);
        [$rows,$next]=match($provider){
            'amazontr'=>[$raw['payload']['transactions']??null,$raw['payload']['nextToken']??null],
            'teknosa','mediamarkt'=>[$raw['data']??null,$raw['next_page_token']??null],
            default=>throw new SyncFailure(422),
        };
        if(!is_array($rows)||!array_is_list($rows)||count($rows)>250
            ||($next!==null&&(!is_string($next)||trim($next)===''||strlen($next)>4096)))throw new SyncFailure(422);
        $items=[];
        foreach($rows as $row){
            if(!is_array($row))throw new SyncFailure(422);
            $item=$provider==='amazontr'?FinanceMapper::amazonTransaction($row):FinanceMapper::koctas($row,$config['shopId']??'');
            if(isset($items[$item['key']]))throw new SyncFailure(422);
            $items[$item['key']]=$item;
        }
        return ['items'=>array_values($items),'next'=>$next,'pageKeys'=>array_keys($items)];
    }

    private static function shopify(array $raw):array
    {
        $orders=$raw['nodes']??null;
        $next=ShopifyRead::next($raw);
        if(!is_array($orders)||!array_is_list($orders)||(!$orders&&$next!==null))throw new SyncFailure(422);
        $items=$keys=[];
        foreach($orders as $order){
            if(!is_bool($order['test']??null)||empty($order['id']))throw new SyncFailure(422);
            $keys[]=$order['id'];
            if($order['test'])continue;
            $transactions=$order['transactions']??null;
            if(!is_array($transactions)||!array_is_list($transactions)||count($transactions)>=100)throw new SyncFailure(422);
            foreach($transactions as $row){
                if(!is_bool($row['test']??null)||empty($row['status'])||empty($row['kind']))throw new SyncFailure(422);
                if($row['test']||$row['status']!=='SUCCESS'||!in_array($row['kind'],['SALE','CAPTURE','REFUND'],true))continue;
                $key=$row['id']??'';
                $money=$row['amountSet']['shopMoney']??[];
                $time=strtotime($row['processedAt']??'');
                if(!is_string($key)||$key===''||isset($items[$key])||!$time||($money['currencyCode']??null)!=='TRY'
                    ||!preg_match('/^([0-9]{1,10})(?:\.([0-9]{1,2}))?$/D',(string)($money['amount']??''),$parts))throw new SyncFailure(422);
                $cents=(int)$parts[1]*100+(int)str_pad($parts[2]??'',2,'0');
                $refund=$row['kind']==='REFUND';
                $items[$key]=['key'=>$key,'transactionDate'=>gmdate('Y-m-d',$time+10800),'expectedDate'=>null,
                    'netCents'=>$refund?-$cents:$cents,'state'=>$refund?'refund':'collected'];
            }
        }
        return ['items'=>array_values($items),'next'=>$next,'pageKeys'=>$keys];
    }

    public static function report(Database $db,int $company,array $allowed,string $channel,string $from,string $to):array
    {
        $result=[];
        $flower=DirectMarketplaceTransfers::LABELS['ciceksepeti'];
        if(in_array($flower,$allowed,true)&&in_array($channel,['all',$flower],true)){
            $state=self::snapshot($db,$company,'ciceksepeti','orders');
            if(!isset($state['through'])&&(strtotime($state['lastCompletedAt']??'')?:0)>=time()-7200){
                $start=(new \DateTimeImmutable($from,new \DateTimeZone('Europe/Istanbul')))->modify('-1 day')->format('Y-m-d');
                $date=$db->mysql()?"JSON_UNQUOTE(JSON_EXTRACT(payload,'$.createdAt'))":"JSON_EXTRACT(payload,'$.createdAt')";
                $orders=$db->run("SELECT payload FROM recent_orders WHERE company_id=? AND provider='ciceksepeti' AND SUBSTR($date,1,10) BETWEEN ? AND ?",[$company,$start,$to]);
                $days=[];
                foreach($orders as $row){
                    $order=json_decode($row['payload'],true,64,JSON_THROW_ON_ERROR);
                    $estimate=self::flowerEstimate($order,$state['connectionVersion']);
                    if($estimate===null)continue;
                    $day=FinanceMapper::date($order['createdAt']);
                    if($day>=$from&&$day<=$to)$days[$day]=($days[$day]??0)+$estimate;
                }
                ksort($days);
                foreach($days as $day=>$sum)$result[]=['channel'=>$flower,'date'=>$day,'amountCents'=>$sum,'status'=>'Orana göre tahmini hakediş','estimateBasis'=>'allowanceRate'];
            }
        }
        foreach(['amazontr','mediamarkt','teknosa','shopify'] as $provider){
            $name=DirectMarketplaceTransfers::LABELS[$provider];
            if(!in_array($name,$allowed,true)||!in_array($channel,['all',$name],true))continue;
            $state=self::snapshot($db,$company,$provider);
            $totals=[];
            foreach($state['finance']['items']??[] as $item){
                $date=$item['expectedDate']?:$item['transactionDate'];
                if($date<$from||$date>$to)continue;
                $status=match($item['state']){
                    'collected'=>'Shopify tahsilatı',
                    'refund'=>'Shopify iadesi',
                    'sent'=>'Pazaryeri ödeme bildirdi',
                    'pending'=>'Pazaryeri ödeme bekliyor',
                    'released'=>'Amazon finans hareketi · Serbest bırakıldı',
                    'deferred'=>'Amazon finans hareketi · Bekletiliyor',
                    default=>'Amazon finans hareketi',
                };
                $group=$date.'|'.$status;
                $totals[$group]??=['channel'=>$name,'date'=>$date,'status'=>$status,'amountCents'=>0];
                $totals[$group]['amountCents']+=$item['netCents'];
            }
            array_push($result,...array_values($totals));
            if($provider==='amazontr'){
                $payouts=self::snapshot($db,$company,$provider,'amazonPayments');
                foreach($payouts['payoutItems']??[] as $payment){
                    if($payment['date']<$from||$payment['date']>$to)continue;
                    $result[]=['channel'=>$name,'date'=>$payment['date'],
                        'status'=>'Amazon ödemeyi gönderdi','amountCents'=>$payment['amountCents']];
                }
            }
        }
        return $result;
    }

    public static function flowerEstimate(array $order,int $version):?int
    {
        if(($order['flowerVersion']??null)!==$version||!empty($order['stockReturns'])||($order['state']??null)!=='RECEIVED')return null;
        $seen=[];$sum=0;
        foreach($order['products']??[] as $line){
            $id=$line['lineId'];
            $amount=$order['flowerEstimates'][$id]??null;
            if(isset($seen[$id])||($order['directLineStates'][$id]??null)!=='RECEIVED'||!is_int($amount)||$amount<=0||$amount>($line['flowerTotalCents']??0))return null;
            $seen[$id]=true;
            $sum+=$amount;
        }
        return $sum>0?$sum:null;
    }

    public static function upcoming(Database $db,int $company,array $channels,string $today):array
    {
        return array_merge(
            CicekPayoutPanel::upcoming($db,$company,$channels,$today),
            self::upcomingCycles($db,$company,$channels,$today,'mediamarkt'),
            self::upcomingCycles($db,$company,$channels,$today,'teknosa')
        );
    }

    private static function upcomingCycles(Database $db,int $company,array $channels,string $today,string $provider):array
    {
        $name=DirectMarketplaceTransfers::LABELS[$provider];
        if(!in_array($name,$channels,true))return [];
        $state=self::snapshot($db,$company,$provider);
        $observed=strtotime($state['lastCompletedAt']??'')?:0;
        if($observed<time()-7200)return [];
        $days=[];
        foreach($state['finance']['items']??[] as $item){
            $day=$item['expectedDate'];
            if($item['state']!=='pending'||$day<$today)continue;
            $days[$day]=($days[$day]??0)+$item['netCents'];
        }
        $items=[];
        foreach($days as $day=>$amount){
            if($amount<=0)continue;
            $items[]=['id'=>$provider.':'.$day,'channel'=>$name,'date'=>$day,'amountCents'=>$amount,
                'verification'=>'estimated','source'=>'marketplace','observedAt'=>$observed,
                'sourceConnection'=>'direct:'.$state['connectionVersion']];
        }
        return $items;
    }

    public static function billingItems(Database $db,int $company,string $provider):array
    {
        if(!in_array($provider,['teknosa','mediamarkt'],true))return [];
        return self::snapshot($db,$company,$provider)['finance']['items']??[];
    }

    private static function snapshot(Database $db,int $company,string $provider,string $type='finance'):array
    {
        if($provider==='shopify'&&!ShopifyStoreScope::available($db,$company))return [];
        if($provider==='teknosa'&&(new UpcomingPayoutStore($db))->fiesta()!==$company)return [];
        $record=$db->one('SELECT preference_value FROM application_preferences WHERE preference_key=?',[
            DirectMarketplaceSyncAdapter::stateKey($company,$provider,$type),
        ]);
        $state=json_decode($record['preference_value']??'{}',true,64,JSON_THROW_ON_ERROR);
        $version=(new DirectMarketplaceStore($db))->version($company,$provider);
        return $version!==null&&($state['connectionVersion']??null)===$version?$state:[];
    }
}

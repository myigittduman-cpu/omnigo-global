<?php
declare(strict_types=1);
namespace Omnigo;

/** Reads the existing marketplace snapshots; opening this page never calls a seller API. */
final class OrderList
{
    public const PAGE_SIZE=15;
    public const PROVIDERS=['koctas'=>'Koçtaş','n11'=>'n11','pazarama'=>'Pazarama','idefix'=>'idefix','hepsiburada'=>'Hepsiburada','pttavm'=>'PTT AVM','trendyol'=>'Trendyol'];
    public const READ_PROVIDERS=[...self::PROVIDERS,...DirectMarketplaceTransfers::LABELS,'website'=>WebsiteCommonOrders::LABEL];
    private const WEB='vizyona-web';
    public function __construct(private Database $db,private ?OrderDetails $details=null,private ?VizyonaWebSync $website=null){}

    private static function webContact(array $contact,bool $management):array
    {
        $name=$contact['name']??'';
        $phone=$contact['phone']??'';
        $address=$contact['address']??'';
        $city=$contact['city']??'';
        $province=$city!==''?DeliveryMapper::city($city):'';
        if($province==='Diğer / Kontrol')$province=$city;
        $fields=['customerNames'=>$name!==''?[$name]:[],'recipientNames'=>$name!==''?[$name]:[],
            'phones'=>$phone!==''?[$phone]:[],'cities'=>$province!==''?[$province]:[],
            'deliveryAddresses'=>$address!==''?[$address]:[]];
        if($management){
            $destination=['recipientName'=>$name,'email'=>$contact['email']??'','phone'=>$phone,
                'deliveryAddress'=>$address,'province'=>$province,'district'=>$contact['district']??'','invoiceType'=>$contact['invoiceType']??'',
                'company'=>$contact['company']??'','billingAddress'=>$contact['billingAddress']??'',
                'billingCity'=>$contact['billingCity']??'','billingDistrict'=>$contact['billingDistrict']??''];
            $fields['destinations']=array_filter($destination)?[$destination]:[];
        }
        return $fields;
    }

    /** Project authorized rows only. Never register this read-only channel for fulfillment or inventory. */
    private function webItems(array $dates,array $visibility,bool $amounts,bool $management,bool $statusOnly):array
    {
        $data=($this->website??new VizyonaWebSync($this->db,dirname(__DIR__).'/storage'))->history(1,true);
        $items=[];
        foreach($data['rows'] as $row){
            $time=strtotime($row['date']);
            if($time===false||($dates&&($time<$dates[0]||$time>$dates[1])))continue;
            $cancel=$row['status']==='cancelled';
            $returned=$row['status']==='returned';
            if(($cancel&&!$visibility['cancellations']&&!$statusOnly)||($returned&&!$visibility['returns']))continue;
            $number=$row['orderNo']!==''?$row['orderNo']:$row['externalId'];
            $updated=$row['archived']?(($data['archivedAt']??0)?:$data['checkedAt']):$data['checkedAt'];
            $items[]=[
                ...self::webContact($row['contact']??[],$management),
                'id'=>self::WEB.'-'.$number,'externalId'=>$number,'orderNumbers'=>[$number],
                'provider'=>'Vizyona Web','readOnly'=>true,'archived'=>$row['archived'],
                'createdAt'=>$row['date'],'updatedAt'=>$updated?gmdate('c',$updated):null,
                'state'=>strtoupper($row['status']),'statusLabel'=>match($row['status']){
                    'completed'=>'Tamamlandı','approved'=>'Onaylandı','pending'=>'Onay bekliyor',
                    'cancelled'=>'İptal edildi','returned'=>'İade edildi',default=>'Doğrulanamadı',
                },
                'products'=>array_map(static fn($line)=>['title'=>$line['name'],'sku'=>$line['sku'],
                    'productCode'=>$line['sku'],'quantity'=>$line['quantity']],$row['items']),
                'grossCents'=>$amounts?$row['totalCents']:null,
                'cancelCents'=>$amounts&&$cancel?$row['totalCents']:null,
                'returnCents'=>$amounts&&$returned?$row['totalCents']:null,
            ];
        }
        usort($items,static fn($a,$b)=>strtotime($b['createdAt'])<=>strtotime($a['createdAt'])?:strcmp($b['id'],$a['id']));
        return $items;
    }
    /** Show the order identity without exposing cancellation quantities, amounts or reasons. */
    private static function cancellationRow(array $item):array
    {
        if(!OrderSearch::matchesStatus($item,'cancelled'))return $item;
        $summary=$item['cancellation']??[];
        $gross=$item['grossCents']??0;
        $full=OrderSearch::matchesStatus(['provider'=>$item['provider'],'state'=>$item['state']??''],'cancelled')
            ||($gross>0&&($item['cancelCents']??0)>=$gross)
            ||(($summary['quantity']??0)>0&&($summary['cancelledQuantity']??0)>=$summary['quantity']);
        $item['cancellationStatusOnly']=$full?'cancelled':'partial';
        unset($item['grossCents'],$item['amazonRemainingCents'],$item['shipBy']);
        $allowed=array_flip(['title','sku','productCode']);
        $products=$item['products']??[];
        if(!$full){
            // Apply the existing line filter before dropping the price fields it uses.
            $products=CustomerSensitiveVisibility::redact(['products'=>$products],CustomerTableVisibility::NONE,true)['products'];
            $allowed['quantity']=true;
        }
        $item['products']=array_map(static fn(array $product)=>array_intersect_key($product,$allowed),$products);
        return $item;
    }

    public function listing(array $user,int $company,array $input,bool $management=false): array
    {
        return $this->read($user,$company,$input,$management,false);
    }
    public function dailyMarketplaceOrders(array $user,int $company,?string $day=null):array
    {
        $day??=SalesCalendar::day('now');
        if($day>=SalesPolicy::START){
            $permissions=new CustomerPermissions($this->db,$company);
            $permissions->require($user,'orders');
            Validation::date($day);
            $read=function()use($permissions,$user,$company,$day):?array{
                $clock=new \DateTimeImmutable('now',new \DateTimeZone('Europe/Istanbul'));
                $sales=new PolicySalesSnapshot($this->db,$user,$company,$clock,$day);
                $reports=$sales->read($day,$day);
                // Standalone order-only installations have no reporting channels.
                if(!$reports)return null;
                $money=$user['role']==='admin'||CustomerTurnoverDisplay::canView($permissions->access($user,$day));
                return PolicySalesSnapshot::home($reports,$day,$money,true,true);
            };
            $result=$this->db->pdo->inTransaction()?$read():$this->db->transaction($read);
            if($result!==null)return $result;
        }
        return $this->read($user,$company,['from'=>$day,'to'=>$day],false,true);
    }
    private function read(array $user,int $company,array $input,bool $management,bool $daily):array
    {
        $permissions=new CustomerPermissions($this->db,$company);
        $permissions->require($user,'orders');
        $query=ShipmentSearch::query($input['query']??'');
        $size=TablePageSize::resolve($input['pageSize']??null,self::PAGE_SIZE);
        $provider=$input['provider']??'all';$page=filter_var($input['page']??0,FILTER_VALIDATE_INT);
        $webEnabled=!$daily&&$company===1&&$permissions->isVizyona()&&$provider!=='shopify';
        if(!in_array($provider,['all',...array_keys(self::READ_PROVIDERS),...($webEnabled?[self::WEB]:[])],true)||$page===false||$page<0||$page>2000)Http::fail(400,'Sipariş filtresini kontrol edin.');
        $shopify=$provider==='shopify';
        if($shopify)ShopifyPageScope::requireAvailable($this->db,$company,$user);
        $providers=array_filter(self::READ_PROVIDERS,static fn(string $key):bool=>($key==='shopify')===$shopify,ARRAY_FILTER_USE_KEY);
        if($management)Security::admin($user);
        $province=$management?($input['province']??'all'):'all';
        if($province==='')$province='all';
        if($province!=='all'&&!in_array($province,TurkeyCities::ALL,true))Http::fail(400,'Geçerli bir il seçin.');
        $dates=[];$to=null;$history=false;
        if(!$management||($input['from']??'')!==''||($input['to']??'')!==''){
            $from=Validation::date($input['from']??null);$to=Validation::date($input['to']??null);$zone=new \DateTimeZone('Europe/Istanbul');
            $start=new \DateTimeImmutable($from.' 00:00:00',$zone);$end=new \DateTimeImmutable($to.' 23:59:59',$zone);
            $history=!$daily&&!$management&&($input['history']??'')==='1'&&$to<=SalesCalendar::day('now');
            if($from>$to||(!$management&&$start->diff($end)->days>365&&!$history))Http::fail(400,'Tarih aralığını kontrol edin.');
            $dates=[$history?PHP_INT_MIN:$start->getTimestamp(),$end->getTimestamp()];
        }
        $source='records';
        if(RecentOrderSchema::available($this->db)){
            $external=$this->db->mysql()?"JSON_UNQUOTE(JSON_EXTRACT(r.payload,'$.externalId'))":"JSON_EXTRACT(r.payload,'$.externalId')";
            $kind=$this->db->mysql()?"CONCAT('order_',a.provider)":"('order_'||a.provider)";
            // Completed financial snapshots take precedence; recent arrivals fill only missing orders.
            $source="(SELECT id,company_id,kind,payload,updated FROM records UNION ALL SELECT -a.id,a.company_id,$kind,a.payload,a.updated FROM recent_orders a WHERE NOT EXISTS (SELECT 1 FROM records r WHERE r.company_id=a.company_id AND r.kind=$kind AND $external=a.external_id)) order_rows";
        }
        if($daily)unset($providers['website']);
        $webProjects=$shopify||$daily?[]:WebsiteCommonOrders::projects($this->db,$company);
        $fiestaWeb=in_array(FiestaWebOrders::PROJECT,$webProjects,true);
        $includeWebsite=$webProjects&&in_array($provider,['all','website'],true);
        if($includeWebsite){
            // A second stock-linked site remains generic in "all" and cannot enter the Fiesta filter.
            $projects=$fiestaWeb&&$provider==='website'?[FiestaWebOrders::PROJECT]:$webProjects;
            $source=WebsiteCommonOrders::source($this->db,$source,$projects);
        }
        $json=fn($field)=>$this->db->mysql()?"JSON_UNQUOTE(JSON_EXTRACT(payload,'$.$field'))":"JSON_EXTRACT(payload,'$.$field')";
        $date=$json('createdAt');
        // Normalize mixed UTC/+03 timestamps before sorting, without decrypting/scanning every order in PHP.
        $timestamp=$this->db->mysql()?"(TIMESTAMPDIFF(SECOND,'1970-01-01',STR_TO_DATE(SUBSTRING($date,1,19),'%Y-%m-%dT%H:%i:%s'))-CASE WHEN SUBSTRING($date,20,1) IN ('+','-') THEN (CAST(SUBSTRING($date,21,2) AS SIGNED)*3600+CAST(SUBSTRING($date,24,2) AS SIGNED)*60)*CASE WHEN SUBSTRING($date,20,1)='-' THEN -1 ELSE 1 END ELSE 0 END)":"CAST(strftime('%s',$date) AS INTEGER)";
        $kinds=array_map(fn($key)=>'order_'.$key,$provider==='all'?array_keys($providers):[$provider]);
        $where='company_id=? AND kind IN ('.implode(',',array_fill(0,count($kinds),'?')).') AND '.$json('orders').'>0';
        if($provider===self::WEB)$where.=' AND 1=0';
        if($dates)$where.=' AND '.$timestamp.' BETWEEN ? AND ?';
        $args=[$company,...$kinds,...$dates];
        $visibility=CustomerSensitiveVisibility::flags($this->db,$user,$company,'orders',$to??null);
        // Daily aggregates must retain their original SQL exclusions.
        $statusOnly=!$daily&&!$visibility['cancellations']&&$permissions->protectsLifecycle($user);
        $amount=fn($field)=>'CAST(COALESCE('.$json($field).',0) AS '.($this->db->mysql()?'SIGNED':'INTEGER').')';
        $status=$input['status']??'all';
        $statuses=['all','pending','shipped','delivered'];
        if($visibility['cancellations'])$statuses[]='cancelled';
        if($visibility['returns'])$statuses[]='returned';
        if(!in_array($status,$statuses,true)||($daily&&$status!=='all'))Http::fail(400,'Geçersiz sipariş durumu.');
        if(!$visibility['cancellations']&&!$statusOnly)$where.=" AND UPPER(COALESCE(".$json('state').",'')) NOT IN ('CANCELED','CANCELLED','REFUSED') AND (".$amount('grossCents')."<=0 OR ".$amount('cancelCents')."<".$amount('grossCents').")";
        if(!$visibility['returns'])$where.=" AND UPPER(COALESCE(".$json('state').",'')) NOT IN ('RETURNED','REFUNDED') AND (".$amount('grossCents')."<=0 OR ".$amount('returnCents')."<".$amount('grossCents').")";
        if($daily){
            $showAmounts=$user['role']==='admin'||CustomerTurnoverDisplay::canView($permissions->access($user,$to));
            $gross="NULLIF(".$json('grossCents').",'null')";
            $remaining="NULLIF(".$json('amazonRemainingCents').",'null')";
            $gross="CASE WHEN kind='order_amazontr' AND ".$json('state')."='CANCELED' THEN COALESCE($remaining,$gross) ELSE $gross END";
            $sum=$showAmounts?"CASE WHEN COUNT($gross)=COUNT(*) THEN SUM(CAST($gross AS ".($this->db->mysql()?'SIGNED':'INTEGER').")) END":'NULL';
            $rows=$this->db->all("SELECT kind,COUNT(*) AS quantity,$sum AS cents FROM $source WHERE $where GROUP BY kind ORDER BY quantity DESC,kind",$args);
            $channels=[];
            foreach($rows as $row){
                $channels[]=['channel'=>$providers[substr($row['kind'],6)],'orders'=>(int)$row['quantity'],
                    'grossCents'=>$row['cents']===null?null:(int)$row['cents']];
            }
            return ['date'=>$to,'channels'=>$channels,'showAmounts'=>$showAmounts];
        }
        $web=[];
        if($webEnabled&&in_array($provider,['all',self::WEB],true)){
            $amounts=$user['role']==='admin'||CustomerTurnoverDisplay::canView($permissions->access($user,$to));
            try{$web=$this->webItems($dates,$visibility,$amounts,$management,$statusOnly);}
            catch(\Throwable $error){
                if($provider===self::WEB)throw $error;
                error_log('Vizyona Web order history unavailable');
            }
        }
        $ordering=$timestamp.' DESC,';
        if($includeWebsite)$ordering.="CASE WHEN kind<>'order_website' THEN CAST(id AS ".($this->db->mysql()?'SIGNED':'INTEGER').") END DESC,";
        $ordering.='id DESC';
        $webAmounts=!$fiestaWeb||!$includeWebsite||$user['role']==='admin'||CustomerTurnoverDisplay::canView($permissions->access($user,$to));
        return $this->db->transaction(function()use($user,$company,$page,$size,$where,$args,$ordering,$source,$query,$management,$province,$webProjects,$to,$providers,$history,$timestamp,$status,$statuses,$webEnabled,$web,$statusOnly,$fiestaWeb,$webAmounts){
            $historyRange=[];
            if($history&&($query!==''||$status!=='all'||$province!=='all')){
                $oldest=$this->db->one('SELECT MIN('.$timestamp.') AS first_time FROM '.$source.' WHERE '.$where,$args)['first_time']??null;
                $historyRange=['historyStart'=>$oldest===null?$to:SalesCalendar::day('@'.$oldest)];
            }
            if($query!==''||$province!=='all'||$status!=='all'){$result=(new OrderSearch($this->db,$this->details))->page($company,$source,$where,$args,$ordering,$page,$query,$management,$province,$size,$status,$web);$total=$result['total'];$page=$result['page'];$items=$result['items'];}
            else{
                $aggregate=$this->db->one('SELECT COUNT(*) AS n'.($history?',MIN('.$timestamp.') AS first_time':'').' FROM '.$source.' WHERE '.$where,$args);
                if($history)$historyRange=['historyStart'=>$aggregate['first_time']===null?$to:SalesCalendar::day('@'.$aggregate['first_time'])];
                $total=(int)$aggregate['n']+count($web);
                $page=min($page,max(0,(int)ceil($total/$size)-1));
                // At most count($web) marketplace rows can shift past the requested page.
                $offset=$page*$size;
                $start=max(0,$offset-count($web));
                $limit=$size+$offset-$start;
                $rows=$aggregate['n']?$this->db->all('SELECT id,kind,payload,updated FROM '.$source.' WHERE '.$where.' ORDER BY '.$ordering.' LIMIT '.$limit.' OFFSET '.$start,$args):[];
                $items=array_map(OrderSearch::item(...),$rows);
                if($web){
                    $stack=array_reverse($web);
                    $items=array_slice(OrderSearch::mergeWeb($items,$stack,true),$offset-$start,$size);
                }
            }
            if($history&&$web)$historyRange['historyStart']=min($historyRange['historyStart'],SalesCalendar::day($web[array_key_last($web)]['createdAt']));
            if($this->details){
                $regular=array_filter($items,static fn($item)=>$item['provider']!=='Vizyona Web');
                if($regular){
                    $resolved=$this->details->summaries($company,array_values($regular),true,$management);
                    $items=array_replace($items,array_combine(array_keys($regular),$resolved));
                }
            }
            if($statusOnly)$items=array_map(self::cancellationRow(...),$items);
            if($fiestaWeb)$items=array_map(static fn(array $item):array=>FiestaWebOrders::present($company,$item,$webAmounts),$items);
            $sync=[];$directProviders=$webProjects?['website'=>$fiestaWeb?FiestaWebOrders::LABEL:WebsiteCommonOrders::LABEL]:[];
            if($webEnabled)$directProviders[self::WEB]='Vizyona Web';
            foreach($providers as $key=>$name){
                if($key==='shopify'){
                    $state=ShopifySales::state($this->db,$company);
                    $job=$this->db->one('SELECT state FROM jobs WHERE company_id=? AND provider=?',[$company,$name]);
                    if($state||$job){
                        $sync[]=['provider'=>$name,'lastSuccessAt'=>$state['watermark']??null,'running'=>($job['state']??null)==='running'];
                        $directProviders[$key]=$name;
                    }
                    continue;
                }
                $row=$this->db->one('SELECT payload FROM records WHERE company_id=? AND kind=?',[$company,'sync_'.$key]);
                $value=$row?json_decode($row['payload'],true,64,JSON_THROW_ON_ERROR):[];
                if($row)$sync[]=['provider'=>$name,'lastSuccessAt'=>$value['recentOrders']['lastSuccessAt']??$value['watermark']??null,'running'=>isset($value['recentOrders'])?isset($value['recentOrders']['scan']):(isset($value['scanEnd'])||isset($value['scan'])||isset($value['page']))];
                if(isset(DirectMarketplaceTransfers::LABELS[$key])&&($row||$this->db->one('SELECT id FROM jobs WHERE company_id=? AND provider=?',[$company,$name]))){
                    $directProviders[$key]=$name;
                }
            }
            return CustomerSensitiveVisibility::financial($this->db,$user,$company,[...$historyRange,'orderStatuses'=>$statuses,'items'=>$items,'total'=>$total,'page'=>$page,'pageSize'=>$size,'hasMore'=>($page+1)*$size<$total,'sync'=>$sync,'directProviders'=>(object)$directProviders],page:'orders',through:$to);
        });
    }
}

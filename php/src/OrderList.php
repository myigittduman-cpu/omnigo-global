<?php
declare(strict_types=1);
namespace Omnigo;

/** Reads the existing marketplace snapshots; opening this page never calls a seller API. */
final class OrderList
{
    public const PAGE_SIZE=15;
    public const PROVIDERS=['koctas'=>'Koçtaş','n11'=>'n11','pazarama'=>'Pazarama','idefix'=>'idefix','hepsiburada'=>'Hepsiburada','pttavm'=>'PTT AVM','trendyol'=>'Trendyol'];
    public const READ_PROVIDERS=[...self::PROVIDERS,...DirectMarketplaceTransfers::LABELS,'website'=>WebsiteCommonOrders::LABEL];
    public function __construct(private Database $db,private ?OrderDetails $details=null){}
    public function listing(array $user,int $company,array $input,bool $management=false): array
    {
        return $this->read($user,$company,$input,$management,false);
    }
    public function dailyMarketplaceOrders(array $user,int $company,?string $day=null):array
    {
        $day??=SalesCalendar::day('now');
        return $this->read($user,$company,['from'=>$day,'to'=>$day],false,true);
    }
    private function read(array $user,int $company,array $input,bool $management,bool $daily):array
    {
        $permissions=new CustomerPermissions($this->db,$company);
        $permissions->require($user,'orders');
        $query=ShipmentSearch::query($input['query']??'');
        $size=TablePageSize::resolve($input['pageSize']??null,self::PAGE_SIZE);
        $provider=$input['provider']??'all';$page=filter_var($input['page']??0,FILTER_VALIDATE_INT);
        if(!in_array($provider,['all',...array_keys(self::READ_PROVIDERS)],true)||$page===false||$page<0||$page>2000)Http::fail(400,'Sipariş filtresini kontrol edin.');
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
        $includeWebsite=$webProjects&&in_array($provider,['all','website'],true);
        if($includeWebsite){
            $source=WebsiteCommonOrders::source($this->db,$source,$webProjects);
        }
        $json=fn($field)=>$this->db->mysql()?"JSON_UNQUOTE(JSON_EXTRACT(payload,'$.$field'))":"JSON_EXTRACT(payload,'$.$field')";
        $date=$json('createdAt');
        // Normalize mixed UTC/+03 timestamps before sorting, without decrypting/scanning every order in PHP.
        $timestamp=$this->db->mysql()?"(TIMESTAMPDIFF(SECOND,'1970-01-01',STR_TO_DATE(SUBSTRING($date,1,19),'%Y-%m-%dT%H:%i:%s'))-CASE WHEN SUBSTRING($date,20,1) IN ('+','-') THEN (CAST(SUBSTRING($date,21,2) AS SIGNED)*3600+CAST(SUBSTRING($date,24,2) AS SIGNED)*60)*CASE WHEN SUBSTRING($date,20,1)='-' THEN -1 ELSE 1 END ELSE 0 END)":"CAST(strftime('%s',$date) AS INTEGER)";
        $kinds=array_map(fn($key)=>'order_'.$key,$provider==='all'?array_keys($providers):[$provider]);
        $where='company_id=? AND kind IN ('.implode(',',array_fill(0,count($kinds),'?')).') AND '.$json('orders').'>0';
        if($dates)$where.=' AND '.$timestamp.' BETWEEN ? AND ?';
        $args=[$company,...$kinds,...$dates];
        $visibility=CustomerSensitiveVisibility::flags($this->db,$user,$company,'orders',$to??null);
        $amount=fn($field)=>'CAST(COALESCE('.$json($field).',0) AS '.($this->db->mysql()?'SIGNED':'INTEGER').')';
        $status=$input['status']??'all';
        $statuses=['all','pending','shipped','delivered'];
        if($visibility['cancellations'])$statuses[]='cancelled';
        if($visibility['returns'])$statuses[]='returned';
        if(!in_array($status,$statuses,true)||($daily&&$status!=='all'))Http::fail(400,'Geçersiz sipariş durumu.');
        if(!$visibility['cancellations'])$where.=" AND UPPER(COALESCE(".$json('state').",'')) NOT IN ('CANCELED','CANCELLED','REFUSED') AND (".$amount('grossCents')."<=0 OR ".$amount('cancelCents')."<".$amount('grossCents').")";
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
        $ordering=$timestamp.' DESC,';
        if($includeWebsite)$ordering.="CASE WHEN kind<>'order_website' THEN CAST(id AS ".($this->db->mysql()?'SIGNED':'INTEGER').") END DESC,";
        $ordering.='id DESC';
        return $this->db->transaction(function()use($user,$company,$page,$size,$where,$args,$ordering,$source,$query,$management,$province,$webProjects,$to,$providers,$history,$timestamp,$status,$statuses){
            $historyRange=[];
            if($history&&($query!==''||$status!=='all'||$province!=='all')){
                $oldest=$this->db->one('SELECT MIN('.$timestamp.') AS first_time FROM '.$source.' WHERE '.$where,$args)['first_time']??null;
                $historyRange=['historyStart'=>$oldest===null?$to:SalesCalendar::day('@'.$oldest)];
            }
            if($query!==''||$province!=='all'||$status!=='all'){$result=(new OrderSearch($this->db,$this->details))->page($company,$source,$where,$args,$ordering,$page,$query,$management,$province,$size,$status);$total=$result['total'];$page=$result['page'];$items=$result['items'];}
            else{
            $aggregate=$this->db->one('SELECT COUNT(*) AS n'.($history?',MIN('.$timestamp.') AS first_time':'').' FROM '.$source.' WHERE '.$where,$args);
            if($history)$historyRange=['historyStart'=>$aggregate['first_time']===null?$to:SalesCalendar::day('@'.$aggregate['first_time'])];
            $total=(int)$aggregate['n'];$page=min($page,max(0,(int)ceil($total/$size)-1));
            $rows=$this->db->all('SELECT id,kind,payload,updated FROM '.$source.' WHERE '.$where.' ORDER BY '.$ordering.' LIMIT '.$size.' OFFSET '.($page*$size),$args);
            $items=array_map(OrderSearch::item(...),$rows);
            }
            if($this->details)$items=$this->details->summaries($company,$items,true,$management);
            $sync=[];$directProviders=$webProjects?['website'=>WebsiteCommonOrders::LABEL]:[];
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

<?php
declare(strict_types=1);
namespace Omnigo;

/** A company-scoped, local-snapshot monthly report; no marketplace requests or settings writes. */
final class MonthlyClosingReport
{
    public const FIELDS=['turnoverCents','cancelledTurnoverCents','returnCents','afterReturnsCents','orders','cancelledOrders','returnedOrders','salesTurnoverCents','salesOrders'];
    public function __construct(private Database $db) {}
    public function report(array $user,int $company,string $month,?\DateTimeImmutable $clock=null):array
    {
        $policy=new CustomerPermissions($this->db,$company);
        $policy->require($user,'overview');
        if(!PortalCompanies::find($this->db,$company))Http::fail(404,'Mağaza bulunamadı.');
        $clock=($clock??new \DateTimeImmutable('now'))->setTimezone(new \DateTimeZone('Europe/Istanbul'));
        [$from,$to]=self::range($month,$clock);
        $access=$policy->access($user,$to);
        $protected=$policy->protectsLifecycle($user,$to);
        $detailed=$user['role']==='admin'||(!$protected&&CustomerTableVisibility::fromAccess($access,'overview')['returns']);
        $read=function()use($user,$company,$month,$clock,$from,$to,$access,$protected,$detailed){
            $currentCustomer=$from>=SalesPolicy::START&&$user['role']==='client';
            if($currentCustomer){
                // Use the same active channel list as the manager. Sales reads still run as the customer.
                $names=PolicySalesSnapshot::channels($this->db,$company,$user,$from,$to);
                $channels=array_map(static fn(string $name)=>['name'=>$name],$names);
            }else{
                $channels=CustomerMarketplaces::reportingChannels($this->db,$company,(new Repository($this->db))->records($company,'channels',$user));
                $channels=array_values(array_filter($channels,static fn($c)=>MarketplaceVisibility::visible($c['name'])&&($user['role']==='admin'||$c['status']==='active'||!empty($c['historical']))));
            }
            $manual=$from>=SalesPolicy::START?ManualSalesTotals::load($this->db,$company,$from,$to):null;
            $reader=$currentCustomer?new UndeliveredSalesReader($this->db,companies:[]):null;
            $sales=new SalesAnalytics($this->db,$reader,archive:new HistoricalSalesArchive($this->db),manualTotals:$manual);$rows=[];
            if($channels&&$user['role']==='admin'&&!in_array(ClosingSales::WEB,array_column($channels,'name'),true)
                &&ClosingSales::open($this->db,$company,new \DateTimeImmutable($from,$clock->getTimezone()),new \DateTimeImmutable($to,$clock->getTimezone()),false)?->webEntry()){
                $channels[]=['name'=>ClosingSales::WEB];
            }
            $coverageGap=false;
            foreach($channels as $channel){
                try{
                    $data=$sales->report($user,$company,$channel['name'],$from,$to,0,1,$clock);
                }catch(\Throwable $error){
                    if(!$currentCustomer||($error instanceof HttpError&&$error->getCode()!==404))throw $error;
                    // A selected connection can still be waiting for setup or a first import.
                    error_log('Monthly channel unavailable ('.get_class($error).')');
                    $data=['available'=>false];
                }
                $available=($data['available']??false)===true;$totals=$data['totals']??[];
                $partial=$available&&(!empty($data['partialHistory'])||(new \DateTimeImmutable($data['asOf']??'1970-01-01'))->setTimezone($clock->getTimezone())->format('Y-m-d')<$to);
                if($currentCustomer&&$partial&&empty($totals['orders']))$available=false;
                $coverageGap=$coverageGap||!$available||$partial;
                $row=['channel'=>$channel['name'],'state'=>!$available?'unavailable':($partial?'partial':'complete'),
                    'message'=>!$available?($data['message']??'Veri bekleniyor'):($partial?'Eksik tarih kapsamı':'Aktarılmış kayıtlar doğrulandı'),
                    'coverageFrom'=>$data['coverageFrom']??null,'asOf'=>$data['asOf']??null];
                foreach(self::FIELDS as $field)$row[$field]=$available?($totals[$field]??null):null;
                if(($data['refundsVerified']??false)!==true)$row['returnCents']=$row['returnedOrders']=null;
                if($row['salesTurnoverCents']!==null&&$row['returnCents']!==null){
                    $row['afterReturnsCents']=$from>=SalesPolicy::START
                        ?($totals['policyRevenueCents']??null):$row['salesTurnoverCents']-$row['returnCents'];
                }
                if($currentCustomer){
                    foreach(['policyGrossCents','policyAdjustmentCents','policyRevenueCents'] as $field){
                        $row[$field]=$available?($totals[$field]??null):null;
                    }
                    if($available&&$row['policyRevenueCents']===null){
                        $row['state']='partial';
                        $row['message']='Tutar doğrulanmayı bekliyor';
                    }
                }
                $rows[]=$row;
            }
            if($currentCustomer){
                $start=new \DateTimeImmutable($from,$clock->getTimezone());
                $end=min($clock,(new \DateTimeImmutable($to,$clock->getTimezone()))->setTime(23,59,59,999999));
                foreach((new AdminMonthClosing($this->db))->customerWebRows($company,$start,$end,$manual) as $web){
                    $coverageGap=$coverageGap||$web['state']!=='complete';
                    $rows[]=$web;
                }
            }
            $result=self::summarize($rows);
            if($currentCustomer){
                $fields=['orders'];
                if(CustomerTurnoverDisplay::canView($access)){
                    array_push($fields,'policyGrossCents','policyAdjustmentCents','policyRevenueCents');
                }
                $allowed=array_flip($fields);
                $total=array_fill_keys($fields,0);
                foreach($result['rows'] as &$row){
                    $row=array_intersect_key($row,$allowed+array_flip(['channel','state','message']));
                    foreach($fields as $field)$total[$field]=isset($total[$field],$row[$field])?$total[$field]+$row[$field]:null;
                }
                unset($row);
                // A channel with missing coverage must never make a subtotal look like a full closing.
                $result['totals']=$result['rows']&&!$coverageGap?$total:array_fill_keys($fields,null);
                return $result+compact('month','from','to','fields')+['salesPolicy'=>true,'inProgress'=>$clock->format('Y-m')===$month];
            }
            return self::visible([...$result,'month'=>$month,'from'=>$from,'to'=>$to,'inProgress'=>$clock->format('Y-m')===$month],$user['role']==='admin',$access,$protected,$detailed);
        };
        return $this->db->pdo->inTransaction()?$read():$this->db->transaction($read);
    }
    public static function range(string $month,\DateTimeImmutable $clock):array
    {
        if(!preg_match('/^\d{4}-(?:0[1-9]|1[0-2])$/D',$month))Http::fail(400,'Geçerli bir ay seçin.');
        $clock=$clock->setTimezone(new \DateTimeZone('Europe/Istanbul'));
        if($month>'9999-12'||$month<'2000-01'||$month>$clock->format('Y-m'))Http::fail(400,'Bugün veya öncesindeki bir ayı seçin.');
        $start=new \DateTimeImmutable($month.'-01',$clock->getTimezone());
        return [$start->format('Y-m-d'),min($start->format('Y-m-t'),$clock->format('Y-m-d'))];
    }
    public static function summarize(array $rows):array
    {
        $total=array_fill_keys(self::FIELDS,0);$missing=0;
        foreach($rows as $row){
            if($row['state']!=='complete')$missing++;
            if($row['state']==='unavailable')continue;
            foreach(self::FIELDS as $field)$total[$field]=$total[$field]===null||($row[$field]??null)===null?null:$total[$field]+$row[$field];
        }
        if(!$rows||count(array_filter($rows,fn($r)=>$r['state']!=='unavailable'))===0)$total=array_fill_keys(self::FIELDS,null);
        return ['rows'=>$rows,'totals'=>$total,'partial'=>$missing>0||!$rows,'missingChannels'=>$missing];
    }
    public static function visible(array $result,bool $admin,array $access,bool $protected=false,bool $detailed=false):array
    {
        $flags=$admin?CustomerTableVisibility::ALL:CustomerTableVisibility::fromAccess($access,'overview');
        if($protected&&!$admin){
            $flags=CustomerTableVisibility::NONE;
            $result['vizyonaClient']=true;
            $project=static function(array $row):array{
                $row['turnoverCents']=$row['salesTurnoverCents']??null;
                $row['orders']=$row['salesOrders']??null;
                return $row;
            };
            $result['rows']=array_map($project,$result['rows']);
            $result['totals']=$project($result['totals']);
        }
        $money=$admin||CustomerTurnoverDisplay::canView($access);
        $full=$admin||(!$protected&&$flags['cancellations']&&$flags['returns']&&$flags['afterCancellationTurnover']);
        $fields=array_values(array_filter(self::FIELDS,static fn($field)=>match($field){
            'turnoverCents'=>$money&&($full||$protected),
            'orders'=>$full||$protected,
            'returnCents'=>$money&&$detailed&&$flags['returns'],
            'afterReturnsCents'=>$money&&$detailed&&$full&&$flags['returns'],
            'returnedOrders'=>$detailed&&$flags['returns'],
            'cancelledTurnoverCents'=>$money&&$flags['cancellations'],
            'cancelledOrders'=>$flags['cancellations'],
            'salesTurnoverCents'=>$money&&!$full&&$flags['afterCancellationTurnover'],
            'salesOrders'=>!$protected&&!$full,
        }));
        $result['fields']=$fields;$allowed=array_flip($fields);
        if($admin)$allowed+=array_flip(['salesTurnoverCents','salesOrders']);
        foreach($result['rows'] as &$row)$row=array_intersect_key($row,array_flip(['channel','state','message','coverageFrom','asOf'])+$allowed);
        unset($row);$result['totals']=array_intersect_key($result['totals'],$allowed);
        return $result;
    }
}

<?php
declare(strict_types=1);
namespace Omnigo;

use DateTimeImmutable;
use DateTimeZone;

final class AssistantSales
{
    public function __construct(private readonly Database $db) {}

    /** @param-out list<array{label:string,cents:int}> $bars */
    public function answer(array $user,int $company,string $intent,string $question,array &$bars=[]): string
    {
        $bars=[];
        if($company<1||(int)($user['id']??0)<1||!empty($user['websiteOnly']))return '';
        try{
            $report=$this->read($user,$company,$intent,$question,$bars);
            return preg_replace('~\b(\d{4})-(\d{2})-(\d{2})\b~','$3/$2/$1',$report)??$report;
        }catch(HttpError){
            return '';
        }catch(\Throwable){
            return $intent==='summary'?'':'Rapor verileri şu anda doğrulanamadı.';
        }
    }

    private function read(array $user,int $company,string $intent,string $question,array &$bars): string
    {
        $admin=($user['role']??null)==='admin';
        if(!$admin&&(($user['role']??null)!=='client'||(int)($user['company_id']??0)!==$company))return '';
        if($intent==='compare'&&(!$admin||!empty($user['company_id'])))return '';
        if(!$this->db->one('SELECT id FROM companies WHERE id=?',[$company]))return '';
        $today=new DateTimeImmutable('today',new DateTimeZone('Europe/Istanbul'));
        [$from,$to]=$intent==='summary'?[$today->format('Y-m-d'),$today->format('Y-m-d')]:self::period($today,$question,$intent);
        $access=$admin?[]:(new CustomerPermissions($this->db,$company))->access($user,$to);
        $allowed=static fn(string $page):bool=>$admin||!empty($access['grants'][$page]['view']);
        $amounts=$admin||CustomerTurnoverDisplay::canView($access);
        if($intent==='payouts')return $allowed('payments')&&$amounts?$this->payouts($user,$company,$today):'';
        if($intent==='profit')return $allowed('financeProfitability')&&$amounts?$this->profit($user,$company,$from,$to):'';
        if($intent==='compare'){
            $lines=[];
            foreach($this->db->all('SELECT id,name FROM companies ORDER BY id') as $store){
                $lines[]=$store['name'].' · '.$this->sales($user,(int)$store['id'],$from,$to,'analytics','compare');
            }
            return implode("\n",$lines);
        }
        if(!in_array($intent,['summary','sales','anomaly'],true))return '';
        $page='analytics';
        if(!$allowed($page)){
            if($intent!=='summary')return '';
            $page=$allowed('overviewSales')?'overviewSales':'overview';
            if(!$allowed($page))return '';
        }
        return $this->sales($user,$company,$from,$to,$page,$intent,$bars);
    }

    private static function period(DateTimeImmutable $today,string $question,string $intent): array
    {
        $from=$to=$today;
        if(preg_match('/(?:geçen|önceki) aya göre/iu',$question)){
            $from=$today->modify('first day of this month');
        }elseif(preg_match('/geçen ay|önceki ay/iu',$question)){
            $from=$today->modify('first day of last month');
            $to=$today->modify('last day of last month');
        }elseif(preg_match('/bu ay|aylık/iu',$question)){
            $from=$today->modify('first day of this month');
        }elseif(preg_match('/son\s+(\d{1,2})\s*gün/iu',$question,$days)&&(int)$days[1]>0){
            $from=$today->modify('-'.((int)$days[1]-1).' days');
        }elseif(preg_match('/geçen hafta|önceki hafta/iu',$question)){
            $from=$today->modify('monday last week');
            $to=$today->modify('sunday last week');
        }elseif(preg_match('/bu hafta/iu',$question)){
            $from=$today->modify('monday this week');
        }elseif(preg_match('/dün/iu',$question)&&!preg_match('/bugün/iu',$question)){
            $from=$to=$today->modify('-1 day');
        }elseif(preg_match('/hafta/iu',$question)||($intent==='anomaly'&&!preg_match('/bugün/iu',$question))){
            $from=$today->modify('-6 days');
        }elseif($intent==='profit'&&!preg_match('/bugün|günlük|bugun|gunluk/iu',$question)){
            $from=$today->modify('-29 days');
        }
        return [$from->format('Y-m-d'),$to->format('Y-m-d')];
    }

    private static function money(int $cents): string
    {
        return number_format($cents/100,2,',','.').' TL';
    }

    private function sales(array $user,int $company,string $from,string $to,string $page,string $intent,array &$bars=[]): string
    {
        $report=(new ReportingService($this->db,new HistoricalSalesArchive($this->db)))->report($user,$company,$from,$to,allowPartial:true);
        $period=$from===$to?$from:$from.' – '.$to;
        if(!$report['totals'])return $period.' için doğrulanmış satış verisi bulunamadı.';
        $channels=[];
        if(in_array($intent,['sales','anomaly'],true)){
            foreach($report['series'] as $series){
                if($series['available']&&is_array($series['totals'])){
                    $channels[]=['name'=>$series['channel'],'totals'=>$series['totals']];
                }
            }
        }
        // Only aggregate fields from the portal projection may enter the assistant context.
        $visible=CustomerSensitiveVisibility::financial($this->db,$user,$company,[
            'totals'=>$report['totals'],'previousTotals'=>$report['previousTotals'],'to'=>$to,'channels'=>$channels,
        ],true,$page);
        $admin=$user['role']==='admin';
        $count=$admin?'salesOrders':'orders';
        $revenue=$admin?'salesTurnoverCents':'turnoverCents';
        // Use the same single revenue figure for totals, comparisons, rankings and chart bars.
        $salesRow=static function(array $row)use($admin,$revenue,$count):array{
            if(array_key_exists('policyRevenueCents',$row)){
                $row[$revenue]=$row['policyRevenueCents'];
                $row[$count]=$row['orders']??null;
            }elseif($admin&&($row['closingBreakdown']??false)===true){
                $row['salesTurnoverCents']=isset($row['salesTurnoverCents'],$row['returnCents'])
                    ?$row['salesTurnoverCents']-$row['returnCents']:null;
            }
            return $row;
        };
        $format=static function(array $row)use($count,$revenue):string{
            $parts=[];
            if(isset($row[$count]))$parts[]=$row[$count].' sipariş';
            if(isset($row[$revenue]))$parts[]='Toplam Ciro '.self::money($row[$revenue]);
            return $parts?implode(', ',$parts):'Doğrulanmış toplam yok';
        };
        $current=$salesRow($visible['totals']);
        $lines=[$period.' · '.$format($current).'.'];
        if($report['availableChannels']<$report['selectedChannels']){
            $lines[]="Kısmi kapsam ({$report['availableChannels']}/{$report['selectedChannels']} kanal).";
        }
        if(in_array($intent,['sales','anomaly'],true)){
            $previous=isset($visible['previousTotals'])?$salesRow($visible['previousTotals']):null;
            if(!$previous)$lines[]='Karşılaştırma için eşleşen dönem verisi eksik.';
            else{
                $lines[]=$report['previousFrom'].' – '.$report['previousTo'].' · '.$format($previous).'.';
                foreach([$count=>'Sipariş sayısı',$revenue=>'Ciro'] as $field=>$label){
                    if(!isset($current[$field],$previous[$field])||$previous[$field]<=0)continue;
                    $ratio=($current[$field]-$previous[$field])/$previous[$field];
                    $change=$ratio==0?'değişmedi':'%'.number_format(abs($ratio)*100,1,',','.').($ratio<0?' düştü':' arttı');
                    $lines[]=$label.' '.$change.'.';
                    if($intent==='anomaly'&&$ratio<=-0.2)$lines[]=$label.' için %20 düşüş eşiğine ulaşıldı.';
                }
            }
        }
        $answer=implode(' ',$lines);
        if(!empty($visible['channels'])){
            $answer.="\nSeçilen dönemde pazaryeri performansı";
            $ranked=[];
            foreach($visible['channels'] as $channel){
                $totals=$salesRow($channel['totals']);
                $answer.="\n".$channel['name'].' · '.$format($totals);
                $cents=$totals[$revenue]??null;
                if(is_int($cents)&&$cents>0)$ranked[]=['label'=>$channel['name'],'cents'=>$cents];
            }
            usort($ranked,static fn(array $a,array $b):int=>$b['cents']<=>$a['cents']);
            $bars=array_slice($ranked,0,5);
        }
        return $answer;
    }

    private function payouts(array $user,int $company,DateTimeImmutable $today): string
    {
        $from=$today->format('Y-m-d');
        $to=$today->modify('+6 days')->format('Y-m-d');
        $calendar=(new PaymentCalendar($this->db))->report($user,$company,$from,$to,'all',true,false);
        $confirmed=$estimated=0;
        $dates=[];
        foreach($calendar['upcoming']['periodItems']??[] as $item){
            $day=$item['date'];
            $amount=$item['amountCents']??null;
            if($day<$from||$day>$to||!is_int($amount)||$amount<=0||PaymentApproval::isApproved($item))continue;
            if($item['verification']==='confirmed')$confirmed+=$amount;
            else $estimated+=$amount;
            $channel=trim((string)($item['channel']??''));
            if($channel==='')$channel='Pazaryeri belirtilmemiş';
            $dates[$day][$channel]=($dates[$day][$channel]??0)+$amount;
        }
        if(!$dates)return "$from – $to için takvimde bekleyen hakediş kaydı görünmüyor.";
        ksort($dates);
        $lines=["$from – $to beklenen hakedişler. Kesinleşen ".self::money($confirmed).', tahmini '.self::money($estimated).'.'];
        $lines[]='Beklenen ödeme tarihleri';
        foreach($dates as $day=>$channels){
            ksort($channels,SORT_NATURAL|SORT_FLAG_CASE);
            foreach($channels as $channel=>$amount){
                $lines[]="$channel, $day · ".self::money($amount);
            }
            if(count($channels)>1)$lines[]="Gün toplamı, $day · ".self::money(array_sum($channels));
        }
        $lines[]='Günlük toplamlar tahmini ödemeleri de içerebilir. Bankaya yatış günü değişebilir.';
        return implode("\n",$lines);
    }

    private function profit(array $user,int $company,string $from,string $to): string
    {
        $service=new ProfitabilityReport($this->db);
        $count=$sum=$read=0;
        for($page=1;$page<=10;$page++){
            $result=$service->read($user,$company,compact('from','to','page')+['channel'=>'all','pageSize'=>100]);
            foreach($result['rows'] as $row){
                ++$read;
                if($row['status']!=='reconciled'||($row['currentPurchaseCost']??true)!==false
                    ||!isset($row['afterDeductionsCents'],$row['purchaseCents'])||$row['purchaseCents']<=0)continue;
                ++$count;
                $sum+=$row['afterDeductionsCents']-$row['purchaseCents'];
            }
            if(!$result['rows']||$read>=$result['total'])break;
        }
        $coverage="$from – $to · Toplam {$result['total']} kaydın $read tanesi incelendi. ";
        return $coverage.($count?"Maliyeti ve ekstresi doğrulanmış $count siparişte kesintiler ve ürün maliyeti sonrası fark ".self::money($sum).'.'
            :'Kâr hesabı için yeterli doğrulanmış maliyet ve ekstre verisi yok.');
    }
}

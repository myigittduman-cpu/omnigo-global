<?php
declare(strict_types=1);
namespace Omnigo;

/** A complete snapshot of deduction invoices, separate from net payouts and order commissions. */
final class TrendyolDeductionInvoices
{
    public static function start(int $now):array
    {
        $from=(new \DateTimeImmutable('@'.$now))->setTimezone(new \DateTimeZone('Europe/Istanbul'))
            ->setTime(0,0)->modify('-41 days')->getTimestamp()*1000;
        return ['start'=>$from,'from'=>$from,'through'=>$now*1000,'page'=>0,'items'=>[]];
    }

    public static function query(array $scan):array
    {
        return ['startDate'=>$scan['from'],'endDate'=>min($scan['through'],$scan['from']+14*86400000-1),
            'transactionType'=>'DeductionInvoices','size'=>500,'page'=>$scan['page']];
    }

    public static function collect(array $scan,array $reply,string $seller):array
    {
        $query=self::query($scan);
        $rows=$reply['content']??null;
        $count=$reply['totalElements']??null;
        if(!is_array($rows)||!array_is_list($rows)||!is_int($count)||$count<0||$count>2000
            ||($reply['page']??null)!==$scan['page']||($reply['size']??null)!==500
            ||($scan['total']??$count)!==$count||count($rows)!==min(500,max(0,$count-500*$scan['page'])))throw new SyncFailure(422);
        foreach($rows as $row){
            if(!is_array($row)||(string)($row['sellerId']??'')!==$seller)throw new SyncFailure(403);
            $id=(string)($row['id']??'');
            $at=$row['transactionDate']??null;
            $debt=ProfitabilityFinancialEvidence::cents($row['debt']??null);
            $credit=ProfitabilityFinancialEvidence::cents($row['credit']??null);
            $type=$row['transactionType']??null;
            $doc=$row['commissionInvoiceSerialNumber']??'';
            $order=(string)($row['orderNumber']??'');
            if(!is_int($at)||$at<$query['startDate']||$at>$query['endDate']||!in_array($row['currency']??null,['TRY','TL'],true)
                ||($row['affiliate']??null)!=='TRENDYOLTR'||$debt===null||$credit===null||min($debt,$credit)<0
                ||$id===''||strlen($id)>200||isset($scan['items'][$id])||!is_string($type)||strlen($type)>240
                ||!is_string($doc)||strlen($doc)>100||strlen($order)>80)throw new SyncFailure(422);
            $date=ProfitabilityCommission::day(intdiv($at,1000));
            $amount=$debt-$credit;
            $scan['items'][$id]=compact('date','amount','type','doc','order');
        }
        if(($scan['page']+1)*500<$count){
            $scan['total']=$count;
            $scan['page']++;
        }elseif($query['endDate']<$scan['through']){
            unset($scan['total']);
            $scan['page']=0;
            $scan['from']=$query['endDate']+1;
        }else $scan['page']=null;
        return $scan;
    }

    public static function penalty(string $type):bool
    {
        return in_array($type,['Tedarik Edememe','Geç Kargolama','Geç Gönderim','İptal Cezası'],true);
    }

    public static function report(array $published,string $from,string $to,bool $includeDocument=false):?array
    {
        $snapshot=$published['deductions']??null;
        if(!$snapshot)return null;
        $first=ProfitabilityCommission::day(intdiv($snapshot['start'],1000));
        $last=ProfitabilityCommission::day(intdiv($snapshot['through'],1000));
        $items=[];$penalties=0;
        foreach($snapshot['items'] as $row){
            if($row['date']<$from||$row['date']>$to)continue;
            $row['penalty']=self::penalty($row['type']);
            if($row['penalty'])$penalties+=$row['amount'];
            if(!$includeDocument)unset($row['doc'],$row['target']);
            $items[]=$row;
        }
        usort($items,static fn($a,$b)=>strcmp($b['date'],$a['date']));
        return compact('items','first','last','penalties')+['checkedAt'=>intdiv($snapshot['through'],1000)];
    }
}

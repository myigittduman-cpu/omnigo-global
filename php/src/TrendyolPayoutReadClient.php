<?php
declare(strict_types=1);
namespace Omnigo;

/** Payment orders and sale earnings are independent, read-only ledgers. */
final class TrendyolPayoutReadClient
{
    public function __construct(private ?QuestionReadTransport $transport=null){}
    public function page(array $settings,int $page,int $deadline):array
    {
        $seller=(string)($settings['supplierId']??'');
        if($page<0||$page>99)throw new SyncFailure(422);
        return self::parse($this->request($settings,'payment-order',['page'=>$page,'size'=>10],$deadline),$seller,$page);
    }

    public function deductions(array $settings,array $scan,int $deadline):array
    {
        $reply=$this->request($settings,'otherfinancials',TrendyolDeductionInvoices::query($scan),$deadline);
        return TrendyolDeductionInvoices::collect($scan,$reply,(string)$settings['supplierId']);
    }

    private function request(array $settings,string $resource,array $query,int $deadline): array
    {
        $seller=(string)($settings['supplierId']??'');
        if(empty($settings['enabled'])||!preg_match('/^[1-9][0-9]{0,15}$/D',$seller)||empty($settings['apiKey'])||empty($settings['apiSecret']))throw new SyncFailure(401);
        $body=($this->transport??new QuestionReadTransport())->read('https://apigw.trendyol.com/integration/finance/che/sellers/'.$seller.'/'.$resource.'?'.http_build_query($query),
            ['Accept: application/json','Authorization: Basic '.base64_encode($settings['apiKey'].':'.$settings['apiSecret']),'User-Agent: '.$seller.' - OmnigoGlobal'],$deadline);
        try{$reply=json_decode($body,true,64,JSON_THROW_ON_ERROR|JSON_BIGINT_AS_STRING);}catch(\JsonException){throw new SyncFailure(502);}
        if(!is_array($reply))throw new SyncFailure(502);
        return $reply;
    }

    /** Only aggregate commission-adjusted sales. Returns, taxes and other deductions are separate. */
    public function sales(array $settings,array $scan,int $deadline): array
    {
        $page=$scan['page'];
        $from=$scan['from'];
        $until=$scan['until'];
        if($page<0||$page>=50||$until<$from||$until-$from>=15*86400000)throw new SyncFailure(422);
        $reply=$this->request($settings,'settlements',['startDate'=>$from,'endDate'=>$until,
            'transactionType'=>'Sale','page'=>$page,'size'=>500],$deadline);
        $rows=$reply['content']??null;
        $total=$reply['totalElements']??null;
        $pages=$reply['totalPages']??null;
        if(!is_array($rows)||!array_is_list($rows)||!is_int($total)||$total<0||$total>25000
            ||($reply['page']??null)!==$page||($reply['size']??null)!==500
            ||($pages!==intdiv($total+499,500)&&!($total===0&&$pages===1))
            ||($scan['total']??$total)!==$total||count($rows)!==min(500,max(0,$total-$page*500)))throw new SyncFailure(422);
        $zone=new \DateTimeZone('Europe/Istanbul');
        $day=static fn(int $ms):string=>(new \DateTimeImmutable('@'.intdiv($ms,1000)))->setTimezone($zone)->format('Y-m-d');
        foreach($rows as $row){
            if(!is_array($row)||(string)($row['sellerId']??'')!==(string)$settings['supplierId'])throw new SyncFailure(403);
            $id=(string)($row['id']??'');
            $at=$row['transactionDate']??null;
            $due=$row['paymentDate']??null;
            $revenue=TrendyolSaleCommission::units($row['sellerRevenue']??null);
            $fee=TrendyolSaleCommission::units($row['commissionAmount']??null);
            if(!preg_match('/^[1-9][0-9]{0,19}$/D',$id)||isset($scan['seen'][$id])
                ||!in_array($row['transactionType']??null,['Sale','Satış'],true)
                ||($row['affiliate']??null)!=='TRENDYOLTR'||!in_array($row['currency']??'TRY',['TRY','TL'],true)
                ||!is_int($at)||$at<$from||$at>$until
                ||($due!==null&&(!is_int($due)||$due<946674000000||$due>4102434000000))
                ||$revenue===null||$fee===null||TrendyolSaleCommission::units($row['debt']??null)!==0
                ||TrendyolSaleCommission::units($row['credit']??null)!==$revenue+$fee)throw new SyncFailure(422);
            $scan['seen'][$id]=true;
            $date=$day($at);
            $maturity=$due===null?'':$day($due);
            $sum=$scan['days'][$date][$maturity]??0;
            if($sum>PHP_INT_MAX-500000-$revenue)throw new SyncFailure(422);
            $scan['days'][$date][$maturity]=$sum+$revenue;
        }
        $scan['total']=$total;
        $scan['page']=$page+1<$pages?$page+1:null;
        if($scan['page']===null&&count($scan['seen'])!==$total)throw new SyncFailure(422);
        return $scan;
    }
    public static function parse(mixed $reply,string $seller,int $page):array
    {
        $rows=$reply['content']??null;$total=$reply['totalElements']??null;$pages=$reply['totalPages']??null;
        if(!is_array($rows)||!array_is_list($rows)||!is_int($total)||$total<0||$total>1000||($reply['page']??null)!==$page||($reply['size']??null)!==10||!is_int($pages)||($pages!==intdiv($total+9,10)&&!($total===0&&$pages===1))||count($rows)!==min(10,max(0,$total-$page*10)))throw new SyncFailure(422);
        $entries=[];
        foreach($rows as $raw){
            if((string)($raw['sellerId']??'')!==$seller)throw new SyncFailure(403);
            $id=(string)($raw['id']??'');$amount=$raw['amount']??null;$at=$raw['payoutDate']??null;
            if(!preg_match('/^[1-9][0-9]{0,19}$/D',$id)||($raw['status']??null)!=='PAID'||($raw['paymentType']??null)!=='PAYMENT'||($raw['regionCode']??null)!=='TR'||!is_int($at)||$at<946674000000||$at>4102434000000||(!is_string($amount)&&!is_int($amount)&&!is_float($amount))||!preg_match('/^[0-9]{1,10}(?:\.[0-9]{1,2})?$/D',(string)$amount))throw new SyncFailure(422);
            $parts=explode('.',(string)$amount);$cents=(int)$parts[0]*100+(int)str_pad($parts[1]??'',2,'0');if($cents<=0||$cents>100000000000)throw new SyncFailure(422);
            $day=(new \DateTimeImmutable('@'.intdiv($at,1000)))->setTimezone(new \DateTimeZone('Europe/Istanbul'))->format('Y-m-d');$key=hash('sha256','trendyol:payment:'.$id);
            if(isset($entries[$key]))throw new SyncFailure(409);
            $entries[$key]=['key'=>$key,'transactionDate'=>$day,'expectedDate'=>$day,'netCents'=>$cents,'state'=>'sent'];
        }
        return ['entries'=>array_values($entries),'count'=>$total,'cursor'=>$page+1<$pages?$page+1:null];
    }
}

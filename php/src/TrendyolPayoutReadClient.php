<?php
declare(strict_types=1);
namespace Omnigo;

/** Official PAID payment orders, read only. Bank receipt approval remains a separate manual action. */
final class TrendyolPayoutReadClient
{
    public function __construct(private ?QuestionReadTransport $transport=null){}
    public function page(array $settings,int $page,int $deadline):array
    {
        $seller=(string)($settings['supplierId']??'');
        if(empty($settings['enabled'])||!preg_match('/^[1-9][0-9]{0,15}$/D',$seller)||empty($settings['apiKey'])||empty($settings['apiSecret']))throw new SyncFailure(401);
        if($page<0||$page>99)throw new SyncFailure(422);
        $body=($this->transport??new QuestionReadTransport())->read('https://apigw.trendyol.com/integration/finance/che/sellers/'.$seller.'/payment-order?'.http_build_query(['page'=>$page,'size'=>10]),
            ['Accept: application/json','Authorization: Basic '.base64_encode($settings['apiKey'].':'.$settings['apiSecret']),'User-Agent: '.$seller.' - OmnigoGlobal'],$deadline);
        try{$reply=json_decode($body,true,64,JSON_THROW_ON_ERROR|JSON_BIGINT_AS_STRING);}catch(\JsonException){throw new SyncFailure(502);}
        return self::parse($reply,$seller,$page);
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

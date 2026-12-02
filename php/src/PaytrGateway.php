<?php
declare(strict_types=1);
namespace Omnigo;

/** İlk sürüm yalnız test işlemi üretir. Kart verisi Omnigo'ya gelmez. */
final class PaytrGateway
{
    public function __construct(private CommerceTransport $http){}
    public function initialize(array $config,array $order,string $oid,string $returnUrl):array
    {
        if(($config['mode']??'')!=='test')throw new CommerceFailure('PayTR canlı tahsilatı kapalı.');
        if(!preg_match('/^[a-zA-Z0-9]{1,64}$/D',$oid))throw new CommerceFailure('Ödeme kimliği geçersiz.');
        $buyer=$order['buyer'];$basket=base64_encode(CommerceTransport::json(array_map(static fn($p)=>[$p['title'],CommerceTransport::money($p['unitCents']),$p['quantity']],$order['lines'])));
        $values=['merchant_id'=>$config['merchantId'],'user_ip'=>CommerceCheckout::ip($order['ip']),'merchant_oid'=>$oid,'email'=>$buyer['email'],'payment_amount'=>(string)$order['amountCents'],'user_basket'=>$basket,'no_installment'=>'1','max_installment'=>'0','currency'=>'TL','test_mode'=>'1'];
        $hash=implode('',array_values($values));$values['paytr_token']=base64_encode(hash_hmac('sha256',$hash.$config['merchantSalt'],$config['merchantKey'],true));
        $values+=[ 'debug_on'=>'0','user_name'=>mb_substr($buyer['name'].' '.$buyer['surname'],0,60),'user_address'=>$buyer['address'],'user_phone'=>$buyer['phone'],'merchant_ok_url'=>$returnUrl,'merchant_fail_url'=>$returnUrl,'timeout_limit'=>'15','lang'=>'tr'];
        $r=CommerceTransport::accept($this->http->send('POST','https://www.paytr.com/odeme/api/get-token',['Content-Type: application/x-www-form-urlencoded'],http_build_query($values,'','&',PHP_QUERY_RFC3986)));
        if(($r['status']??'')!=='success'||!is_string($r['token']??null)||!preg_match('/^[a-zA-Z0-9_-]{16,256}$/D',$r['token']))throw new CommerceFailure('PayTR test ödeme formu oluşturulamadı; bağlantı bilgilerini kontrol edin.');
        return ['token'=>$r['token'],'paymentUrl'=>'https://www.paytr.com/odeme/guvenli/'.$r['token'],'paymentStatus'=>'awaiting','testMode'=>true];
    }
    public static function verify(array $config,array $post,string $oid,int $amount):string
    {
        foreach(['merchant_oid','status','total_amount','hash'] as $field)if(!is_string($post[$field]??null))Http::fail(400,'Ödeme bildirimi geçersiz.');
        if($post['merchant_oid']!==$oid||!in_array($post['status'],['success','failed'],true)||!preg_match('/^(0|[1-9][0-9]{0,11})$/D',$post['total_amount']))Http::fail(400,'Ödeme bildirimi geçersiz.');
        $signature=base64_encode(hash_hmac('sha256',$oid.$config['merchantSalt'].$post['status'].$post['total_amount'],$config['merchantKey'],true));
        if(!hash_equals($signature,$post['hash']))Http::fail(403,'Ödeme bildirimi doğrulanamadı.');
        if(($config['mode']??'')!=='test'||($post['test_mode']??null)!=='1')Http::fail(409,'Ödeme ortamı eşleşmiyor.');
        if($post['status']==='success'&&(int)$post['total_amount']!==$amount)Http::fail(409,'Ödeme tutarı eşleşmiyor.');
        return $post['status']==='success'?'test_paid':'failed';
    }
}

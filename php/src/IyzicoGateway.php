<?php
declare(strict_types=1);
namespace Omnigo;

final class IyzicoGateway
{
    public function __construct(private CommerceTransport $http){}
    public static function signature(array $values,string $secret):string{return hash_hmac('sha256',implode(':',$values),$secret);}
    public static function authorization(string $path,string $body,array $config,string $nonce):string
    {return 'IYZWSv2 '.base64_encode('apiKey:'.$config['apiKey'].'&randomKey:'.$nonce.'&signature:'.hash_hmac('sha256',$nonce.$path.$body,$config['secretKey']));}
    private function request(string $path,array $body,array $config):array
    {
        if(($config['mode']??'')!=='test')throw new CommerceFailure('iyzico canlı tahsilatı kapalı.');
        $json=CommerceTransport::json($body);$nonce=bin2hex(random_bytes(20));
        return CommerceTransport::accept($this->http->send('POST','https://sandbox-api.iyzipay.com'.$path,['Content-Type: application/json','x-iyzi-rnd: '.$nonce,'Authorization: '.self::authorization($path,$json,$config,$nonce)],$json));
    }
    public function initialize(array $config,array $order,string $oid,string $callback):array
    {
        $b=$order['buyer'];if(!preg_match('/^[0-9]{11}$/D',$b['identityNumber']))Http::fail(400,'iyzico ödeme testi için alıcı kimlik bilgisini doldurun.');
        $address=['contactName'=>$b['name'].' '.$b['surname'],'city'=>$b['city'],'country'=>'Turkey','address'=>$b['address']];
        $items=array_map(static fn($p)=>['id'=>$p['key'],'name'=>$p['title'],'category1'=>'Ürün','itemType'=>'PHYSICAL','price'=>CommerceTransport::money($p['unitCents']*$p['quantity'])],$order['lines']);
        $body=['locale'=>'tr','conversationId'=>$oid,'price'=>CommerceTransport::money($order['amountCents']),'paidPrice'=>CommerceTransport::money($order['amountCents']),'currency'=>'TRY','basketId'=>$oid,'paymentGroup'=>'PRODUCT','callbackUrl'=>$callback,'enabledInstallments'=>[1],
            'buyer'=>['id'=>$oid,'name'=>$b['name'],'surname'=>$b['surname'],'email'=>$b['email'],'gsmNumber'=>$b['phone'],'identityNumber'=>$b['identityNumber'],'registrationAddress'=>$b['address'],'ip'=>CommerceCheckout::ip($order['ip']),'city'=>$b['city'],'country'=>'Turkey'],
            'shippingAddress'=>$address,'billingAddress'=>$address,'basketItems'=>$items];
        $r=$this->request('/payment/iyzipos/checkoutform/initialize/auth/ecom',$body,$config);
        if(($r['status']??'')!=='success'||!is_string($r['token']??null)||!is_string($r['signature']??null)||!hash_equals(self::signature([$oid,$r['token']],$config['secretKey']),$r['signature']))throw new CommerceFailure('iyzico test ödeme formu doğrulanamadı.');
        $p=parse_url($r['paymentPageUrl']??'');
        if(!$p||($p['scheme']??'')!=='https'||($p['host']??'')!=='sandbox-cpp.iyzipay.com'||isset($p['user'])||isset($p['pass'])||isset($p['port']))throw new CommerceFailure('iyzico ödeme adresi doğrulanamadı.');
        return ['token'=>$r['token'],'paymentUrl'=>$r['paymentPageUrl'],'paymentStatus'=>'awaiting','testMode'=>true];
    }
    public function retrieve(array $config,string $oid,string $token,int $amount):array
    {
        $r=$this->request('/payment/iyzipos/checkoutform/auth/ecom/detail/',['locale'=>'tr','conversationId'=>$oid,'token'=>$token],$config);
        $fields=['paymentStatus','paymentId','currency','basketId','conversationId','paidPrice','price','token'];$values=[];
        foreach($fields as $field){if(!is_string($r[$field]??null)&&!is_int($r[$field]??null)&&!is_float($r[$field]??null))throw new CommerceFailure('iyzico ödeme sonucu eksik.');$values[]=(string)$r[$field];}
        if(!is_string($r['signature']??null)||!hash_equals(self::signature($values,$config['secretKey']),$r['signature']))throw new CommerceFailure('iyzico ödeme imzası doğrulanamadı.');
        if($r['conversationId']!==$oid||$r['basketId']!==$oid||$r['token']!==$token||$r['currency']!=='TRY'||CommerceTransport::cents((string)$r['price'])!==$amount||CommerceTransport::cents((string)$r['paidPrice'])!==$amount)throw new CommerceFailure('iyzico ödeme kimliği veya tutarı eşleşmiyor.');
        if(!in_array($r['paymentStatus'],['SUCCESS','FAILURE'],true))throw new CommerceFailure('iyzico ödeme sonucu henüz kesinleşmedi.',true,30);
        return ['paymentStatus'=>$r['paymentStatus']==='SUCCESS'?'test_paid':'failed','paymentId'=>(string)$r['paymentId'],'testMode'=>true];
    }
}

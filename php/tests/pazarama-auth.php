<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
use Omnigo\{PazaramaCredentials,PazaramaAuthClient,SyncFailure};
function check(bool $condition,string $message): void { if (!$condition) throw new RuntimeException($message); }
$input=['sellerId'=>'00000000-0000-0000-0000-000000000001','apiKey'=>'test-client','apiSecret'=>'test-secret'];
$credentials=PazaramaCredentials::fromArray($input);
$client=new PazaramaAuthClient(function($url,$headers,$body,$deadline) {
    check($url==='https://isortagimgiris.pazarama.com/connect/token','Sabit yetkilendirme adresi');
    check(in_array('Authorization: Basic '.base64_encode('test-client:test-secret'),$headers,true),'Basic yetkilendirme');
    parse_str($body,$fields);
    check($fields===['grant_type'=>'client_credentials','scope'=>'merchantgatewayapi.fullaccess'],'Belgelenen OAuth alanları');
    return ['status'=>200,'body'=>json_encode(['access_token'=>'test-token','token_type'=>'Bearer','expires_in'=>3600])];
});
$result=$client->authenticate($credentials,time()+30);
check($result['accessToken']==='test-token' && $result['expiresAt']>time()+3500,'Token ve güvenli süre');
$liveShape=['success'=>true,'data'=>['accessToken'=>'live-format-test-token','tokenType'=>'Bearer','expiresIn'=>3600],'message'=>''];
$wrapped=(new PazaramaAuthClient(fn()=>['status'=>200,'body'=>json_encode($liveShape)]))->authenticate($credentials,time()+30);
check($wrapped['accessToken']==='live-format-test-token' && $wrapped['expiresAt']>time()+3500,'Canlı Pazarama zarfı ve camelCase alanları');
foreach ([
    [['status'=>429,'body'=>'','retryAfter'=>7200],429,7200],
    [['status'=>400,'body'=>'{"error":"invalid_client"}'],401,0],
    [['status'=>400,'body'=>'{"success":false,"messageCode":"invalid_token"}'],401,0],
    [['status'=>400,'body'=>'{"success":false,"messageCode":"invalid_request"}'],400,0],
    [['status'=>200,'body'=>'{"access_token":"x","token_type":"Bearer","expires_in":0}'],502,0],
    [['status'=>200,'body'=>'not-json'],502,0],
    [['status'=>503,'body'=>'sensitive-provider-error'],503,0],
    [['status'=>200,'body'=>json_encode(array_replace($liveShape,['success'=>false]))],502,0],
    [['status'=>200,'body'=>'{"success":true,"data":null}'],502,0],
    [['status'=>200,'body'=>'{"success":true,"data":{"accessToken":"x","tokenType":"Basic","expiresIn":3600}}'],502,0],
    [['status'=>200,'body'=>'{"success":true,"data":{"accessToken":"x","tokenType":"Bearer","expiresIn":"3600"}}'],502,0],
    [['status'=>200,'body'=>'{"success":true,"data":{"accessToken":"bad\\r\\nheader","tokenType":"Bearer","expiresIn":3600}}'],502,0],
] as [$response,$status,$delay]) {
    try { (new PazaramaAuthClient(fn()=>$response))->authenticate($credentials,time()+30); throw new RuntimeException('Hata bekleniyordu'); }
    catch (SyncFailure $error) { check($error->httpStatus===$status && $error->retryAfter===$delay,'Hata ve yeniden deneme bilgisi'); check(!str_contains($error->getMessage(),'sensitive'),'Hata ayrıntısı sızıntısı'); }
}
foreach (['sellerId'=>'invalid','apiKey'=>"bad\r\nheader",'apiSecret'=>''] as $key=>$value) {
    try { PazaramaCredentials::fromArray(array_replace($input,[$key=>$value])); throw new RuntimeException('Geçersiz veri kabul edildi'); }
    catch (InvalidArgumentException) {}
}
ob_start();var_dump($credentials);$debug=ob_get_clean();check(!str_contains($debug,'test-secret')&&!str_contains($debug,'test-client'),'Hata ayıklama gizliliği');
foreach ([
    'renewed'=>[2,2,0], 'rejected'=>[2,2,401], 'wrong-seller'=>[2,1,403], 'invalid-client'=>[1,0,401],
    'forbidden'=>[1,1,403], 'rate'=>[1,1,429], 'retry-after'=>[1,1,401], 'mer2'=>[1,1,503],
] as $scenario=>[$expectedAuth,$expectedReads,$expectedStatus]) {
    $authCount=0;
    $reads=0;
    $auth=new PazaramaAuthClient(static function() use (&$authCount,$credentials,$scenario): array {
        $authCount++;
        if ($scenario==='invalid-client') return ['status'=>400,'body'=>'{"error":"invalid_client"}'];
        $seller=($scenario==='wrong-seller' && $authCount===2) ? 'other' : $credentials->sellerId;
        $token='test.'.base64_encode(json_encode(['client_seller_id'=>$seller],JSON_THROW_ON_ERROR)).'.'.$authCount;
        return ['status'=>200,'body'=>json_encode(['access_token'=>$token,'token_type'=>'Bearer','expires_in'=>600],JSON_THROW_ON_ERROR)];
    });
    try {
        $result=$auth->readVerified($credentials,time()+30,static function(string $token) use (&$reads,$scenario): array {
            $reads++;
            check(str_ends_with($token,'.'.$reads),'Yeni token kullanılmalı');
            return match ($scenario) {
                'forbidden'=>throw new SyncFailure(403),
                'rate'=>throw new SyncFailure(429,60),
                'retry-after'=>throw new SyncFailure(401,90),
                'mer2'=>throw new Omnigo\PazaramaFinanceFailure(true),
                default=>$reads===1 || $scenario==='rejected' ? throw new SyncFailure(401) : ['ready'],
            };
        });
        check($expectedStatus===0 && $result===['ready'],$scenario);
    } catch (SyncFailure $error) {
        check($expectedStatus===$error->httpStatus,$scenario);
        if ($scenario==='mer2') check($error instanceof Omnigo\PazaramaFinanceFailure && $error->noContent,'MER-2 korunmalı');
    }
    check([$authCount,$reads]===[$expectedAuth,$expectedReads],$scenario);
}
echo "Pazarama yetkilendirme, otomatik yenileme, satıcı denetimi ve hata kontrolleri geçti.\n";

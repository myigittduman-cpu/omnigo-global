<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
use Omnigo\{PazaramaReadClient,FinanceClient,SyncFailure};
function check(bool $condition,string $message):void{if(!$condition)throw new RuntimeException($message);}
function rejected(callable $call,int $status):SyncFailure{
    try{$call();}catch(SyncFailure $error){check($error->httpStatus===$status,'Yanıtın hata türü korunmalı.');return $error;}
    throw new RuntimeException('Geçersiz yanıt kabul edilmemeli.');
}
$body=['success'=>true,'fromCache'=>false];
$reader=new PazaramaReadClient(static fn()=>['status'=>200,'body'=>json_encode($body)]);
$empty=$reader->questions('test',1,time()+30);
check($empty['empty']&&$empty['approvalAnswersByMerchantSearchs']===[],'Başarılı boş soru yanıtı hata sayılmamalı.');
rejected(fn()=>$reader->questions('test',2,time()+30),422);
foreach([['success'=>true],['success'=>false,'fromCache'=>false],['success'=>true,'fromCache'=>false,'data'=>null],['success'=>true,'fromCache'=>false,'message'=>'işlem başarısız']]as$invalid){
    rejected(fn()=>(new PazaramaReadClient(static fn()=>['status'=>200,'body'=>json_encode($invalid)]))->questions('test',1,time()+30),422);
}
$finance=new FinanceClient(static fn()=>['status'=>200,'body'=>json_encode(['success'=>false,'data'=>null,'messageCode'=>'MER-2','message'=>'PRIVATE','userMessage'=>'PRIVATE'])]);
foreach(['pazaramaUpcoming','pazaramaCommission']as$method){
    $error=rejected(fn()=>$finance->$method('test','2026-11-01','2026-11-14',time()+30),503);
    check($error instanceof Omnigo\PazaramaFinanceFailure&&$error->retryAfter===3600&&!str_contains($error->getMessage(),'PRIVATE'),'Finans arızası güvenli tanı ile kontrollü yeniden denenmeli, yanıt metni sızmamalı.');
}
rejected(fn()=>$finance->pazaramaOrder('test','12345',time()+30),503);
foreach([['Reason: No Content',null,true],['Gateway Reason=No Content.',null,true],
    ['No Content',null,false],['Reason: No Content',['transactionList'=>[]],false],
    ['Unauthorized',null,false],[['reason'=>'No Content'],null,false]] as [$message,$data,$expected]){
    $failure=rejected(fn()=>Omnigo\PazaramaResponse::checkFinance([
        'success'=>false,'messageCode'=>'MER-2','message'=>$message,'data'=>$data,
    ]),503);
    check($failure instanceof Omnigo\PazaramaFinanceFailure && $failure->noContent===$expected,'Incorrect no-content classification');
}
echo "Pazarama: başarılı boş soru, eksik/çelişkili yanıt reddi ve finans servis arızasının sıfır tutara dönüşmemesi geçti.\n";

<?php
declare(strict_types=1);require dirname(__DIR__).'/bootstrap.php';
use Omnigo\{TrendyolPayoutReadClient,SyncFailure};
function check(bool $v,string $label):void{if(!$v)throw new RuntimeException($label);}
$row=['id'=>112360,'status'=>'PAID','amount'=>'8754732.06','payoutDate'=>1793566800000,'paymentType'=>'PAYMENT','sellerId'=>123456,'regionCode'=>'TR'];
$page=['page'=>0,'size'=>10,'totalPages'=>1,'totalElements'=>1,'content'=>[$row]];
$result=TrendyolPayoutReadClient::parse($page,'123456',0);check($result['entries'][0]['netCents']===875473206&&$result['entries'][0]['expectedDate']==='2026-11-02'&&$result['cursor']===null,'Kuruş ve Türkiye tarihi');
foreach([[...$row,'sellerId'=>7],[...$row,'regionCode'=>'AZ'],[...$row,'amount'=>-1],[...$row,'status'=>'PENDING']] as $invalid){try{TrendyolPayoutReadClient::parse([...$page,'content'=>[$invalid]],'123456',0);throw new RuntimeException('Geçersiz kaynak kabul edildi');}catch(SyncFailure){}}
try{TrendyolPayoutReadClient::parse([...$page,'totalElements'=>2],'123456',0);throw new RuntimeException('Yarım sayfa kabul edildi');}catch(SyncFailure){}
check(TrendyolPayoutReadClient::parse([...$page,'totalPages'=>0,'totalElements'=>0,'content'=>[]],'123456',0)['entries']===[],'Doğrulanmış boş yanıt');
echo "Trendyol hakediş okuması: resmî ödeme emri, sayfalama, satıcı, bölge, kuruş ve tarih doğrulandı.\n";

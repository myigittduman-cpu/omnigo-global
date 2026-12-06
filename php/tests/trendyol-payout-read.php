<?php
declare(strict_types=1);require dirname(__DIR__).'/bootstrap.php';
use Omnigo\{Database,FinanceSchema,IntegrationVault,QuestionReadTransport,SyncFailure,TrendyolPaymentOrderSync,TrendyolPayoutReadClient};
function check(bool $v,string $label):void{if(!$v)throw new RuntimeException($label);}
$row=['id'=>112360,'status'=>'PAID','amount'=>'8754732.06','payoutDate'=>1793566800000,'paymentType'=>'PAYMENT','sellerId'=>123456,'regionCode'=>'TR'];
$page=['page'=>0,'size'=>10,'totalPages'=>1,'totalElements'=>1,'content'=>[$row]];
$result=TrendyolPayoutReadClient::parse($page,'123456',0);check($result['entries'][0]['netCents']===875473206&&$result['entries'][0]['expectedDate']==='2026-11-02'&&$result['cursor']===null,'Kuruş ve Türkiye tarihi');
foreach([[...$row,'sellerId'=>7],[...$row,'regionCode'=>'AZ'],[...$row,'amount'=>-1],[...$row,'status'=>'PENDING']] as $invalid){try{TrendyolPayoutReadClient::parse([...$page,'content'=>[$invalid]],'123456',0);throw new RuntimeException('Geçersiz kaynak kabul edildi');}catch(SyncFailure){}}
try{TrendyolPayoutReadClient::parse([...$page,'totalElements'=>2],'123456',0);throw new RuntimeException('Yarım sayfa kabul edildi');}catch(SyncFailure){}
check(TrendyolPayoutReadClient::parse([...$page,'totalPages'=>0,'totalElements'=>0,'content'=>[]],'123456',0)['entries']===[],'Doğrulanmış boş yanıt');
$db=new Database(['dsn'=>'sqlite::memory:']);
$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));
FinanceSchema::install($db);
$db->run("INSERT INTO companies VALUES(1,'Test A'),(2,'Test B')");
$key=tempnam(sys_get_temp_dir(),'trendyol-payments-');
file_put_contents($key,random_bytes(32));
try{
 $vault=new IntegrationVault($db,$key);
 $config=['enabled'=>true,'supplierId'=>'123456','apiKey'=>'test-key','apiSecret'=>'test-secret'];
 $vault->save(1,$config,'trendyol');
 $calls=0;
 $client=new TrendyolPayoutReadClient(new QuestionReadTransport(function(string $url)use(&$calls,$row):array{
  parse_str((string)parse_url($url,PHP_URL_QUERY),$query);
  check((int)$query['page']===$calls,'Ödeme emirleri sırayla okunur');
  $count=$calls++===0?10:1;
  $entries=[];for($i=0;$i<$count;$i++)$entries[]=[...$row,'id'=>$row['id']+10*(int)$query['page']+$i];
  return ['status'=>200,'body'=>json_encode(['page'=>(int)$query['page'],'size'=>10,'totalPages'=>2,'totalElements'=>11,'content'=>$entries])];
 }));
 $sync=new TrendyolPaymentOrderSync($db,$vault,$client);
 $sync->syncReadOnly(1,time()+20);
 check(TrendyolPaymentOrderSync::latest($db,1)===null,'Yarım tarama yayımlanmaz');
 $sync->syncReadOnly(1,time()+20);
 check(count(TrendyolPaymentOrderSync::latest($db,1)['items'])===11,'Tam tarama bir kez yayımlanır');
 check(TrendyolPaymentOrderSync::latest($db,2)===null,'Başka mağaza ödeme emirlerini göremez');
 check(!$db->one("SELECT id FROM records WHERE kind='payments'"),'Banka tahsilatı veya manuel ödeme kaydı oluşmaz');
 $vault->save(1,[...$config,'apiSecret'=>'changed-secret'],'trendyol');
 check(TrendyolPaymentOrderSync::latest($db,1)===null,'Önceki API bağlantısının sonucu yeni bağlantıya taşınmaz');
}finally{unlink($key);}
echo "Trendyol hakediş okuması: resmî ödeme emri, sayfalama, satıcı, bölge, kuruş ve tarih doğrulandı.\n";

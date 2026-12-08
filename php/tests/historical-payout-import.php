<?php
declare(strict_types=1);require dirname(__DIR__).'/bootstrap.php';
use Omnigo\{HistoricalPayoutImport,Database,Repository,FinanceSchema,UpcomingPayoutReviewStore,HttpError};
function check(bool $v,string $message):void{if(!$v)throw new RuntimeException($message);}
$db=new Database(['dsn'=>'sqlite::memory:']);$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));FinanceSchema::install($db);UpcomingPayoutReviewStore::install($db);
$repo=new Repository($db);$company=$repo->createCompany('Bir',['n11']);$other=$repo->createCompany('İki',['n11']);$db->run("INSERT INTO users VALUES(1,'admin@example.test','Yönetici','hash','admin',NULL)");$actor=['id'=>1,'role'=>'admin'];
$entry=['key'=>'a','transactionDate'=>'2026-11-01','expectedDate'=>'2026-11-05','netCents'=>123456,'state'=>'sent'];
$task=['state'=>'complete','company'=>$company,'provider'=>'n11','entries'=>[$entry]];
$candidates=HistoricalPayoutImport::candidates([$task,[...$task,'entries'=>[$entry]]],'2026-11-01','2026-11-30');check(count($candidates)===1&&$candidates[0]['amountCents']===123456,'Tekrarlanan sayfa iki kez toplanmaz');
check(HistoricalPayoutImport::candidates([[...$task,'state'=>'pending']],'2026-11-01','2026-11-30')===[],'Yarım aktarım yayımlanmaz');
$service=new HistoricalPayoutImport($db);$result=$service->apply($actor,$company,$candidates);check(count($result['created'])===1,'Doğrulanmış geçmiş kayıt eklenir');
$payment=$repo->records($company,'payments',$actor)[0];check($payment['status']==='pending'&&$payment['actualCents']===null&&$payment['paidDate']===''&&!isset($payment['paymentApproval']),'Pazaryeri gönderdi demesi banka onayı değildir');
check($payment['periodStart']==='2026-11-01'&&$payment['periodEnd']==='2026-11-10','Takvim dönemi');
check($service->apply($actor,$company,$candidates)['created']===[],'Tekrar çalıştırmak çoğaltmaz');
$db->run("DELETE FROM records WHERE company_id=? AND kind='payments'",[$company]);check($service->apply($actor,$company,$candidates)['created']===[],'Kaldırılan kayıt yeniden getirilmez');
$db->run("UPDATE finance_sync SET provider='historical_payout_import' WHERE company_id=? AND provider='historical_payout_im'",[$company]);
check($service->apply($actor,$company,$candidates)['created']===[],'Eski kayıt anahtarı korunur');
$next=[...$candidates[0],'date'=>'2026-11-06'];
check(count($service->apply($actor,$company,[$next])['created'])===1,'Sonraki ödeme kaydedilir');
check($service->apply($actor,$company,[$next,...$candidates])['created']===[],'İki anahtar birlikte tekrarları engeller');
check((bool)$db->one("SELECT version FROM finance_sync WHERE company_id=? AND provider='historical_payout_im'",[$company]),'Kayıt anahtarı canlı sütun genişliğine sığar');
$db->run('INSERT INTO audit(user_id,company_id,action,before_value,created) VALUES(?,?,?,?,?)',[1,$other,'Hakediş silindi',json_encode(['channel'=>'n11','expectedDate'=>'2026-11-05']),gmdate('c')]);
$otherCandidates=array_map(fn($c)=>[...$c,'company'=>$other],$candidates);check($service->apply($actor,$other,$otherCandidates)['created']===[],'Önceden silinen tarih korunur');
try{$service->apply($actor,$other,$candidates);throw new RuntimeException('Başka şirket kabul edildi');}catch(HttpError $e){check($e->getCode()===403,'Şirket yalıtımı');}
try{$service->apply(['role'=>'client'],$company,$candidates);throw new RuntimeException('Müşteri kabul edildi');}catch(HttpError $e){check($e->getCode()===403,'Yönetici sınırı');}
echo "Geçmiş hakediş: tamamlanmış kaynak, tekrar engeli, silme koruması, dönem ve manuel onay bekleme geçti.\n";

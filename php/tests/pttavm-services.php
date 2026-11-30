<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
use Omnigo\{Database,DeliveryCipher,FinanceSchema,IntegrationVault,InboxFailure,InboxRepository,InboxStatus,PttavmQuestionClient,PttavmQuestionMapper,PttavmQuestionAdapter,QuestionReadTransport,SyncFailure,ShipmentSchema,RecentOrderSchema,ShipmentDocuments,PttavmInvoiceGateway,PttavmInvoiceQueue,PttavmInvoicePdf};
$checks=0;function ok(bool $value,string $message):void{global $checks;$checks++;if(!$value)throw new RuntimeException($message);}
function reject(callable $action,string $message):void{try{$action();}catch(SyncFailure|InboxFailure|\Omnigo\HttpError|DomainException){ok(true,$message);return;}throw new RuntimeException($message);}
$config=['enabled'=>true,'apiKey'=>'fixture-key','accessToken'=>'fixture-token','storeName'=>'Test Mağaza'];
$raw=['conversationId'=>'c-1','questionId'=>'00000000-0000-0000-0000-000000000001','questionText'=>'Kutu içeriği nedir?','createdAt'=>gmdate('c'),'lastMessageDate'=>gmdate('c'),'isAnswered'=>false,'isAnswerable'=>true,'status'=>'Approved','product'=>['name'=>'Test ürün','sku'=>'SKU-1','id'=>'31']];
$requests=[];$response=[];
$client=new PttavmQuestionClient(new QuestionReadTransport(function($url,$headers,$deadline,$body)use(&$requests,&$response){$requests[]=[$url,$body];return ['status'=>200,'body'=>json_encode($response,JSON_THROW_ON_ERROR)];}));
$response=['items'=>[$raw],'page'=>1,'totalCount'=>1,'totalPages'=>1,'hasNextPage'=>false];
$page=$client->page($config,1,false,time()+20);ok(count($page['threads'])===1&&$page['complete'],'Bekleyen sorular salt okunur sayfadan gelir.');
ok(!str_contains($requests[0][0],'startDate'),'Eski bekleyen sorular 31 günlük tarih filtresiyle kaybolmaz.');
$response=$raw;$thread=$client->detail($config,'c-1',time()+20);ok($thread['fingerprint']===$page['threads'][0]['fingerprint'],'Detay okuması ve liste parmak izi aynıdır.');
$response['isRead']=true;ok($client->detail($config,'c-1',time()+20)['fingerprint']===$thread['fingerprint'],'Okundu etkisi cevabı geçersiz kılmaz.');
$response=[...$raw,'conversationId'=>'c-2'];reject(fn()=>$client->detail($config,'c-1',time()+20),'Farklı konuşma reddedilir.');
$response=['questionId'=>$raw['questionId'],'submitted'=>true];$guard=false;
$result=$client->reply($config,$raw['questionId'],'Merhaba, iki parça bulunuyor.',time()+20,function()use(&$guard){$guard=true;});
ok($guard&&$result['accepted']&&!isset($result['sent']),'Kabul yanıtı yayımlanmış cevap sayılmaz.');
ok(str_ends_with(end($requests)[0],'/'.$raw['questionId'].'/answer'),'Cevap konuşma kimliğine değil soru kimliğine gider.');
reject(fn()=>$client->reply($config,'c-1','Merhaba',time()+20),'GUID olmayan soruya cevap gönderilmez.');
reject(fn()=>$client->reply($config,$raw['questionId'],'a    ',time()+20),'Beş karakterden kısa yanıt reddedilir.');
$timeout=new PttavmQuestionClient(new QuestionReadTransport(fn()=>['status'=>503,'body'=>'']));try{$timeout->reply($config,$raw['questionId'],'Merhaba',time()+20);}catch(InboxFailure $e){ok($e->uncertain,'Belirsiz cevap yeniden POST edilmez.');}
$approved=[...$raw,'isAnswered'=>true,'isAnswerable'=>false,'messages'=>[['senderType'=>'Seller','text'=>'Yanıt metni','createdAt'=>gmdate('c'),'status'=>'Approved']]];
ok(InboxStatus::value(PttavmQuestionMapper::thread($approved))==='answered','Kaynak onayı cevabı tamamlar.');
$pending=$approved;$pending['messages'][0]['status']='Pending';ok(InboxStatus::value(PttavmQuestionMapper::thread($pending))==='approval_pending','Moderasyon ayrı gösterilir.');
$db=new Database(['dsn'=>'sqlite::memory:']);$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));FinanceSchema::install($db);ShipmentSchema::install($db);RecentOrderSchema::install($db);PttavmInvoiceQueue::install($db);
\Omnigo\NotificationSchema::migrate($db);
$db->run("INSERT INTO companies VALUES(1,'Test'),(2,'Diğer')");$db->run("INSERT INTO users VALUES(1,'admin@example.invalid','Yönetici','x','admin',NULL),(2,'client@example.invalid','Mağaza','x','client',1)");
$db->run('CREATE TABLE IF NOT EXISTS account_controls(user_id INT PRIMARY KEY,active INT)');$db->run('CREATE TABLE IF NOT EXISTS account_profiles(user_id INT PRIMARY KEY,deleted_at VARCHAR(35))');
$dir=sys_get_temp_dir().'/omnigo-ptt-'.bin2hex(random_bytes(8));mkdir($dir,0700);file_put_contents($dir.'/key',random_bytes(32));$vault=new IntegrationVault($db,$dir.'/key');$vault->save(1,$config,'pttavm');$cipher=new DeliveryCipher($dir.'/key');$actor=['id'=>1,'role'=>'admin'];
$repo=new InboxRepository($db);$threadId=$repo->save(1,$thread,'pttavm');ok($threadId>0,'PttAVM sorusu mağazaya bağlı kaydedilir.');
$db->run("INSERT INTO inbox_jobs(id,company_id,thread_id,kind,user_id,payload,state,next_run,created) VALUES('accepted-fixture',1,?,'reply',1,?,'accepted',0,?)",[$threadId,json_encode(['body'=>'Yanıt metni']),gmdate('c')]);
$repo->save(1,PttavmQuestionMapper::thread($approved),'pttavm');ok($db->one("SELECT state FROM inbox_jobs WHERE id='accepted-fixture'")['state']==='sent','Yalnız eşleşen ve kaynakta onaylanan cevap tamamlanır.');
$response=['items'=>[],'page'=>1,'totalCount'=>0,'totalPages'=>0,'hasNextPage'=>false];$adapter=new PttavmQuestionAdapter($db,$vault,$client);$adapter->syncReadOnly(1,time()+20);$adapter->syncReadOnly(1,time()+20);
$isolated=new \Omnigo\SyncQueue($db);$isolated->enqueue(1,PttavmQuestionClient::JOB);ok($isolated->runOne()===false&&$db->one("SELECT state FROM jobs WHERE provider='PTT AVM Sorular'")['state']==='pending','Genel işçi PttAVM özel işini almadan sırada bırakır.');
ok(json_decode($db->one("SELECT payload FROM finance_sync WHERE company_id=1 AND provider='pttavm_questions'")['payload'],true)['phase']==='ready','İki soru akışı tamamlanınca başarı kaydı yayımlanır.');
$order='PTT-TEST';$line='101';$source=hash('sha256','PTT AVM:'.hash('sha256',json_encode([$order,$line])));
$db->run("INSERT INTO recent_orders(company_id,provider,external_id,payload,updated) VALUES(1,'pttavm',?,?,?)",[$order,json_encode(['products'=>[['lineId'=>$line]]]),gmdate('c')]);
$db->run("INSERT INTO shipment_entries(company_id,city,provider,month,payload,source_key,created,updated) VALUES(1,'Ankara','PTT AVM','2026-11','',?,?,?)",[$source,gmdate('c'),gmdate('c')]);$id=$db->insertId();
$db->run('UPDATE shipment_entries SET payload=? WHERE id=?',[$cipher->seal(1,'shipment:'.$id,['orderNumber'=>$order]),$id]);
$pdf="%PDF-1.4\n";$offset=strlen($pdf);$pdf.="1 0 obj\n<< /Type /Catalog >>\nendobj\n";$xref=strlen($pdf);$pdf.="xref\n0 2\n0000000000 65535 f \n".sprintf("%010d 00000 n \n",$offset)."trailer\n<< /Root 1 0 R /Size 2 >>\nstartxref\n$xref\n%%EOF\n";
(new ShipmentDocuments($db,$cipher,$dir))->save($actor,1,$id,'invoice',['all','PTT AVM','2026-11'],1,str_repeat('b',48),$pdf);
$posts=0;$present=false;$mode='normal';
$gateway=new PttavmInvoiceGateway(new QuestionReadTransport(function($url,$headers,$until,$body)use(&$posts,&$present,&$mode,$order,$line){
 if($body!==null){$posts++;$payload=json_decode($body,true);ok($payload['lineItemId']===[101]&&str_starts_with(base64_decode($payload['content']),'%PDF-'),'Fatura doğru satırla ve PDF içerikle gönderilir.');if($mode==='timeout')return ['status'=>503,'body'=>''];$present=true;return ['status'=>200,'body'=>'{"success":true}'];}
 return ['status'=>200,'body'=>json_encode([['siparisNo'=>$order,'tedarikciFirmaAdi'=>'Test Mağaza','siparisUrunler'=>[['lineItemId'=>(int)$line,'isInvoice'=>$present,'siparisDurumu'=>'kargo_yapilmasi_bekleniyor']]]])];
}));
$queue=new PttavmInvoiceQueue($db,$vault,$cipher,$dir,$gateway);$job=$queue->enqueue($actor,1,$id,['all','PTT AVM','2026-11']);ok($queue->enqueue($actor,1,$id,['all','PTT AVM','2026-11'])['id']===$job['id'],'Aynı belge yeniden kuyruğa alınmaz.');
reject(fn()=>$queue->enqueue(['id'=>2,'role'=>'client','company_id'=>1],1,$id,['all','PTT AVM','2026-11']),'Mağaza kullanıcısı pazaryerine fatura gönderemez.');
$queue->runOne(time()+20);$db->run('UPDATE pttavm_invoice_jobs SET next_run=0');$queue->runOne(time()+20);
ok($posts===1&&$queue->status($actor,1,$id,['all','PTT AVM','2026-11'])['state']==='succeeded','Tek gönderim sonrasında isInvoice kaynaktan doğrulanır.');
$db->run("UPDATE pttavm_invoice_jobs SET state='queued',next_run=0");$queue->runOne(time()+20);ok($posts===1&&$queue->status($actor,1,$id,['all','PTT AVM','2026-11'])['state']==='present','Entegra veya panelde bulunan faturanın üzerine yazılmaz.');
$present=false;$mode='timeout';$db->run("UPDATE pttavm_invoice_jobs SET state='queued',next_run=0,attempts=0");$queue->runOne(time()+20);$db->run('UPDATE pttavm_invoice_jobs SET next_run=0');$queue->runOne(time()+20);ok($posts===2,'Belirsiz fatura POST isteği tekrar gönderilmez.');
ok((int)$db->one('SELECT COUNT(*) n FROM pttavm_invoice_jobs WHERE company_id=2')['n']===0,'Diğer mağazaya işlem yazılmaz.');
ok(in_array(PttavmInvoiceQueue::TABLE,\Omnigo\BackupArchive::TABLES,true),'Yeni kuyruk yedek kapsamına alınır.');
ok(PttavmInvoiceQueue::restoredRow(['state'=>'queued','lease_until'=>999,'lease_token'=>'old'])['state']==='uncertain','Yedek geri yükleme kendiliğinden fatura göndermez.');
foreach(glob($dir.'/*') as $file)unlink($file);rmdir($dir);echo "PttAVM hizmetleri: $checks kontrol geçti.\n";

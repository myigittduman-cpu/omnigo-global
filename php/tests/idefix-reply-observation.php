<?php
declare(strict_types=1);

require dirname(__DIR__).'/bootstrap.php';
use Omnigo\{Database,InboxRepository,IntegrationVault,MarketplaceQuestionAdapter,MarketplaceQuestionMapper,IdefixQuestionClient,QuestionReadTransport};

function check(bool $ok,string $message): void
{
    if(!$ok)throw new RuntimeException($message);
}

$db=new Database(['dsn'=>'sqlite::memory:']);
$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));
$db->run("INSERT INTO companies VALUES(1,'Örnek'),(2,'Diğer')");
$db->run("INSERT INTO users VALUES(1,'admin@example.test','Yönetici','x','admin',NULL)");
$repo=new InboxRepository($db);
$key=tempnam(sys_get_temp_dir(),'idefix-observe-');
try{
    check(file_put_contents($key,random_bytes(32))===32,'Test anahtarı oluşturulamadı.');
    $vault=new IntegrationVault($db,$key);
    $vault->save(1,['enabled'=>true,'revision'=>'a','vendorId'=>'33','apiKey'=>'test','apiSecret'=>'test'],'idefix');
    $db->run("UPDATE records SET updated='2026-11-11T09:00:00Z' WHERE kind='integration_idefix'");
    $answer=['id'=>1,'answerBody'=>'Yanıt','createdAt'=>'2026-11-11T13:11:00+03:00'];
    $items=[];
    foreach(['valid','undated','early','different','changed','multiple','oldConnection','failed','future','noAttempts',
        'archived','archivedDated','archivedWrong','archivedChanged'] as $index=>$case){
        $raw=['id'=>$index+1,'product'=>'Ürün','question'=>'Soru','createdAt'=>'2026-11-11T08:00:00Z','productQuestionAnswer'=>[]];
        if(str_starts_with($case,'archived'))$raw['createdAt']='2026-11-10T11:01:26Z';
        $thread=MarketplaceQuestionMapper::idefix($raw,'product');
        $payload=json_encode(['body'=>'Yanıt','fingerprint'=>$thread['fingerprint'],'recipients'=>[]],JSON_THROW_ON_ERROR);
        foreach([1,2] as $company){
            $id=$repo->save($company,$thread,'idefix');
            $db->run("INSERT INTO inbox_jobs(id,company_id,thread_id,kind,user_id,payload,state,attempts,next_run,created) VALUES(?,?,?,'reply',1,?,?,?,0,?)",
                [$company.$case,$company,$id,$payload,$case==='failed'?'failed':'unknown',$case==='noAttempts'?0:1,
                    $case==='oldConnection'?'2026-11-11T08:35:00Z':($case==='undated'?'2026-11-11T10:10:00.234567+00:00':'2026-11-11 10:10:00')]);
        }
        if(str_starts_with($case,'archived'))$raw['isArchived']=true;
        if(in_array($case,['changed','archivedChanged'],true))$raw['question']='Farklı soru';
        $raw['productQuestionAnswer']=match($case){
            'undated','archived','archivedChanged'=>[['id'=>2,'answerBody'=>'Yanıt']],
            'early'=>[[...$answer,'createdAt'=>'2026-11-11T09:00:00Z']],
            'future'=>[[...$answer,'createdAt'=>gmdate('c',time()+3600)]],
            'different','archivedWrong'=>[[...$answer,'answerBody'=>'Yanıt ']],
            'multiple'=>[$answer,[...$answer,'id'=>2]],
            default=>[$answer],
        };
        $items[]=$raw;
    }
    $switch=false;
    $transport=new QuestionReadTransport(static function(string $url)use($items,&$switch,$vault):array{
        check(str_contains($url,'/vendor/33/')&&str_contains($url,'/filter?'),'Beklenmedik kaynak.');
        if($switch)$vault->save(1,['enabled'=>true,'revision'=>'b','vendorId'=>'34','apiKey'=>'test','apiSecret'=>'test'],'idefix');
        return ['status'=>200,'body'=>json_encode(['currentPage'=>1,'pageCount'=>1,'items'=>str_contains($url,'/question/filter?')?$items:[]],JSON_THROW_ON_ERROR)];
    });
    $client=new IdefixQuestionClient($transport,static fn()=>throw new RuntimeException('Tekrar gönderim yapılamaz.'));
    $adapter=new MarketplaceQuestionAdapter($db,$vault,'idefix',$client);
    for($i=0;$i<5;$i++)$adapter->syncReadOnly(1,time()+30);
    foreach($db->all('SELECT id,state FROM inbox_jobs') as $job){
        $expected=match($job['id']){
            '1valid'=>'confirmed_sent','1early','1undated','1archived','1archivedDated'=>'source_answered',
            '1failed','2failed'=>'failed',default=>'unknown',
        };
        check($job['state']===$expected,$job['id'].' '.$job['state']);
    }
    check((int)$db->one('SELECT COUNT(*) n FROM audit')['n']===5,'Doğrulama mükerrer kaydedildi.');
    $archived=$repo->detail((int)$db->one("SELECT thread_id FROM inbox_jobs WHERE id='1archived'")['thread_id']);
    check($archived['status']==='answered'&&$archived['replyState']==='source_answered'
        &&$archived['data']['archived']&&!$archived['canReply'],'Kaynak yanıtı doğrulanırken soru arşivden çıkarıldı.');
    $undated=$repo->detail((int)$db->one("SELECT thread_id FROM inbox_jobs WHERE id='1undated'")['thread_id']);
    check($undated['status']==='answered'&&$undated['replyState']==='source_answered'&&!$undated['canReply'],'Tarihsiz yanıt doğrulanmış teslim sayılmamalı.');
    $db->run("UPDATE inbox_jobs SET state='unknown' WHERE id='1valid'");
    $adapter->syncReadOnly(1,time()+30);
    $adapter->syncReadOnly(1,time()+30);
    $switch=true;
    try{
        $adapter->syncReadOnly(1,time()+30);
        throw new RuntimeException('Bağlantı değişikliği göz ardı edildi.');
    }catch(Omnigo\SyncFailure $error){
        check($error->httpStatus===409,'Bağlantı değişikliği yanlış sınıflandırıldı.');
    }
    check($db->one("SELECT state FROM inbox_jobs WHERE id='1valid'")['state']==='unknown','Eski bağlantı sonucu uygulandı.');
    echo "İdefix ürün yanıtları zaman, kaynak, soru, mağaza ve tekilleştirme kontrolleri geçti.\n";
}finally{unlink($key);}

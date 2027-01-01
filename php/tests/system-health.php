<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
use Omnigo\{Database,SystemHealth,SystemHealthActions};
$db=new Database(['dsn'=>'sqlite::memory:']);$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));
$dir=sys_get_temp_dir().'/omnigo-health-'.bin2hex(random_bytes(8));mkdir($dir,0700);$now=time();$health=new SystemHealth($db,$dir);
$db->run("INSERT INTO companies VALUES(2,'Örnek mağaza')");$db->run("INSERT INTO jobs(company_id,provider,state,next_run) VALUES(2,'Hepsiburada Hakediş','blocked',0)");
$check=static function($v,$m){if(!$v)throw new RuntimeException($m);};
try{
    $before=$db->all('SELECT * FROM jobs');$r=$health->inspect($now,['free'=>50000000000,'total'=>100000000000]);$states=array_column($r['checks'],'state','id');
    $check($states['transfers']==='healthy','Bilerek kapatılan hakediş aktarımı arıza gösterildi.');
    $check($states['backup']==='error'&&$states['monitor']==='error','Eksik bakım kanıtı sağlıklı gösterildi.');
    file_put_contents($dir.'/backup-status.json',json_encode(['state'=>'verified','lastSuccess'=>gmdate('c',$now)]));
    file_put_contents($dir.'/restore-drill-result.json',json_encode(['success'=>true,'completedAt'=>gmdate('c',$now)]));
    $r=$health->run($now);$states=array_column($r['checks'],'state','id');$check($states['backup']==='healthy'&&$states['monitor']==='healthy'&&$states['restore']==='healthy','Yeni kayıtlar tanınmadı.');
    $r=$health->inspect($now+2000,['free'=>100,'total'=>100000000000]);$states=array_column($r['checks'],'state','id');$check($states['disk']==='error'&&$states['monitor']==='error','Kapasite / durmuş denetim uyarısı yok.');
    $diskCheck=static fn($free,$total)=>array_column($health->inspect($now,['free'=>$free,'total'=>$total])['checks'],null,'id')['disk'];
    $gib=1073741824;
    $shared=$diskCheck(87*$gib,1000*$gib);
    $check($shared['state']==='warning'&&str_contains($shared['message'],'63,0 GB')&&str_contains($shared['message'],'Paylaşımlı'),'Shared host headroom');
    $check($diskCheck(49*$gib,1000*$gib)['state']==='error','Host pressure below five percent');
    $check($diskCheck(150*$gib,1000*$gib)['state']==='healthy','Warning boundary');
    $check($diskCheck($gib/2,2*$gib)['state']==='error','Absolute capacity floor');
    $check($diskCheck(5,4)['state']==='warning','Invalid disk reading');
    $r=$health->inspect($now+150000);$check(array_column($r['checks'],'state','id')['backup']==='error','Eski yedek sağlıklı gösterildi.');
    $check($db->all('SELECT * FROM jobs')===$before,'Bakım kontrolü aktarım kuyruğunu değiştirdi.');
    $db->run("INSERT INTO jobs(company_id,provider,state,next_run,attempts,error) VALUES(2,'n11','blocked',?,4,'Pazaryeri yetkisi doğrulanamadı.'),(2,'PTT AVM','failed',?,5,'token=özel-değer')",[$now+300,$now+600]);
    $r=$health->inspect($now);$transfers=array_column($r['checks'],null,'id')['transfers'];
    $check(count($transfers['details'])===2&&$transfers['details'][0]['company']==='Örnek mağaza'&&$transfers['details'][0]['job']==='n11','Sorunlu aktarım kayıtları gösterilmedi.');
    $check(str_contains($transfers['details'][0]['reason'],'API erişimini reddetti'),'Bilinen hata nedeni eksik.');
    $db->run("UPDATE jobs SET error=? WHERE provider='n11'",[Omnigo\SyncQueue::AUTHORIZATION_ERROR]);
    $coded=array_column($health->inspect($now)['checks'],null,'id')['transfers'];
    $check($coded['details']===$transfers['details'],'Eski kayıt ve yetki kodu aynı açıklamayı vermeli.');
    $check(str_contains($transfers['details'][1]['reason'],'kesin neden belirtilmiyor'),'Bilinmeyen hata nedeni yanlış yorumlandı.');
    $check(!str_contains(json_encode($r,JSON_UNESCAPED_UNICODE),'özel-değer'),'Kuyruktaki ham hata metni dışarı çıktı.');
    $json=json_encode($health->run($now));$check(!str_contains($json,'dsn')&&!str_contains($json,'password')&&!str_contains($json,'backup.key'),'Hassas sistem bilgisi döndü.');
    $actions=new SystemHealthActions($dir);
    $before=$db->all('SELECT * FROM jobs');
    $job=$actions->enqueue('disk');
    $check($job['state']==='queued'&&$actions->enqueue('disk')===$job,'İşlem kuyruğu yinelendi.');
    $check($job['scheduledAt']>$job['requestedAt']&&$job['scheduledAt']%900===0,'Planlanan çalışma zamanı yanlış.');
    $actions->enqueue('restore');
    $actions->enqueue('transfers');
    $actions->runPending($health,$db);
    $jobs=$actions->status()['jobs'];
    $check($jobs['disk']['state']==='done'&&str_contains($jobs['disk']['message'],'GB'),'Disk işlemi sonucu kaydedilmedi.');
    $check($jobs['disk']['startedAt']>=$job['requestedAt']&&$jobs['disk']['completedAt']>=$jobs['disk']['startedAt'],'İşlem süresi kaydedilmedi.');
    $check($jobs['transfers']['state']==='done'&&str_contains($jobs['transfers']['message'],'2 hatalı'),'Aktarım denetimi sonucu eksik.');
    $check($jobs['restore']['state']==='failed','Eksik arşiv başarılı kabul edildi.');
    $check($db->all('SELECT * FROM jobs')===$before,'Arka plan denetimi aktarım görevlerini değiştirdi.');
    $check($actions->enqueue('disk')===$jobs['disk'],'Tamamlanan işlem hemen tekrar sıraya alındı.');
    $db->run("INSERT INTO companies VALUES(3,'Second store')");
    $db->run('INSERT INTO company_profiles(company_id,payload) VALUES(3,?)',[json_encode(['setupOptions'=>['live'=>[],'manual'=>[]]],JSON_THROW_ON_ERROR)]);
    $db->run("INSERT INTO jobs(company_id,provider,state,next_run,lease_until) VALUES
        (2,'Shopify Stok','pending',0,NULL),(2,'Shopify','pending',0,NULL),(3,'Shopify','running',0,0)");
    $status=static fn()=>array_column($health->inspect($now)['checks'],null,'id')['transfers'];
    $transfers=$status();
    $check(str_contains($transfers['message'],'2 hatalı / durdurulmuş · 1 geciken / takılan')
        &&array_column($transfers['details'],'job')===['n11','PTT AVM','Shopify']
        &&$transfers['details'][2]['company']==='Örnek mağaza','Disabled transfers changed the delay count or hid an active job.');
    $db->run('UPDATE company_profiles SET payload=? WHERE company_id=3',[json_encode(['setupOptions'=>['live'=>['orders'],'manual'=>[]]],JSON_THROW_ON_ERROR)]);
    $transfers=$status();
    $check(str_contains($transfers['message'],'2 geciken / takılan')&&end($transfers['details'])['company']==='Second store',
        'Re-enabled transfers must be checked immediately, including expired leases.');
    echo "Bakım kontrolleri, görev kuyruğu, sonuçlar ve aktarım kayıtlarının korunması doğrulandı.\n";
}finally{foreach(glob($dir.'/*') as $file)unlink($file);rmdir($dir);}

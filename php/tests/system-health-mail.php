<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
use Omnigo\{Database,MailQueue,SystemHealthAlerts,NotificationMailPolicy};
$db=new Database(['dsn'=>'sqlite::memory:']);$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));
$db->run("INSERT INTO users VALUES(1,'admin@example.test','Yönetici','x','admin',NULL)");
$dir=sys_get_temp_dir().'/omnigo-health-mail-'.bin2hex(random_bytes(8));mkdir($dir,0700);
$config=['system_health_storage'=>$dir,'mail'=>['enabled'=>true,'from'=>'no-reply@example.test','transport'=>'mail','key'=>base64_encode(str_repeat('m',32))]];
$mail=new MailQueue($db,$config);$alerts=new SystemHealthAlerts($db,$mail,$dir);$now=time();$check=static function($v,$m){if(!$v)throw new RuntimeException($m);};
$report=['checks'=>[['id'=>'backup','label'=>'Şifreli yedekleme','state'=>'error','message'=>'Yedek gecikti.']]];
try{
    $alerts->scan($report,$now);$alerts->scan($report,$now+1);$check((int)$db->one('SELECT COUNT(*) n FROM mail_outbox')['n']===1,'Aynı arıza birden fazla ileti üretti.');
    $sent=[];$mail->runOne(function($to,$subject,$body)use(&$sent){$sent[]=[$to,$subject,$body];return true;});$check(count($sent)===1&&$sent[0][0]==='admin@omnigoglobal.com','Uyarı doğru alıcıya gönderilmedi.');
    $report['checks'][0]['state']='warning';$alerts->scan($report,$now+2);$check((int)$db->one('SELECT COUNT(*) n FROM mail_outbox')['n']===1,'Uyarı varken yanlış toparlanma gönderildi.');
    $report['checks'][0]['state']='healthy';$alerts->scan($report,$now+3);$alerts->scan($report,$now+4);$check((int)$db->one('SELECT COUNT(*) n FROM mail_outbox')['n']===2,'Toparlanma yinelendi veya eksik.');
    $db->run("UPDATE mail_outbox SET next_run=? WHERE state='pending'",[time()]);$mail->runOne(function($to,$subject,$body)use(&$sent){$sent[]=[$to,$subject,$body];return true;});$check(count($sent)===2&&str_contains($sent[1][1],'düzeldi'),'Toparlanma iletisi gönderilmedi.');
    $report['checks'][0]['state']='error';$alerts->scan($report,$now+5);$report['checks'][0]['state']='healthy';$alerts->scan($report,$now+6);$db->run("UPDATE mail_outbox SET next_run=? WHERE state='pending'",[time()]);$mail->runOne(fn()=>throw new RuntimeException('Eski sorun gönderilmemeli.'));$check($db->one("SELECT COUNT(*) n FROM mail_outbox WHERE state='cancelled'")['n']===1,'Düzelmiş eski uyarı iptal edilmedi.');
    $check(!NotificationMailPolicy::allows(['type'=>'system-health','to'=>'outside@example.test']),'İzinsiz bakım alıcısı kabul edildi.');
    echo "Bakım posta kuyruğu: tek uyarı, tek toparlanma, doğru alıcı ve eski uyarının iptali geçti.\n";
}finally{foreach(glob($dir.'/*') as $file)unlink($file);rmdir($dir);}

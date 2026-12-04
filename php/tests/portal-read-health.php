<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
use Omnigo\{AccountDirectorySchema,Database,HttpError,ManagementSchema,PortalReadHealth};

function verify(bool $result):void{if(!$result)throw new RuntimeException('Kullanıcı bağlantı kontrolü doğrulanamadı.');}

$db=new Database(['dsn'=>'sqlite::memory:']);
$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));
AccountDirectorySchema::ensure($db);
ManagementSchema::install($db);
$db->run("INSERT INTO companies VALUES(1,'Yerel Mağaza'),(2,'İkinci Mağaza')");
$db->run("INSERT INTO users VALUES(1,'admin@example.test','Yönetici','x','admin',NULL),(2,'client@example.test','Müşteri','x','client',1),(3,'other@example.test','Diğer','x','client',2)");
$now=time();
$db->run('INSERT INTO sessions VALUES(?,?,?,?)',[str_repeat('a',64),2,'test-csrf',$now+3600]);
$folder=sys_get_temp_dir().'/portal-read-health-'.bin2hex(random_bytes(12));
$health=new PortalReadHealth($db,$folder);
try{
 $health->record(2,1,['readings'=>[
  'workspace'=>['status'=>200,'at'=>$now,'lastSuccess'=>$now],
  'inventory'=>['status'=>503,'at'=>$now,'lastSuccess'=>$now-30],
 ]]);
 $rows=array_column($health->report(['role'=>'admin'],0)['items'],null,'name');
 verify($rows['Müşteri']['hasSession']);
 verify($rows['Müşteri']['company']==='Yerel Mağaza'&&$rows['Müşteri']['readings']['workspace']['status']===200);
 verify($rows['Müşteri']['readings']['inventory']['status']===503&&$rows['Müşteri']['readings']['inventory']['lastSuccess']===$now-30);
 verify($rows['Diğer']['readings']===[]&&$rows['Diğer']['reportedAt']===null);
 verify(!str_contains(json_encode($rows),'@example.test'));
 try{$health->report(['role'=>'client'],0);verify(false);}catch(HttpError $error){verify($error->getCode()===403);}
 $db->run('UPDATE users SET company_id=2 WHERE id=2');
 $rows=array_column($health->report(['role'=>'admin'],0)['items'],null,'name');
 verify($rows['Müşteri']['readings']===[]);
}finally{
 foreach(glob($folder.'/*')?:[] as $file)unlink($file);
 if(is_dir($folder))rmdir($folder);
}
echo "Kullanıcı aktarımı: ölçüm, son başarılı okuma, rol ve mağaza sınırları geçti.\n";

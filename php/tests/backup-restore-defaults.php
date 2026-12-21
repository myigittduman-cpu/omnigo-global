<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
use Omnigo\{Database,BackupArchive,BackupRestore,StreamingBackup,BackupFiles,BackupRestoreMeasurement};
function verify(bool $ok,string $message):void{if(!$ok)throw new RuntimeException($message);}
function fresh():Database{$db=new Database(['dsn'=>'sqlite::memory:']);$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));return $db;}
function snapshot(Database $db):array{return [$db->all('SELECT * FROM install_state'),$db->all('SELECT * FROM application_preferences'),$db->all('SELECT * FROM companies')];}
$folder=sys_get_temp_dir().'/omnigo-restore-defaults-'.bin2hex(random_bytes(6));mkdir($folder,0700);$key=random_bytes(32);
try{
 $source=fresh();$source->run("INSERT INTO companies VALUES(1,'Örnek müşteri')");
 $source->run("UPDATE application_preferences SET preference_value='0',version=3,updated=123 WHERE preference_key='operation_mail_enabled'");
 $archive=BackupArchive::create($source,$key);$file=$folder.'/source.ogbackup';StreamingBackup::create($source,$key,$file,$folder);
 foreach(['compact','stream'] as $format){
  $target=fresh();
  $measurement=new BackupRestoreMeasurement();
  $created=$format==='compact'?BackupArchive::restore($target,$archive,$key)
      :BackupRestore::restore($target,$file,$key,$folder.'/measured')['createdAt'];
  $result=$measurement->complete($created);
  verify(is_string($created)&&$result['backupCreatedAt']===$created&&$result['backupAgeAtStartSeconds']===strtotime($result['startedAt'])-strtotime($created),'Yedek yaşı doğrulanan arşivden alınmalı.');
  verify($result['restoreDurationMs']>=0&&$target->all('SELECT * FROM companies')===$source->all('SELECT * FROM companies'),'Ölçülen kurtarma eksik.');
  $restore=function(Database $db,string $suffix)use($format,$archive,$file,$key,$folder):void{if($format==='compact')BackupArchive::restore($db,$archive,$key);else BackupRestore::restore($db,$file,$key,$folder.'/'.$suffix);};
  foreach(['0','1'] as $seed){$target=fresh();$target->run("UPDATE application_preferences SET preference_value=?,version=1,updated=0 WHERE preference_key='operation_mail_enabled'",[$seed]);$restore($target,$format.'-'.$seed);verify($target->all('SELECT * FROM companies')===$source->all('SELECT * FROM companies'),'Müşteri verisi eksik.');verify($target->all('SELECT * FROM application_preferences')===$source->all('SELECT * FROM application_preferences'),'Yedekteki tercih aynen korunmalı.');}
  foreach(['changed','unknown','malformed','occupied'] as $kind){
   $target=fresh();$target->run("UPDATE application_preferences SET preference_value=?,version=?,updated=0 WHERE preference_key='operation_mail_enabled'",[$kind==='malformed'?'unexpected':'1',$kind==='changed'?2:1]);
   if($kind==='unknown')$target->run("INSERT INTO application_preferences VALUES('other','x',1,0)");
   if($kind==='occupied')$target->run("INSERT INTO companies VALUES(9,'Mevcut müşteri')");
   $before=snapshot($target);$rejected=false;try{$restore($target,$format.'-'.$kind);}catch(RuntimeException $error){$rejected=str_contains($error->getMessage(),'Hedef boş değil');}
   verify($rejected&&snapshot($target)===$before,'Dolu veya değiştirilmiş hedef korunmalı: '.$kind);verify(!file_exists($folder.'/'.$format.'-'.$kind),'Başarısız evrak hedefi yayımlanmamalı.');
  }
  $target=fresh();$before=snapshot($target);$target->pdo->exec("CREATE TRIGGER reject_restore BEFORE INSERT ON companies BEGIN SELECT RAISE(ABORT,'test'); END;");
  try{$restore($target,$format.'-rollback');}catch(Throwable){}verify(snapshot($target)===$before,'Hata durumunda başlangıç tercihi ve kurulum satırı geri alınmalı.');
 }
 $clock=new BackupRestoreMeasurement();
 $start=strtotime($clock->complete(null)['startedAt']);
 usleep(20000);
 $report=$clock->complete(gmdate('c',$start-90000));
 verify($report['backupAgeAtStartSeconds']===90000&&$report['restoreDurationMs']>=15,'Yedek yaşı ile çalışmanın süresi ayrı ölçülmeli.');
 foreach([null,[],gmdate('c',$start+1),'2026-02-30T00:00:00+00:00','invalid'] as $invalid){
  $report=$clock->complete($invalid);
  verify($report['backupCreatedAt']===null&&$report['backupAgeAtStartSeconds']===null,'Geçersiz tarih sıfır yaş gibi görünmemeli.');
 }
 echo "İki yedek biçiminde geri yükleme, süre, yedek yaşı, hedef koruması ve atomik geri alma geçti.\n";
}finally{BackupFiles::removeStaging($folder);}

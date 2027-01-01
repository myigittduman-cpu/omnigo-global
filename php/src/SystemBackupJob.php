<?php
declare(strict_types=1);
namespace Omnigo;

/** Shared encrypted backup for the scheduled CLI command and maintenance worker. */
final class SystemBackupJob
{
    public static function run(string $storage,callable $database,?callable $progress=null):bool
    {
        $directory=$storage.'/backups';
        $statusFile=$storage.'/backup-status.json';
        $lock=fopen($storage.'/backup.lock','c');
        if(!$lock)throw new \RuntimeException('Yedekleme kilidi açılamadı.');
        try{
            if(!flock($lock,LOCK_EX|LOCK_NB))return false;
            if($progress)$progress('Yedek hazırlığı yapılıyor.');
            if(!is_dir($directory)&&!mkdir($directory,0700,true))
                throw new \RuntimeException('Yedek dizini oluşturulamadı.');
            $keyFile=$storage.'/backup.key';
            if(!StorageKey::managed() && !is_file($keyFile)){
                if(glob($directory.'/*.ogbackup'))
                    throw new \RuntimeException('Mevcut yedeklerin anahtarı eksik; yeni anahtar oluşturulmadı.');
                $handle=fopen($keyFile,'x');
                if(!$handle)throw new \RuntimeException('Anahtar kaydedilemedi.');
                try{
                    if(fwrite($handle,random_bytes(32))!==32)throw new \RuntimeException('Anahtar kaydedilemedi.');
                }finally{fclose($handle);}
                chmod($keyFile,0600);
            }
            $key=StorageKey::read($keyFile);
            $path=$directory.'/portal-'.gmdate('Ymd-His').'-'.bin2hex(random_bytes(4)).'.ogbackup';
            $temporary=$path.'.tmp';
            if($progress)$progress('Şifreli arşiv oluşturuluyor ve doğrulanıyor.');
            $details=StreamingBackup::create($database(),$key,$temporary,$storage);
            if(class_exists(WebsiteRecoveryArchive::class))WebsiteRecoveryArchive::companion($storage,$path,$key);
            if(!rename($temporary,$path))throw new \RuntimeException('Yedek tamamlanamadı.');
            $status=['lastAttempt'=>gmdate('c'),'lastSuccess'=>gmdate('c'),'state'=>'verified','file'=>basename($path),
                'bytes'=>filesize($path),'sha256'=>hash_file('sha256',$path),...$details];
            $publicKey=$storage.'/backup-recovery-public.pem';
            if($progress)$progress('Yedek ve kurtarma kaydı hazırlanıyor.');
            if(is_file($publicKey))$status['transport']=BackupOffsite::prepare($path,$status,$key,file_get_contents($publicKey));
            self::writeStatus($statusFile,$status);
            return true;
        }catch(\Throwable $error){
            if(isset($temporary)&&is_file($temporary))unlink($temporary);
            $status=is_file($statusFile)?(json_decode(file_get_contents($statusFile),true)?:[]):[];
            self::writeStatus($statusFile,[...$status,'lastAttempt'=>gmdate('c'),'state'=>'failed',
                'error'=>'Yedekleme tamamlanamadı; son başarılı yedek korundu.']);
            throw $error;
        }finally{fclose($lock);}
    }

    private static function writeStatus(string $file,array $status):void
    {
        if(file_put_contents($file.'.tmp',json_encode($status,JSON_THROW_ON_ERROR),LOCK_EX)===false||
            !rename($file.'.tmp',$file))throw new \RuntimeException('Yedek durumu kaydedilemedi.');
    }
}

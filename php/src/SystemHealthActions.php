<?php
declare(strict_types=1);
namespace Omnigo;

/** Fixed maintenance operations shared by the admin endpoint and the CLI worker. */
final class SystemHealthActions
{
    private const LABELS=[
        'backup'=>'Şifreli yedek oluştur',
        'restore'=>'Yedek bütünlüğünü doğrula',
        'transfers'=>'Aktarım görevlerini denetle',
        'commands'=>'Stok ve fiyat kayıtlarını denetle',
        'disk'=>'Disk alanını yeniden ölç',
        'monitor'=>'Bakım denetimini çalıştır',
    ];

    public function __construct(private string $storage){}

    public function status():array
    {
        return ['labels'=>self::LABELS,'jobs'=>$this->read('system-health-actions.json')];
    }

    public function enqueue(mixed $id):array
    {
        if(!is_string($id)||!isset(self::LABELS[$id]))Http::fail(400,'Geçerli bir bakım işlemi seçin.');
        return $this->change(function(array &$jobs)use($id):array{
            $current=$jobs[$id]??null;
            if(in_array($current['state']??null,['queued','running'],true))return $current;
            if(($current['completedAt']??0)>time()-60)return $current;
            return $jobs[$id]=['state'=>'queued','requestedAt'=>time()];
        });
    }

    /** The CLI caller must hold the system health worker lock. */
    public function runPending(SystemHealth $health):void
    {
        if(PHP_SAPI!=='cli')throw new \LogicException('Bakım işlemleri yalnız komut satırında çalıştırılır.');
        $queued=$this->change(static function(array &$jobs):array{
            foreach($jobs as &$job){
                if($job['state']==='running'){
                    $job['state']='failed';
                    $job['completedAt']=time();
                    $job['message']='Önceki çalışma kesildi. Sonucu inceleyip yeniden deneyin.';
                }
            }
            unset($job);
            return array_keys(array_filter($jobs,static fn(array $job):bool=>$job['state']==='queued'));
        });
        foreach($queued as $id){
            $this->change(static function(array &$jobs)use($id):void{$jobs[$id]['state']='running';});
            try{
                $message=match($id){
                    'backup'=>$this->backup(),
                    'restore'=>$this->verifyBackup(),
                    default=>$this->scan($health,$id),
                };
                $state='done';
            }catch(\Throwable $error){
                error_log('Omnigo bakım işlemi '.$id.': '.get_class($error));
                $state='failed';
                $message='İşlem doğrulanamadı. Son başarılı kayıt korunuyor.';
            }
            $this->change(static function(array &$jobs)use($id,$state,$message):void{
                $jobs[$id]=[...$jobs[$id],'state'=>$state,'message'=>$message,'completedAt'=>time()];
            });
        }
    }

    private function scan(SystemHealth $health,string $id):string
    {
        $report=$id==='monitor'?$health->run():$health->inspect();
        foreach($report['checks'] as $check)if($check['id']===$id)return $check['message'];
        throw new \RuntimeException('Bakım kontrolü bulunamadı.');
    }

    private function backup():string
    {
        $previous=$this->read('backup-status.json')['file']??null;
        $null=PHP_OS_FAMILY==='Windows'?'NUL':'/dev/null';
        $process=proc_open([PHP_BINARY,dirname(__DIR__).'/bin/backup.php'],[
            ['file',$null,'r'],['file',$null,'w'],['file',$null,'w'],
        ],$pipes,dirname(__DIR__));
        if(!is_resource($process)||proc_close($process)!==0)throw new \RuntimeException('Yedekleme çalışmadı.');
        $status=$this->read('backup-status.json');
        if(($status['state']??null)!=='verified'||empty($status['file'])||$status['file']===$previous)
            throw new \RuntimeException('Yeni yedek doğrulanamadı.');
        return 'Yeni şifreli yedek oluşturuldu ve doğrulandı.';
    }

    private function verifyBackup():string
    {
        $status=$this->read('backup-status.json');
        $file=$status['file']??'';
        if(!is_string($file)||!preg_match('/^portal-[0-9]{8}-[0-9]{6}-[a-f0-9]{8}\.ogbackup$/D',$file))
            throw new \RuntimeException('Doğrulanacak yedek bulunamadı.');
        $path=$this->storage.'/backups/'.$file;
        $keyPath=$this->storage.'/backup.key';
        $key=is_file($keyPath)?file_get_contents($keyPath):false;
        $checksum=is_file($path)&&!is_link($path)?hash_file('sha256',$path):false;
        if(!is_string($key)||strlen($key)!==32||!is_string($checksum)||
            !hash_equals($status['sha256']??'',$checksum))
            throw new \RuntimeException('Yedek bütünlüğü doğrulanamadı.');
        BackupVerification::inspect($path,$key);
        return 'Yedek arşivi ve içindeki dosyalar doğrulandı. Geri yükleme provası kaydı güncellenmedi.';
    }

    private function read(string $name):array
    {
        $file=$this->storage.'/'.$name;
        if(!is_file($file))return [];
        return json_decode(file_get_contents($file),true,32,JSON_THROW_ON_ERROR);
    }

    private function change(callable $update):mixed
    {
        $file=$this->storage.'/system-health-actions.json';
        $lock=fopen($this->storage.'/system-health-actions.lock','c');
        if(!$lock||!flock($lock,LOCK_EX))throw new \RuntimeException('Bakım işlem kilidi açılamadı.');
        $temporary=$file.'.tmp';
        try{
            $jobs=$this->read('system-health-actions.json');
            $previous=$jobs;
            $result=$update($jobs);
            if($previous!==$jobs){
                if(file_put_contents($temporary,json_encode($jobs,JSON_THROW_ON_ERROR),LOCK_EX)===false||
                    !chmod($temporary,0600)||!rename($temporary,$file))
                    throw new \RuntimeException('Bakım işlemi kaydedilemedi.');
            }
            return $result;
        }finally{
            if(is_file($temporary))unlink($temporary);
            fclose($lock);
        }
    }
}

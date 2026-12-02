<?php
declare(strict_types=1);
namespace Omnigo;

/** Yerel durum denetimi; pazaryerine istek, otomatik onarım veya müşteri ayarı değişikliği yapmaz. */
final class SystemHealth
{
    public function __construct(private Database $db,private string $storage){}
    private function file(string $name):array
    {
        $path=$this->storage.'/'.$name;
        if(!is_file($path)||filesize($path)>1048576)return [];
        try{$value=json_decode(file_get_contents($path),true,32,JSON_THROW_ON_ERROR);return is_array($value)?$value:[];}catch(\Throwable){return [];}
    }
    public function inspect(?int $now=null,?array $disk=null):array
    {
        $now??=time();$checks=[];
        $add=static function(string $id,string $label,string $state,string $message,?string $checked=null)use(&$checks){$checks[]=['id'=>$id,'label'=>$label,'state'=>$state,'message'=>$message,'lastSuccessAt'=>$checked];};
        $backup=$this->file('backup-status.json');$at=strtotime($backup['lastSuccess']??'')?:0;
        $add('backup','Şifreli yedekleme',($backup['state']??'')==='verified'&&$at<=$now+300&&$at>=$now-129600?'healthy':'error',$at?'Son başarılı yedek tarihi izleniyor.':'Başarılı yedekleme kaydı bulunamadı.',$at?gmdate('c',$at):null);
        $drill=$this->file('restore-drill-result.json');$at=strtotime($drill['completedAt']??'')?:0;
        $add('restore','Geri yükleme provası',!empty($drill['success'])&&$at<=$now+300&&$at>=$now-3888000?'healthy':'warning',$at?'Son kayıtlı kurtarma provası; 45 günden sonra yenileme uyarısı gösterilir.':'Doğrulanmış kurtarma provası kaydı bulunamadı.',$at?gmdate('c',$at):null);
        try{
            // Elle yönetilen hakedişlerin bilerek kapatılan eski aktarım işleri arıza değildir.
            $row=$this->db->one("SELECT COUNT(*) AS job_count,SUM(CASE WHEN state IN ('blocked','failed') THEN 1 ELSE 0 END) AS failed_count,SUM(CASE WHEN state='running' AND COALESCE(lease_until,0)<? THEN 1 WHEN state='pending' AND COALESCE(next_run,0)<? THEN 1 ELSE 0 END) AS delayed_count FROM jobs WHERE provider NOT LIKE '% Hakediş'",[$now-300,$now-1800]);
            $failed=(int)($row['failed_count']??0);$late=(int)($row['delayed_count']??0);
            $add('transfers','Aktarım görevleri',$failed||$late?'error':'healthy',(int)$row['job_count'].' görev · '.$failed.' hatalı / durdurulmuş · '.$late.' geciken / takılan.');
        }catch(\Throwable){$add('transfers','Aktarım görevleri','error','Görev durumları okunamadı; yönetici incelemesi gerekiyor.');}
        if(IntegrationImportSchema::tableAvailable($this->db,'inventory_commands','state')){
            $count=(int)$this->db->one("SELECT COUNT(*) total FROM inventory_commands WHERE state='failed'")['total'];
            $add('commands','Stok ve fiyat işlemleri',$count?'warning':'healthy',$count.' başarısız kayıt; otomatik yeniden gönderim yapılmadı.');
        }
        $free=$disk['free']??@disk_free_space($this->storage);$total=$disk['total']??@disk_total_space($this->storage);
        if(is_numeric($free)&&is_numeric($total)&&$total>0){$ratio=$free/$total;$state=$free<1073741824||$ratio<.05?'error':($ratio<.15?'warning':'healthy');$add('disk','Sunucu disk bölümü',$state,number_format($free/1073741824,1,',','.').' GB boş · %'.number_format($ratio*100,1,',','.').' boş alan. Bu değer hosting hesabı kotasından farklı olabilir.');}
        else $add('disk','Sunucu disk bölümü','warning','Disk kapasitesi bu sunucuda okunamıyor.');
        $monitor=$this->file('system-health.json');$last=strtotime($monitor['checkedAt']??'')?:0;
        $add('monitor','Otomatik bakım denetimi',$last<=$now+300&&$last>=$now-1800?'healthy':'error',$last?'15 dakikalık denetimin son çalışması izleniyor.':'Otomatik denetim henüz doğrulanmadı.',$last?gmdate('c',$last):null);
        return ['checkedAt'=>gmdate('c',$now),'checks'=>$checks,'alerts'=>count(array_filter($checks,static fn($c)=>$c['state']!=='healthy')),'automaticLastRun'=>$last?gmdate('c',$last):null,'history'=>array_slice($monitor['history']??[],-16)];
    }
    public function run(?int $now=null):array
    {
        $now??=time();$report=$this->inspect($now);
        // Bu çalışmanın kalp atışı, önceki eksik / eski çalışma uyarısını kapatır.
        foreach($report['checks'] as &$check)if($check['id']==='monitor')$check=[...$check,'state'=>'healthy','message'=>'Otomatik bakım denetimi başarıyla çalıştı.','lastSuccessAt'=>gmdate('c',$now)];unset($check);
        $report['alerts']=count(array_filter($report['checks'],static fn($c)=>$c['state']!=='healthy'));
        $report['automaticLastRun']=gmdate('c',$now);$report['history']=array_slice([...$report['history'],['checkedAt'=>gmdate('c',$now),'alerts'=>$report['alerts']]],-16);
        $file=$this->storage.'/system-health.json';$temporary=$file.'.'.bin2hex(random_bytes(4)).'.tmp';
        try{if(file_put_contents($temporary,json_encode($report,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),LOCK_EX)===false||!rename($temporary,$file))throw new \RuntimeException('Bakım denetimi kaydedilemedi.');chmod($file,0600);}finally{if(is_file($temporary))unlink($temporary);}
        return $report;
    }
}

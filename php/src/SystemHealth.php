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
        $add=static function(string $id,string $label,string $state,string $message,?string $checked=null,array $details=[])use(&$checks){$checks[]=['id'=>$id,'label'=>$label,'state'=>$state,'message'=>$message,'lastSuccessAt'=>$checked,'details'=>$details];};
        $backup=$this->file('backup-status.json');$at=strtotime($backup['lastSuccess']??'')?:0;
        $add('backup','Şifreli yedekleme',($backup['state']??'')==='verified'&&$at<=$now+300&&$at>=$now-129600?'healthy':'error',$at?'Son başarılı yedek tarihi izleniyor.':'Başarılı yedekleme kaydı bulunamadı.',$at?gmdate('c',$at):null);
        $drill=$this->file('restore-drill-result.json');$at=strtotime($drill['completedAt']??'')?:0;
        $add('restore','Geri yükleme provası',!empty($drill['success'])&&$at<=$now+300&&$at>=$now-3888000?'healthy':'warning',$at?'Son kayıtlı kurtarma provası; 45 günden sonra yenileme uyarısı gösterilir.':'Doğrulanmış kurtarma provası kaydı bulunamadı.',$at?gmdate('c',$at):null);
        try{
            [$count,$failed,$late,$jobs]=$this->transfers($now);
            $add('transfers','Aktarım görevleri',$failed||$late?'error':'healthy',$count.' görev · '.$failed.' hatalı / durdurulmuş · '.$late.' geciken / takılan.',null,$jobs);
        }catch(\Throwable){$add('transfers','Aktarım görevleri','error','Görev durumları okunamadı; yönetici incelemesi gerekiyor.');}
        if(IntegrationImportSchema::tableAvailable($this->db,'inventory_commands','state')){
            $count=(int)$this->db->one("SELECT COUNT(*) total FROM inventory_commands WHERE state='failed' AND ".PortalCompanies::related($this->db,'company_id'))['total'];
            $add('commands','Stok ve fiyat işlemleri',$count?'warning':'healthy',$count.' başarısız kayıt; otomatik yeniden gönderim yapılmadı.');
        }
        $free=$disk['free']??@disk_free_space($this->storage);$total=$disk['total']??@disk_total_space($this->storage);
        if(is_numeric($free)&&is_numeric($total)&&$total>0&&$free>=0&&$free<=$total){
            $gib=1073741824;
            $ratio=$free/$total;
            $state=$free<$gib||$ratio<.05?'error':($ratio<.15?'warning':'healthy');
            $message=number_format($total/$gib,1,',','.').' GB sunucu alanının '.number_format($free/$gib,1,',','.').' GB kadarı boş (%'.number_format($ratio*100,1,',','.').').';
            if($state!=='healthy'){
                $gap=max($total*.15,$gib)-$free;
                $message.=' Mevcut kapasitede uyarı eşiğine ulaşmak için en az '.number_format(ceil($gap*10/$gib)/10,1,',','.').' GB daha boş alan gerekiyor.';
                $message.=' Hosting hesabı kotasını ayrıca kontrol edin. Paylaşımlı disk için barındırma sağlayıcısına başvurun.';
            }
            $add('disk','Sunucu disk bölümü',$state,$message);
        }else $add('disk','Sunucu disk bölümü','warning','Disk kapasitesi bu sunucuda doğrulanamadı.');
        $monitor=$this->file('system-health.json');$last=strtotime($monitor['checkedAt']??'')?:0;
        $add('monitor','Otomatik bakım denetimi',$last<=$now+300&&$last>=$now-1800?'healthy':'error',$last?'15 dakikalık denetimin son çalışması izleniyor.':'Otomatik denetim henüz doğrulanmadı.',$last?gmdate('c',$last):null);
        return ['checkedAt'=>gmdate('c',$now),'checks'=>$checks,'alerts'=>count(array_filter($checks,static fn($c)=>$c['state']!=='healthy')),'automaticLastRun'=>$last?gmdate('c',$last):null,'history'=>array_slice($monitor['history']??[],-16)];
    }
    private function transfers(int $now):array
    {
        // Bilerek manuel yönetilen hakedişler otomatik aktarım arızası sayılmaz.
        $delayed="(j.state='running' AND COALESCE(j.lease_until,0)<?) OR (j.state='pending' AND COALESCE(j.next_run,0)<?)";
        $automatic="j.provider NOT LIKE '% Hakediş' AND ".PortalCompanies::related($this->db,'j.company_id');
        $boundaries=[$now-300,$now-1800];
        $count=(int)$this->db->one("SELECT COUNT(*) total FROM jobs j WHERE $automatic")['total'];
        $rows=$this->db->all("SELECT j.company_id,c.name company,j.provider,j.state,j.error,j.attempts,j.next_run
            FROM jobs j JOIN companies c ON c.id=j.company_id
            WHERE $automatic AND (j.state IN ('blocked','failed') OR ($delayed))
            ORDER BY CASE WHEN j.state IN ('blocked','failed') THEN 0 ELSE 1 END,j.next_run,j.id",$boundaries);
        $failed=0;$late=0;$details=[];
        $providers=array_flip(IntegrationImportPresentation::PROVIDERS);
        foreach($rows as $row){
            $company=(int)$row['company_id'];
            if(in_array($row['state'],['blocked','failed'],true)){
                if(TransferSnapshot::protectedCatalogRead($this->db,$company,$row['provider']))continue;
                $failed++;
            }else{
                if(!CustomerSetupSelection::jobEnabled($this->db,$company,$row['provider']))continue;
                $late++;
            }
            if(count($details)>=40)continue;
            $provider=$providers[$row['provider']]??null;$last=null;
            if($provider){
                $record=$this->db->one('SELECT payload FROM records WHERE company_id=? AND kind=?',[$company,'sync_'.$provider]);
                $summary=json_decode($record['payload']??'{}',true);
                $stamp=is_array($summary)?($summary['lastSuccessAt']??$summary['watermark']??null):null;
                if(is_string($stamp)&&($when=strtotime($stamp)))$last=gmdate('c',$when);
            }
            [$reason,$action]=$this->transferReason($row);
            $next=(int)$row['next_run'];
            $details[]=['company'=>$row['company'],'job'=>$row['provider'],'attempts'=>(int)$row['attempts'],
                'reason'=>$reason,'action'=>$action,'lastSuccessAt'=>$last,'nextRunAt'=>$next>0?gmdate('c',$next):null];
        }
        return [$count,$failed,$late,$details];
    }

    private function transferReason(array $job):array
    {
        // Kuyrukta bulunabilen serbest hata metni doğrudan arayüze gönderilmez.
        return match(true){
            SyncQueue::authorizationDenied($job['error'])=>[
                'Pazaryeri API erişimini reddetti. Kayıt, hangi yetkinin reddedildiğini belirtmiyor.',
                'Bağlantı kontrolünde bu mağazayı ve pazaryerini seçin. Mevcut entegratör erişimini satıcı paneli veya sağlayıcı desteği üzerinden doğrulayın.',
            ],
            $job['error']==='Pazaryeri bağlantısı henüz yapılandırılmadı.'=>[
                'Aktarım görevi için çalışan bir pazaryeri bağlantısı bulunamadı.',
                'Seçili mağazanın bu pazaryerini kullanıp kullanmadığını ve bağlantı durumunu doğrulayın.',
            ],
            $job['error']===PazaramaFinanceFailure::MESSAGE=>[
                'Pazarama finans verisi doğrulanamadı. Son doğrulanmış kayıtlar korunuyor.',
                'Pazarama finans kontrolünü inceleyin ve ilgili dönemi satıcı paneliyle karşılaştırın.',
            ],
            $job['state']==='running'=>[
                'İşin çalışma süresi dolduğu halde bitiş kaydı alınmadı.',
                'Aktarım çalışanının zamanlanmış çalışmasını ve son tamamlanan işi kontrol edin.',
            ],
            $job['state']==='pending'=>[
                'Sıradaki görev planlanan zamandan en az 30 dakika sonra hâlâ başlamadı.',
                'Aktarım çalışanının son çalışmasını ve kuyrukta birikme olup olmadığını inceleyin.',
            ],
            default=>[
                'Aktarım tamamlanamadı. Kuyruk kaydında kesin neden belirtilmiyor.',
                'Bağlantı kontrolünde mağaza ve pazaryeri kartını açın. Son aktarım sonucunu ve sağlayıcının durumunu karşılaştırın.',
            ],
        };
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

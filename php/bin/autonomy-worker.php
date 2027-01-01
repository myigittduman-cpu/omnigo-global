<?php
declare(strict_types=1);
use Omnigo\{AutonomyHealth,Database,IdefixActivation,IdefixStockReconcile};

if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
umask(0077);
ini_set('display_errors','0');
$root=dirname(__DIR__);
$storage=$root.'/storage';
$dir=$storage.'/autonomy';
try{
    if(is_link($dir)||(!is_dir($dir)&&!mkdir($dir,0700)&&!is_dir($dir)))throw new RuntimeException();
    $lock=fopen($dir.'/run.lock','c');
    if(!$lock||!flock($lock,LOCK_EX|LOCK_NB))exit(2);
    require $root.'/bootstrap.php';
    $config=require $root.'/config.php';
    if(!empty($config['store_review']))exit(3);
    $db=new Database($config['database']);
    $activation=new IdefixActivation($db,$storage.'/backup.key');
    if(isset($argv[1])){
        if($argv[1]!=='provision'||stream_isatty(STDIN))exit(4);
        $input=json_decode(stream_get_contents(STDIN,16385),true,10,JSON_THROW_ON_ERROR);
        $activation->provision($input);
        exit;
    }
    $read=static function(string $path):array{
        if(!is_file($path))return [];
        $raw=file_get_contents($path,false,null,0,2097153);
        if($raw===false||strlen($raw)>2097152)throw new RuntimeException();
        return json_decode($raw,true,32,JSON_THROW_ON_ERROR);
    };
    $file=$dir.'/latest.json';
    if(is_file($file)&&filemtime($file)>time()-275)exit;
    $previous=$read($file);
    try{$snapshot=$read($storage.'/marketplace-audit/latest.json');}catch(Throwable){$snapshot=[];}
    $now=time();
    $report=AutonomyHealth::inspect($snapshot,$previous?:['stores'=>array_fill_keys(IdefixActivation::STORES,[])],$now);
    $report['checkedAt']=gmdate('c',$now);
    try{$mail=$read($storage.'/idefix-access-watch.json');}catch(Throwable){$mail=[];}
    $report['mail']=strtotime($mail['checkedAt']??'')<$now-5400?'error':($mail['state']??'error');
    try{$report['stage']=$activation->stage()['state'];}
    catch(Throwable $error){$report['stage']='test_error';error_log('Idefix stage: '.get_class($error));}
    $stageMessage=match($report['stage']){
        'credentials_required'=>'954 test hesabının API bilgileri ve test ürünü bekleniyor.',
        'failed','test_error'=>'Test bağlantısını ve test sonucunu kontrol edin.',
        'submitting'=>'Test gönderiminin sonucu belirsiz. Tekrar gönderilmedi.',
        'polling','readback'=>'Test stok sonucu bekleniyor.',
        default=>'Test sonucu bekleniyor.',
    };
    $notify=static function(int $id,string $kind,string $message)use($db,$previous,&$report,$now):void{
        if($kind==='stock' && Omnigo\StockNotificationScope::muted($db,$id))return;
        $old=$previous['notices'][$id][$kind]??null;
        if($message===''){
            if(!$old||empty($old['open']))return;
            $body='Aktarım denetimi yeniden sağlıklı.';
        }else $body=$message;
        $hash=hash('sha256',$body);
        if(($old['hash']??null)===$hash){$report['notices'][$id][$kind]=$old;return;}
        $payload=json_encode(['audience'=>'admin','events'=>['automation_status'],'message'=>$body],JSON_THROW_ON_ERROR);
        $key=hash('sha256','autonomy:'.$id.':'.$kind.':'.$hash.':'.($previous['checkedAt']??'start'));
        if(!$db->one('SELECT id FROM order_notifications WHERE company_id=? AND order_key=?',[$id,$key])){
            $db->run("INSERT INTO order_notifications(company_id,provider,order_key,event_type,payload,created) VALUES(?,?,?,'operation',?,?)",
                [$id,match($kind){'health'=>'omnigo','firstPayout'=>'pazarama',default=>'idefix'},$key,$payload,gmdate('c',$now)]);
        }
        $report['notices'][$id][$kind]=['hash'=>$hash,'open'=>$message!==''];
    };
    foreach($report['stores'] as $id=>$store){
        try{
            if(!$db->one('SELECT id FROM companies WHERE id=?',[$id]))continue;
            if(in_array($id,[2,4],true)){
                $prior=$previous['stores'][$id]['firstPayout']??[];
                try{
                    $proof=($prior['state']??null)==='verified'?$prior:(new Omnigo\PazaramaFirstPayout($db))->inspect($id,$now);
                    if(($proof['state']??null)==='scanning'){
                        $proof['since']=$prior['since']??$now;
                    }
                    $report['stores'][$id]['firstPayout']=$proof;
                    if($proof['state']==='verified'){
                        $notify($id,'firstPayout','Pazarama · İlk tahmini hakedişin tarih ve tutarı Hakedişlerim takviminde doğrulandı.');
                    }elseif(in_array($proof['state'],['review','stale','disconnected'],true)
                        || ($proof['state']==='scanning' && $now-$proof['since']>=3600)){
                        $notify($id,'firstPayout','Pazarama · İlk hakediş aktarımı doğrulanamadı. Bağlantıyı ve takvimi inceleyin.');
                    }elseif(isset($previous['notices'][$id]['firstPayout'])){
                        $report['notices'][$id]['firstPayout']=$previous['notices'][$id]['firstPayout'];
                    }
                }catch(Throwable $error){
                    error_log('Pazarama first payout: '.get_class($error));
                    $report['stores'][$id]['firstPayout']=$prior+['state'=>'error'];
                    if(isset($previous['notices'][$id]['firstPayout']))$report['notices'][$id]['firstPayout']=$previous['notices'][$id]['firstPayout'];
                }
            }
            $muteStock=Omnigo\StockNotificationScope::muted($db,$id);
            $old=$previous['notices'][$id]['health']??[];
            if(!empty($old['open'])&&!isset($old['active'])){
                $old['legacy']=$previous['stores'][$id]['issues']??[];
            }
            [$message,$state]=AutonomyHealth::notification($store,$old,$snapshot['stores'][$id]??[],
                ($snapshot['complete']??false)===true,$report['capturedAt'],$muteStock);
            if($message!==null)$notify($id,'health',$message);
            if($state)$report['notices'][$id]['health']=$state+['hash'=>$report['notices'][$id]['health']['hash']??$old['hash']??null];
            if(!in_array($id,IdefixActivation::STORES,true)||!isset($snapshot['stores'][$id]['channels']['idefix'])){
                if(!$muteStock&&isset($previous['notices'][$id]['stock']))$report['notices'][$id]['stock']=$previous['notices'][$id]['stock'];
                continue;
            }
            $state=$activation->activate($id);
            $result=['state'=>$state];
            if($state==='ready'){
                $result=($snapshot['complete']??false)===true&&$report['capturedAt']>=$now-1200
                    ? IdefixStockReconcile::run($db,$id):['state'=>'snapshot_required'];
            }
            $report['stores'][$id]['idefix']=$result;
            $message=match($result['state']){
                'parasut_ready'=>'İdefix stok izni yalnız Paraşüt Ana Depo için doğrulandı. İlan gönderimleri ayrıca kontrol edilir.',
                'ownership_hold','disabled'=>'Mevcut stok yönetimi korunuyor. İkinci gönderici açılmadı.',
                'stage_pending'=>$stageMessage,
                'approval_required'=>'Test tamamlandı. Mağazanın yazılı stok yetkisi bekleniyor.',
                'pending'=>'Stok gönderimi ve geri okuma sürüyor.',
                'aligned'=>'Açık ilanlarda stoklar eşit. Yeni gönderim ve geri okuma doğrulanmadı.',
                'verified'=>'Stok gönderimi ve geri okuması doğrulanan ilan sayısı '.(int)$result['verified'].'. Stokları eşleşen toplam ilan sayısı '.(int)$result['aligned'].'.',
                'review'=>'Stok farkı veya ilan eşleştirmesi inceleme bekliyor.',
                default=>'Bağlantı, yetki veya aktarım verisi doğrulanamadı.',
            };
            if($report['mail']==='review'&&in_array($state,['stage_pending','approval_required'],true))$message.=' İdefix yazışmasını inceleyin.';
            if($report['mail']==='error')$message.=' Posta takibini kontrol edin.';
            $notify($id,'stock','İdefix · '.$message);
        }catch(Throwable $error){
            error_log('Automation store '.$id.': '.get_class($error));
            $report['stores'][$id]['error']=true;
            try{$notify($id,'stock','İdefix · Otomatik kontrol tamamlanamadı.');}catch(Throwable){}
        }
    }
    $json=json_encode($report,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
    if(file_put_contents($file.'.tmp',$json,LOCK_EX)!==strlen($json)||!rename($file.'.tmp',$file))throw new RuntimeException();
    try{(new \Omnigo\VizyonaWebSync($db,$storage))->run();}
    catch(Throwable){error_log('Vizyona web sync unavailable');}
}catch(Throwable $error){
    error_log('Automation: '.get_class($error).' line '.$error->getLine());
    exit(1);
}

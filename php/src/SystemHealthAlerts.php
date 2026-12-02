<?php
declare(strict_types=1);
namespace Omnigo;

/** Aynı arıza için bir uyarı; gönderilmiş uyarı düzeldiğinde bir toparlanma iletisi. */
final class SystemHealthAlerts
{
    public const CHECKS=['backup','restore','transfers','commands','disk','monitor'];
    public function __construct(private Database $db,private MailQueue $mail,private string $storage){}
    public function scan(array $report,?int $now=null):void
    {
        $now??=time();$lock=fopen($this->storage.'/system-health-alerts.lock','c');if(!$lock)throw new \RuntimeException('Bakım bildirimi kilidi açılamadı.');
        try{
            if(!flock($lock,LOCK_EX|LOCK_NB))return;
            $file=$this->storage.'/system-health-alerts.json';$state=is_file($file)?json_decode(file_get_contents($file),true,16,JSON_THROW_ON_ERROR):[];
            $queued=[];foreach($report['checks'] as $check){
                $id=$check['id'];if(!in_array($id,self::CHECKS,true))continue;
                if($check['state']==='error'){
                    if(empty($state[$id]['open']))$state[$id]=['open'=>true,'incident'=>bin2hex(random_bytes(16)),'detectedAt'=>gmdate('c',$now)];
                    $queued[]=[$id,$check,$state[$id],'error',$now];
                }elseif($check['state']==='healthy'&&!empty($state[$id]['open'])){
                    $state[$id]['open']=false;$state[$id]['recoveredAt']=gmdate('c',$now);
                }
                if(!empty($state[$id]['recoveredAt'])&&empty($state[$id]['open'])&&($this->db->one('SELECT state FROM mail_outbox WHERE id=?',[self::id($id,$state[$id]['incident'],'error')])['state']??null)==='sent')$queued[]=[$id,$check,$state[$id],'recovered',$now];
            }
            $temporary=$file.'.tmp';if(file_put_contents($temporary,json_encode($state,JSON_THROW_ON_ERROR),LOCK_EX)===false||!rename($temporary,$file))throw new \RuntimeException('Bakım uyarısı kaydedilemedi.');chmod($file,0600);
            foreach($queued as $args)$this->enqueue(...$args);
        }finally{fclose($lock);}
    }
    public static function id(string $check,string $incident,string $mode):string{return 'health-'.substr(hash('sha256',$check.':'.$incident.':'.$mode),0,56);}
    private function enqueue(string $id,array $check,array $incident,string $mode,int $now):void
    {
        if(!$this->mail->ready())return;
        $admin=$this->db->one("SELECT u.id FROM users u LEFT JOIN account_controls c ON c.user_id=u.id WHERE u.role='admin' AND COALESCE(c.active,1)=1 ORDER BY u.id LIMIT 1");if(!$admin)return;
        $payload=['type'=>'system-health','to'=>'admin@omnigoglobal.com','check'=>$id,'label'=>$check['label'],'message'=>$mode==='recovered'?'Kontrol yeniden sağlıklı duruma döndü.':$check['message'],'mode'=>$mode,'incident'=>$incident['incident'],'detectedAt'=>$incident['detectedAt'],'observedAt'=>gmdate('c',$now)];
        if(!self::permitted($payload))throw new \RuntimeException('Bakım bildirimi doğrulanamadı.');
        $insert=$this->db->mysql()?'INSERT IGNORE':'INSERT OR IGNORE';
        $this->db->run("$insert INTO mail_outbox(id,user_id,payload,state,next_run,created) VALUES(?,?,?,'pending',?,?)",[self::id($id,$incident['incident'],$mode),(int)$admin['id'],$this->mail->encrypt($payload),$now,gmdate('c',$now)]);
    }
    public static function permitted(array $p):bool
    {
        return ($p['type']??'')==='system-health'&&($p['to']??'')==='admin@omnigoglobal.com'&&in_array($p['check']??null,self::CHECKS,true)&&in_array($p['mode']??null,['error','recovered'],true)
            &&is_string($p['incident']??null)&&preg_match('/^[a-f0-9]{32}$/D',$p['incident'])===1
            &&is_string($p['label']??null)&&mb_strlen($p['label'])<=100&&is_string($p['message']??null)&&mb_strlen($p['message'])<=1000
            &&(bool)strtotime($p['detectedAt']??'')&&(bool)strtotime($p['observedAt']??'');
    }
    public static function current(array $p,string $storage):bool
    {
        if(!self::permitted($p))return false;$file=$storage.'/system-health-alerts.json';if(!is_file($file))return false;
        $state=json_decode(file_get_contents($file),true,16,JSON_THROW_ON_ERROR)[$p['check']]??[];
        return ($state['incident']??null)===$p['incident']&&($p['mode']==='error'?!empty($state['open']):empty($state['open'])&&!empty($state['recoveredAt']));
    }
    public static function message(array $p):array
    {
        if(!self::permitted($p))throw new \InvalidArgumentException('Bakım iletisi geçersiz.');
        $state=$p['mode']==='recovered'?'düzeldi':'müdahale gerekiyor';
        return ['subject'=>'Omnigo bakım — '.$p['label'].' · '.$state,'body'=>$p['label']."\n\n".$p['message']."\n\nYönetici Portalı → Ayarlar → Bakım ve Sistem Sağlığı:\nhttps://yonetim.omnigoglobal.com/\n\nBu ileti stok ve fiyat değiştirmez; müşteri bilgisi veya erişim anahtarı içermez.\n\nOmnigo Global"];
    }
}

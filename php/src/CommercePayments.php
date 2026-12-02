<?php
declare(strict_types=1);
namespace Omnigo;

final class CommercePayments
{
    private CommerceQueue $queue;
    public function __construct(private Database $db,private DeliveryCipher $cipher){$this->queue=new CommerceQueue($db,$cipher);}
    private function payment(string $provider,string $job):array
    {
        if(!preg_match('/^[a-f0-9]{32}$/D',$job))Http::fail(404,'Ödeme işlemi bulunamadı.');
        return $this->db->one("SELECT * FROM commerce_jobs WHERE job_key=? AND provider=? AND operation='checkout'",[$job,$provider])??Http::fail(404,'Ödeme işlemi bulunamadı.');
    }
    public function paytr(array $post):void
    {
        $oid=$post['merchant_oid']??'';if(!is_string($oid)||!preg_match('/^OG([a-f0-9]{32})$/D',$oid,$m))Http::fail(400,'Ödeme bildirimi geçersiz.');
        $r=$this->payment('paytr',$m[1]);$p=$this->queue->payload($r);if(!isset($p['configuration']))Http::fail(409,'Ödeme isteği henüz gönderilmedi.');
        $status=PaytrGateway::verify($p['configuration'],$post,$oid,$p['amountCents']);$this->settle($m[1],$status,true);
    }
    public function iyzico(string $job,array $post):array
    {
        $r=$this->payment('iyzico',$job);$token=$post['token']??'';$result=$this->queue->result($r);
        if(!is_string($token)||!is_string($result['token']??null)||!hash_equals($result['token'],$token))Http::fail(403,'iyzico dönüş anahtarı eşleşmiyor.');
        $p=$this->queue->payload($r);return $this->queue->enqueue((int)$r['company_id'],'iyzico','retrieve',hash('sha256','retrieve:'.$job.':'.$token),['paymentJob'=>$job,'token'=>$token,'amountCents'=>$p['amountCents'],'configuration'=>$p['configuration']]);
    }
    public function settle(string $job,string $status,bool $signedPaytr=false):void
    {
        if(!in_array($status,['test_paid','failed'],true))Http::fail(409,'Ödeme sonucu geçersiz.');
        $run=function()use($job,$status,$signedPaytr){
            $r=$this->db->one('SELECT * FROM commerce_jobs WHERE job_key=?'.$this->db->lock(),[$job]);if(!$r||$r['operation']!=='checkout'||($r['state']!=='completed'&&!($signedPaytr&&$r['provider']==='paytr'&&in_array($r['state'],['running','retry','failed'],true))))Http::fail(409,'Ödeme sonucu henüz işlenemiyor.');
            $result=$this->queue->result($r);$current=$result['paymentStatus']??'awaiting';
            if($current===$status)return;if($current!=='awaiting')Http::fail(409,'Çelişkili ödeme bildirimi; yönetici kontrolü gerekiyor.');
            $result['paymentStatus']=$status;$result['testMode']=true;
            $this->db->run("UPDATE commerce_jobs SET state='completed',result=?,error=NULL,lease_token=NULL,lease_until=0,updated=? WHERE job_key=?",[$this->cipher->seal((int)$r['company_id'],'commerce-result:'.$job,$result),time(),$job]);
        };
        if($this->db->pdo->inTransaction())$run();else TransactionRetry::run($this->db,$run);
    }
}

<?php
declare(strict_types=1);
namespace Omnigo;

/** Şifreli iş kuyruğu; sağlayıcı/mağaza başına tek iş, süreli kilit ve sınırlı geri bekleme. */
final class CommerceQueue
{
    private const OPERATIONS=['paytr'=>['checkout'],'iyzico'=>['checkout','retrieve'],'parasut'=>['oauth','invoice','inventory_read','stock_preview']];
    public function __construct(private Database $db,private DeliveryCipher $cipher,private ?\Closure $clock=null){}
    private function now():int{return $this->clock?($this->clock)():time();}
    public function enqueue(int $company,string $provider,string $operation,string $requestKey,array $payload):array
    {
        CommerceConnections::provider($provider);
        if(!in_array($operation,self::OPERATIONS[$provider],true)||!preg_match('/^[a-f0-9]{64}$/D',$requestKey))Http::fail(400,'Aktarım isteğini kontrol edin.');
        $run=function()use($company,$provider,$operation,$requestKey,$payload){
            $connection=$this->db->one('SELECT version FROM commerce_connections WHERE company_id=? AND provider=?'.$this->db->lock(),[$company,$provider]);if(!$connection)Http::fail(409,'Önce test bağlantısını kaydedin.');
            $hash=hash('sha256',CommerceTransport::json($payload));
            $old=$this->db->one('SELECT * FROM commerce_jobs WHERE company_id=? AND provider=? AND operation=? AND request_key=?',[$company,$provider,$operation,$requestKey]);
            if($old){if(!hash_equals($old['request_hash'],$hash))Http::fail(409,'Aynı işlem kimliği farklı içerikle kullanılamaz.');return $this->summary($old);}
            $key=bin2hex(random_bytes(16));$now=$this->now();
            $this->db->run('INSERT INTO commerce_jobs(job_key,company_id,provider,operation,request_key,request_hash,connection_version,payload,state,next_run,created,updated) VALUES(?,?,?,?,?,?,?,?,?,?,?,?)',[$key,$company,$provider,$operation,$requestKey,$hash,$connection['version'],$this->cipher->seal($company,'commerce-job:'.$key,$payload),'pending',$now,$now,$now]);
            return $this->read($company,$key);
        };
        return $this->db->pdo->inTransaction()?$run():TransactionRetry::run($this->db,$run);
    }
    public function internal(int $company,string $key):array
    {
        if(!preg_match('/^[a-f0-9]{32}$/D',$key))Http::fail(404,'Aktarım bulunamadı.');
        return $this->db->one('SELECT * FROM commerce_jobs WHERE company_id=? AND job_key=?',[$company,$key])??Http::fail(404,'Aktarım bulunamadı.');
    }
    public function payload(array $row):array{return $this->cipher->open((int)$row['company_id'],'commerce-job:'.$row['job_key'],$row['payload']);}
    public function result(array $row):array{return $row['result']?$this->cipher->open((int)$row['company_id'],'commerce-result:'.$row['job_key'],$row['result']):[];}
    public function read(int $company,string $key):array{return $this->summary($this->internal($company,$key));}
    private function summary(array $row):array
    {
        $result=$this->result($row);unset($result['token']);
        return ['key'=>$row['job_key'],'provider'=>$row['provider'],'operation'=>$row['operation'],'state'=>$row['state'],'attempts'=>(int)$row['attempts'],'nextRun'=>(int)$row['next_run'],'error'=>$row['error'],'result'=>$result];
    }
    public function claim():?array
    {
        return TransactionRetry::run($this->db,function(){
            $now=$this->now();$candidates=$this->db->all("SELECT j.job_key,j.company_id,j.provider FROM commerce_jobs j WHERE ((j.state IN ('pending','retry') AND j.next_run<=?) OR (j.state='running' AND j.lease_until<?)) AND NOT EXISTS (SELECT 1 FROM commerce_jobs busy WHERE busy.company_id=j.company_id AND busy.provider=j.provider AND busy.state='running' AND busy.lease_until>=?) ORDER BY j.created,j.job_key LIMIT 30",[$now,$now,$now]);
            foreach($candidates as $c){
                $this->db->one('SELECT version FROM commerce_connections WHERE company_id=? AND provider=?'.$this->db->lock(),[$c['company_id'],$c['provider']]);
                if($this->db->one("SELECT job_key FROM commerce_jobs WHERE company_id=? AND provider=? AND state='running' AND lease_until>=?",[$c['company_id'],$c['provider'],$now]))continue;
                $r=$this->db->one('SELECT * FROM commerce_jobs WHERE job_key=?'.$this->db->lock(),[$c['job_key']]);if(!$r||!in_array($r['state'],['pending','retry','running'],true)||($r['state']==='running'?$r['lease_until']>=$now:$r['next_run']>$now))continue;
                if((int)$r['attempts']>=4){$this->db->run("UPDATE commerce_jobs SET state='held',lease_token=NULL,lease_until=0,error=?,updated=? WHERE job_key=?",['Deneme sınırına ulaşıldı; sağlayıcı kaydı kontrol edilmeli.',$now,$r['job_key']]);continue;}
                $lease=bin2hex(random_bytes(16));$this->db->run("UPDATE commerce_jobs SET state='running',attempts=attempts+1,lease_token=?,lease_until=?,updated=? WHERE job_key=?",[$lease,$now+120,$now,$r['job_key']]);
                return [...$r,'state'=>'running','attempts'=>(int)$r['attempts']+1,'lease_token'=>$lease,'lease_until'=>$now+120];
            }return null;
        });
    }
    public function complete(array $row,array $result):bool
    {
        return $this->db->run("UPDATE commerce_jobs SET state='completed',result=?,error=NULL,lease_token=NULL,lease_until=0,updated=? WHERE job_key=? AND state='running' AND lease_token=? AND lease_until>=?",[$this->cipher->seal((int)$row['company_id'],'commerce-result:'.$row['job_key'],$result),$this->now(),$row['job_key'],$row['lease_token'],$this->now()])->rowCount()===1;
    }
    public function requireLease(array $row):void
    {
        $job=$this->db->one('SELECT state,lease_token,lease_until FROM commerce_jobs WHERE job_key=?'.$this->db->lock(),[$row['job_key']]);
        if(!$job||$job['state']!=='running'||$job['lease_token']!==$row['lease_token']||$job['lease_until']<$this->now())throw new CommerceFailure('Aktarım kilidi sona erdi; sonuç yeniden kontrol edilecek.',true,30);
    }
    public function fail(array $row,\Throwable $error):void
    {
        $retry=$error instanceof CommerceFailure&&$error->retry&&(int)$row['attempts']<4;
        $message=$error instanceof CommerceFailure||$error instanceof HttpError?$error->getMessage():'Aktarım tamamlanamadı; yönetici kontrolü gerekiyor.';
        $delay=max($error instanceof CommerceFailure?$error->retryAfter:0,min(1800,30*(1<<min(6,(int)$row['attempts']-1))));
        $this->db->run("UPDATE commerce_jobs SET state=?,error=?,next_run=?,lease_token=NULL,lease_until=0,updated=? WHERE job_key=? AND state='running' AND lease_token=? AND lease_until>=?",[$retry?'retry':'failed',$message,$this->now()+$delay,$this->now(),$row['job_key'],$row['lease_token'],$this->now()]);
    }
}

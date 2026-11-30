<?php
declare(strict_types=1);
namespace Omnigo;

/** Explicit administrator sends only. A crashed or ambiguous POST is followed by GET, never a blind resend. */
final class PttavmInvoiceQueue
{
    public const TABLE='pttavm_invoice_jobs';
    public static function restoredRow(array $row):array
    {
        if(in_array($row['state'],['queued','checking','accepted'],true))$row=[...$row,'state'=>'uncertain','error'=>'Yedekten gelen fatura işlemi yeniden gönderilmedi. PttAVM kaydını kontrol edin.'];
        return [...$row,'lease_until'=>0,'lease_token'=>null];
    }
    public function __construct(private Database $db,private IntegrationVault $vault,private DeliveryCipher $cipher,private string $folder,private PttavmInvoiceGateway $gateway=new PttavmInvoiceGateway()){}
    public static function install(Database $db):void
    {
        $db->run("CREATE TABLE IF NOT EXISTS pttavm_invoice_jobs (id VARCHAR(48) PRIMARY KEY,company_id INT NOT NULL,shipment_id INT NOT NULL,actor_id INT NOT NULL,document_hash VARCHAR(64) NOT NULL,connection_version INT NOT NULL,order_number VARCHAR(180) NOT NULL,line_id VARCHAR(20) NOT NULL,state VARCHAR(20) NOT NULL,attempts INT NOT NULL DEFAULT 0,next_run BIGINT NOT NULL,lease_until BIGINT NOT NULL DEFAULT 0,lease_token VARCHAR(48) NULL,error VARCHAR(250) NULL,created VARCHAR(35) NOT NULL,UNIQUE(company_id,shipment_id,document_hash))".($db->mysql()?' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4':''));
    }
    private function row(int $company,int $id,?array $selection):array
    {
        $row=$this->db->one('SELECT * FROM shipment_entries WHERE company_id=? AND id=? AND removed_at IS NULL',[$company,$id]);
        if(!$row)Http::fail(404,'Sevkiyat kaydı bulunamadı.');
        if($selection!==null){
            [$scope,$params]=CustomerCities::scope($this->db,$company,ShipmentRepository::scope($company,$selection));
            if(!$this->db->one('SELECT id FROM shipment_entries WHERE id=? AND '.$scope,[$id,...$params]))Http::fail(404,'Sevkiyat kaydı bulunamadı.');
        }
        if($row['provider']!=='PTT AVM'||empty($row['source_key']))Http::fail(409,'PttAVM siparişiyle eşleşmiş bir fatura seçin.');
        $payload=$this->cipher->open($company,'shipment:'.$id,$row['payload']);$order=$payload['orderNumber']??'';
        $source=$this->db->one("SELECT payload FROM recent_orders WHERE company_id=? AND provider='pttavm' AND external_id=?",[$company,$order]);
        $canonical=json_decode($source['payload']??'{}',true);$lines=[];
        foreach($canonical['products']??[] as $line){$key=hash('sha256','PTT AVM:'.hash('sha256',json_encode([$order,(string)$line['lineId']],JSON_THROW_ON_ERROR)));if(hash_equals($row['source_key'],$key))$lines[]=$line;}
        if(count($lines)!==1||!preg_match('/^[1-9][0-9]{0,17}$/D',(string)$lines[0]['lineId']))Http::fail(409,'Faturanın PttAVM sipariş satırı doğrulanamadı.');
        $doc=$payload['documents']['invoice']??null;if(!$doc)Http::fail(409,'Önce fatura belgesini yükleyin.');
        return [$row,$payload,$order,(string)$lines[0]['lineId'],$doc];
    }
    public function status(array $actor,int $company,int $id,array $selection):array
    {
        Security::admin($actor);ShipmentAccess::company($actor,$company);
        [$row,$payload,$order,$line,$doc]=$this->row($company,$id,$selection);
        $job=$this->db->one('SELECT id,state,error FROM pttavm_invoice_jobs WHERE company_id=? AND shipment_id=? AND document_hash=?',[$company,$id,$doc['hash']]);
        $config=$this->vault->get($company,'pttavm');
        return ['enabled'=>!empty($config['enabled']),'state'=>$job['state']??'not_sent','error'=>$job['error']??null];
    }
    public function enqueue(array $actor,int $company,int $id,array $selection):array
    {
        Security::admin($actor);ShipmentAccess::company($actor,$company);
        return $this->db->transaction(function()use($actor,$company,$id,$selection){
            $this->db->one('SELECT id FROM companies WHERE id=?'.$this->db->lock(),[$company]);
            [$row,$payload,$order,$line,$doc]=$this->row($company,$id,$selection);
            if(empty($this->vault->get($company,'pttavm')['enabled']))Http::fail(409,'PttAVM bağlantısı kapalı.');
            $connection=$this->db->one("SELECT version FROM records WHERE company_id=? AND kind='integration_pttavm'",[$company]);$key=bin2hex(random_bytes(24));
            if($old=$this->db->one('SELECT id,state FROM pttavm_invoice_jobs WHERE company_id=? AND shipment_id=? AND document_hash=?',[$company,$id,$doc['hash']])){
                if(in_array($old['state'],['failed','uncertain'],true)){
                    $old['state']=$old['state']==='failed'?'queued':'checking';
                    $this->db->run('UPDATE pttavm_invoice_jobs SET state=?,actor_id=?,connection_version=?,attempts=0,error=NULL,next_run=?,lease_until=0,lease_token=NULL WHERE id=? AND company_id=?',[$old['state'],$actor['id'],$connection['version'],time(),$old['id'],$company]);
                }
                return $old;
            }
            $this->db->run("INSERT INTO pttavm_invoice_jobs(id,company_id,shipment_id,actor_id,document_hash,connection_version,order_number,line_id,state,next_run,created) VALUES(?,?,?,?,?,?,?,?,'queued',?,?)",[$key,$company,$id,$actor['id'],$doc['hash'],$connection['version'],$order,$line,time(),gmdate('c')]);
            $this->db->run('INSERT INTO audit(user_id,company_id,action,record_id,after_value,created) VALUES(?,?,?,?,?,?)',[$actor['id'],$company,'PttAVM fatura gönderimi sıraya alındı',$id,json_encode(['requestId'=>$key,'lineId'=>$line],JSON_THROW_ON_ERROR),gmdate('c')]);
            return ['id'=>$key,'state'=>'queued'];
        });
    }
    public function runOne(int $deadline):bool
    {
        $job=$this->db->transaction(function(){
            $row=$this->db->one("SELECT * FROM pttavm_invoice_jobs WHERE state IN ('queued','checking','accepted') AND next_run<=? AND lease_until<=? ORDER BY created,id LIMIT 1".$this->db->lock(),[time(),time()]);if(!$row)return null;
            $row['lease_token']=bin2hex(random_bytes(24));$this->db->run('UPDATE pttavm_invoice_jobs SET lease_until=?,lease_token=? WHERE id=?',[time()+90,$row['lease_token'],$row['id']]);return $row;
        });if(!$job)return false;
        $state=$job['state'];$posted=false;$company=(int)$job['company_id'];$gate=new ProviderRequestGate($this->db);$token=null;
        try{
            $actor=$this->db->one('SELECT id,role,company_id FROM users WHERE id=?',[$job['actor_id']]);
            if(!$actor||$actor['role']!=='admin'||!(new Security($this->db,[]))->active((int)$actor['id']))throw new \DomainException('İşlemi başlatan yönetici artık yetkili değil.');
            [$row,,$order,$line,$doc]=$this->row($company,(int)$job['shipment_id'],null);
            $connection=$this->db->one("SELECT version FROM records WHERE company_id=? AND kind='integration_pttavm'",[$company]);
            if((int)($connection['version']??0)!==(int)$job['connection_version']||!hash_equals($doc['hash'],$job['document_hash'])||$order!==$job['order_number']||$line!==$job['line_id'])throw new \DomainException('Belge, sipariş veya bağlantı değişti. Yeni gönderim yapılmadı.');
            $config=$this->vault->get($company,'pttavm');if(empty($config['enabled']))throw new \DomainException('PttAVM bağlantısı kapalı.');
            $token=$gate->acquire($company,'pttavm',$deadline);
            $present=$this->gateway->read($config,$order,$line,$deadline);
            if($present){$this->finish($job,$state==='accepted'?'succeeded':'present');return true;}
            if($state==='queued'){
                $document=(new ShipmentDocuments($this->db,$this->cipher,$this->folder))->load($actor,$company,(int)$job['shipment_id'],'invoice',['all','PTT AVM',$row['month']]);
                $pdf=PttavmInvoicePdf::convert($document);
                if($this->vault->get($company,'pttavm')!==$config)throw new \DomainException('PttAVM bağlantısı değişti; fatura gönderilmedi.');
                $fresh=$this->row($company,(int)$job['shipment_id'],null);
                if(!hash_equals($fresh[4]['hash'],$job['document_hash']))throw new \DomainException('Fatura belgesi değişti; gönderilmedi.');
                $this->finish($job,'checking',null,time()+30,false);$state='checking';$posted=true;
                $this->gateway->send($config,$order,$line,$pdf,$deadline);
                $this->finish($job,'accepted',null,time()+20);return true;
            }
            if((int)$job['attempts']>=5){$this->finish($job,'uncertain','PttAVM fatura durumu doğrulanamadı. Tekrar gönderilmedi.');return true;}
            $this->finish($job,$state,'PttAVM fatura kaydı bekleniyor.',time()+60*(2**min(3,(int)$job['attempts'])));
        }catch(ProviderRequestDeferred $e){$this->finish($job,$state,null,$e->retryAt);}
        catch(SyncFailure $e){
            $retry=in_array($e->httpStatus,[408,429],true)||$e->httpStatus>=500;
            if($posted&&in_array($e->httpStatus,[400,401,403,404,413,415,422,429],true))$state='queued';
            $next=$retry&&(int)$job['attempts']<5?time()+max($e->retryAfter,30*2**min(4,(int)$job['attempts'])):0;
            $this->finish($job,$next?$state:($state==='queued'?'failed':'uncertain'),'PttAVM yanıtı doğrulanamadı.',$next);
        }catch(\Throwable $e){$this->finish($job,$state==='queued'?'failed':'uncertain',$e instanceof \DomainException?$e->getMessage():'Fatura işlemi tamamlanamadı.');}
        finally{if($token!==null)$gate->release($company,'pttavm',$token);}
        return true;
    }
    private function finish(array $job,string $state,?string $error=null,int $next=0,bool $release=true):void
    {
        $changed=$this->db->run('UPDATE pttavm_invoice_jobs SET state=?,error=?,next_run=?,attempts=attempts+1,lease_until=?,lease_token=? WHERE id=? AND lease_token=?',[$state,$error,$next,$release?0:time()+90,$release?null:$job['lease_token'],$job['id'],$job['lease_token']]);
        if($changed->rowCount()!==1)throw new \DomainException('Fatura görevinin sahipliği değişti.');
    }
}

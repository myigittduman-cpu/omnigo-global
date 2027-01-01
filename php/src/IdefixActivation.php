<?php
declare(strict_types=1);
namespace Omnigo;

/** Local, operator-verified inputs only. Inbox messages never authorize a write. */
final class IdefixActivation
{
    public const STORES=[1,2,4];
    private DeliveryCipher $cipher;
    private IntegrationVault $vault;

    public function __construct(private Database $db,string $key)
    {
        $this->cipher=new DeliveryCipher($key);
        $this->vault=new IntegrationVault($db,$key);
    }

    private function load(int $id,string $key):array
    {
        $row=$this->db->one('SELECT preference_value,version FROM application_preferences WHERE preference_key=?',[$key]);
        return $row?$this->cipher->open($id,$key.':'.$row['version'],$row['preference_value']):[];
    }

    private function save(int $id,string $key,array $value):void
    {
        $persist=function()use($id,$key,$value){
            $row=$this->db->one('SELECT version FROM application_preferences WHERE preference_key=?'.$this->db->lock(),[$key]);
            $version=(int)($row['version']??0)+1;
            $data=$this->cipher->seal($id,$key.':'.$version,$value);
            if($row)$this->db->run('UPDATE application_preferences SET preference_value=?,version=?,updated=? WHERE preference_key=?',[$data,$version,time(),$key]);
            else $this->db->run('INSERT INTO application_preferences(preference_value,version,updated,preference_key) VALUES(?,?,?,?)',[$data,$version,time(),$key]);
            if($this->load($id,$key)!==$value)throw new \RuntimeException('Checkpoint failure');
        };
        if($this->db->pdo->inTransaction())$persist();else $this->db->transaction($persist);
    }

    private function binding(int $id):array
    {
        $rows=$this->db->all("SELECT version FROM records WHERE company_id=? AND kind='integration_idefix'",[$id]);
        $config=$this->vault->get($id,'idefix');
        if(count($rows)!==1||empty($config['enabled'])||empty($config['apiKey'])||empty($config['apiSecret'])
            ||!in_array($config['environment']??'prod',['prod','production'],true))throw new \DomainException();
        return ['companyId'=>$id,'vendorId'=>StockGatewayReceipt::seller($config['vendorId']),
            'connectionVersion'=>(int)$rows[0]['version'],'clientFingerprint'=>hash('sha256',$config['apiKey'])];
    }

    public function provision(array $input):void
    {
        $this->db->transaction(fn()=>$this->apply($input));
    }
    private function apply(array $input):void
    {
        if(($input['action']??'')==='stage'){
            if(($input['environment']??null)!=='stage'||($input['vendorId']??null)!=='954'||empty($input['apiKey'])||empty($input['apiSecret'])
                ||$this->load(0,'idefix-stage-progress'))throw new \DomainException();
            foreach(self::STORES as $store){
                $live=$this->vault->get($store,'idefix');
                if($live&&($input['apiKey']===($live['apiKey']??null)||$input['apiSecret']===($live['apiSecret']??null)))throw new \DomainException();
            }
            StockGatewayReceipt::code($input['barcode']??null);
            StockGatewayReceipt::code($input['sku']??null);
            StockGatewayReceipt::quantity($input['quantity']??null);
            $this->save(0,'idefix-stage-input',array_intersect_key($input,array_flip(['environment','vendorId','apiKey','apiSecret','sku','barcode','quantity'])));
            return;
        }
        $id=$input['companyId']??null;
        if(!in_array($id,self::STORES,true))throw new \DomainException();
        $key='idefix-stock-grant:'.$id;
        if(($input['action']??null)==='revoke'){
            $this->save($id,$key,['revoked'=>true]);
            $this->save($id,'idefix-platform:'.$id,['revoked'=>true]);
            return;
        }
        $binding=$this->binding($id);
        if(($input['action']??null)!=='approve'||($input['approved']??false)!==true||($input['scope']??null)!=='inventory-upload'
            ||($input['integrator']??null)!=='omnigo_dev'||$binding['vendorId']!==($input['vendorId']??null)||$binding['vendorId']==='954'
            ||!in_array($input['writer']??null,['omnigo_only','parallel_approved'],true)
            ||!is_int($input['expiresAt']??null)||$input['expiresAt']<=time()
            ||!preg_match('/^[a-zA-Z0-9._-]{1,100}$/D',$input['reference']??''))throw new \DomainException();
        $source=IdefixStockGrant::source($this->db,$id);
        if(!$source||($source==='parasut_main'&&$input['writer']!=='omnigo_only'))throw new \DomainException();
        $this->save($id,$key,['revoked'=>true]);
        $this->save($id,'idefix-platform:'.$id,$binding+array_intersect_key($input,array_flip(['approved','integrator','scope','writer','expiresAt','reference']))+['stockSource'=>$source,'revision'=>bin2hex(random_bytes(16))]);
    }

    public function stage(?IdefixStockGateway $gateway=null):array
    {
        $config=$this->load(0,'idefix-stage-input');
        if(!$config)return ['state'=>'credentials_required'];
        return IdefixStageAcceptance::run($config,$this->load(0,'idefix-stage-progress'),
            fn(array $next)=>$this->save(0,'idefix-stage-progress',$next),$gateway);
    }

    public function activate(int $id):string
    {
        if(!in_array($id,self::STORES,true))throw new \DomainException();
        $source=IdefixStockGrant::source($this->db,$id);
        if(!$source)return 'ownership_hold';
        $stage=$this->load(0,'idefix-stage-progress');
        if(($stage['state']??'')!=='verified'||!IdefixStageAcceptance::hasQuantityChange($stage))return 'stage_pending';
        $approval=$this->load($id,'idefix-platform:'.$id);
        if(empty($approval['approved'])||$approval['expiresAt']<=time()||($approval['stockSource']??'common')!==$source)return 'approval_required';
        foreach($this->binding($id) as $field=>$value)if($approval[$field]!==$value)return 'connection_changed';
        $key='idefix-stock-grant:'.$id;
        $grant=$approval+['stageVerified'=>true,'stageReceipt'=>$stage['receipt'],'stageBarcode'=>$stage['barcode']];
        if($this->load($id,$key)!==$grant)$this->save($id,$key,$grant);
        if($source==='parasut_main')return IdefixStockGrant::parasutApproved($this->db,$id)?'parasut_ready':'approval_conflict';
        return IdefixStockGrant::approved($this->db,$id)?'ready':'approval_conflict';
    }
}

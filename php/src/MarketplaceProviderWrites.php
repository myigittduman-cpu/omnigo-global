<?php
declare(strict_types=1);
namespace Omnigo;

/** The platform's explicit approval is bound to one unchanged connection, never inferred from GET access. */
final class MarketplaceProviderWrites
{
    public static function idefixApproved(Database $db,int $company):bool
    {
        try{
            return self::readIdefixApproval($db,$company,dirname(__DIR__).'/storage/backup.key');
        }catch(\Throwable $error){
            error_log('Idefix write evidence unavailable: '.get_class($error));
            return false;
        }
    }

    /** An existing decision always wins, including malformed, expired and negative records. */
    private static function readIdefixApproval(Database $db,int $company,string $keyPath):bool
    {
        $decisions=$db->all("SELECT payload FROM records WHERE company_id=? AND kind='idefix_write_access' LIMIT 2",[$company]);
        if($decisions){
            $data=json_decode($decisions[0]['payload'],true);
            if(($data['approved']??null)!==true||($data['stageVerified']??null)!==true)return false;
            if(count($decisions)!==1||self::revoked($data))return false;
            $connections=$db->all("SELECT version FROM records WHERE company_id=? AND kind='integration_idefix' LIMIT 2",[$company]);
            if(count($connections)!==1||(int)$connections[0]['version']<1)return false;
            $connection=$connections[0];
            return is_int($data['connectionVersion']??null)&&$data['connectionVersion']===(int)$connection['version'];
        }
        if((new UpcomingPayoutStore($db))->fiesta()!==$company||!InventoryWorkflow::enabled($db,$company)||
            !IntegrationImportSchema::tableAvailable($db,'application_preferences','preference_value'))return false;
        $key='idefix-write-access:'.$company;
        $saved=$db->one('SELECT preference_value,version FROM application_preferences WHERE preference_key=?',[$key]);
        if(!$saved||(int)$saved['version']<1)return false;
        $envelope=json_decode($saved['preference_value'],true);
        if(!is_array($envelope)||count($envelope)!==3)return false;
        foreach(['cipher','tag','nonce'] as $field)if(!is_string($envelope[$field]??null)||$envelope[$field]==='')return false;
        $data=(new DeliveryCipher($keyPath))->open($company,$key.':'.$saved['version'],$saved['preference_value']);
        $connections=$db->all("SELECT version FROM records WHERE company_id=? AND kind='integration_idefix' LIMIT 2",[$company]);
        if(count($connections)!==1||($version=(int)$connections[0]['version'])<1||($data['connectionVersion']??null)!==$version)return false;
        $config=(new IntegrationVault($db,$keyPath))->get($company,'idefix');
        if(!$config||!self::matchesIdefixEvidence($data,$config,$company))return false;
        $actor=$data['actorId']??null;
        if(!is_int($actor)||$actor<1||!$db->one("SELECT id FROM users WHERE id=? AND role='admin'",[$actor])||
            !(new Security($db,[]))->active($actor))return false;
        // Require the exact same decision and connection after checking the sealed evidence.
        return (bool)$db->one("SELECT 1 FROM application_preferences a JOIN records r ON r.company_id=?
            WHERE a.preference_key=? AND a.version=? AND r.kind='integration_idefix' AND r.version=?
            AND NOT EXISTS(SELECT 1 FROM records WHERE company_id=? AND kind='idefix_write_access')",
            [$company,$key,$saved['version'],$version,$company]);
    }

    private static function revoked(array $data):bool
    {
        foreach(['revoked','revokedAt','cancelled','cancelledAt','denied','deniedAt','rejected','rejectedAt'] as $field)
            if(!empty($data[$field]))return true;
        return (isset($data['status'])&&$data['status']!=='approved')||
            (isset($data['expiresAt'])&&(!is_int($data['expiresAt'])||$data['expiresAt']<=time()));
    }

    /** Fiesta's signed decision identifies the writer separately from the Stage receipt. */
    private static function matchesIdefixEvidence(array $data,array $config,int $company):bool
    {
        if(self::revoked($data)||($data['approved']??null)!==true||($data['stageVerified']??null)!==true||
            ($data['companyId']??null)!==$company||($data['integrator']??null)!=='omnigo_dev'||
            ($data['scope']??null)!=='inventory-upload'||($config['enabled']??null)!==true||
            !in_array($config['environment']??'prod',['prod','production'],true)||
            !is_string($config['apiKey']??null)||$config['apiKey']===''||empty($config['apiSecret'])||
            ($data['clientFingerprint']??null)!==hash('sha256',$config['apiKey'])||
            !is_int($data['verifiedAt']??null)||$data['verifiedAt']<1||$data['verifiedAt']>time())return false;
        $platform=$data['platform']??null;
        $stage=$data['stage']??null;
        if(!is_array($platform)||self::revoked($platform)||
            ($platform['vendorId']??null)!==StockGatewayReceipt::seller($config['vendorId']??null)||
            !is_array($stage)||($stage['environment']??null)!=='stage'||!is_string($stage['receipt']??null))return false;
        if(array_key_exists('writer',$platform)){
            if($platform['writer']!=='omnigo_only'||$platform['vendorId']!=='3168'||
                array_key_exists('parallelApproved',$platform))return false;
        }elseif(($platform['parallelApproved']??null)!==true||!is_string($platform['reference']??null)||
            !preg_match('/^[a-zA-Z0-9._-]{1,100}$/D',$platform['reference']))return false;
        [$id,,$tag]=StockGatewayReceipt::split($stage['receipt']);
        $result=$stage['result']??[];
        $items=$result['items']??null;
        if(($result['batchRequestId']??null)!==$id||($result['status']??null)!=='COMPLETED'||
            !is_array($items)||count($items)!==1||($items[0]['status']??null)!=='completed'||!empty($items[0]['failureReasons']))return false;
        return hash_equals($tag,StockGatewayReceipt::tag(StockGatewayReceipt::seller($stage['vendorId']??null),
            StockGatewayReceipt::code($items[0]['barcode']??null)));
    }

    public static function gate(Database $db,int $company,string $provider,int $minimumWriteInterval=0):\Closure
    {
        return static function(int $deadline,bool $write,callable $send)use($db,$company,$provider,$minimumWriteInterval){
            $gate=new ProviderRequestGate($db);
            try{$token=$gate->acquire($company,$provider,$deadline);}
            catch(ProviderRequestDeferred $error){throw new MarketplaceStockFailure(retryable:true,retryAfter:max(5,$error->retryAt-time()));}
            $cooldown=$write?max($minimumWriteInterval,$provider==='koctas'?60:0):0;
            try{return $send();}
            catch(MarketplaceStockFailure $error){if($error->retryable)$cooldown=max($cooldown,$error->retryAfter);throw $error;}
            finally{$gate->release($company,$provider,$token,cooldown:$cooldown);}
        };
    }
    public static function pttBarcode(Database $db,int $company,string $sku,string $remoteId):?string
    {
        $rows=$db->all("SELECT evidence FROM inventory_listings WHERE company_id=? AND provider='PTT AVM' AND sku=? AND remote_id=?",[$company,$sku,$remoteId]);
        if(count($rows)!==1)return null;
        $evidence=json_decode($rows[0]['evidence'],true);
        if(!is_string($evidence['stockBarcode']??null)||!empty($evidence['stockHasVariants']))return null;
        try{return StockGatewayReceipt::code($evidence['stockBarcode']);}catch(\DomainException){return null;}
    }
}

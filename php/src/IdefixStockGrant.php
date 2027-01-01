<?php
declare(strict_types=1);
namespace Omnigo;

/** Stock-only authority. Never pass this decision to price or publication workers. */
final class IdefixStockGrant
{
    public static function approved(Database $db,int $company): bool
    {
        try{
            return self::check($db,$company,dirname(__DIR__).'/storage/backup.key');
        }catch(\Throwable $error){
            error_log('Idefix stock grant unavailable: '.get_class($error));
            return false;
        }
    }

    /** A warehouse-only grant must never be usable by the common-stock queue. */
    public static function parasutApproved(Database $db,int $company):bool
    {
        if($company!==4)return false;
        try{
            return self::check($db,$company,dirname(__DIR__).'/storage/backup.key','parasut_main');
        }catch(\Throwable $error){
            error_log('Idefix warehouse grant unavailable: '.get_class($error));
            return false;
        }
    }

    public static function source(Database $db,int $company):?string
    {
        if(!FiestaParasutCards::protectedStock($db,$company)){
            return (new InventoryCommonStock($db))->enabled($company)?'common':null;
        }
        if($company!==4||!FiestaParasutCards::trial($company)
            ||!MarketplaceStockJob::allowed($db,MarketplaceStockPilot::load(),$company)
            ||!MarketplaceStockJob::writeScope($db,$company,'idefix'))return null;
        try{
            return FiestaParasutInventory::current(FiestaParasutInventory::local()->snapshot(),time())?'parasut_main':null;
        }catch(\Throwable){
            return null;
        }
    }

    public static function automatic(string $request): bool
    {
        return preg_match('/^pilot:idefix:(?:init|sync)-[a-f0-9]{24}-[a-f0-9]{16}$/D',$request)===1;
    }

    private static function check(Database $db,int $company,string $path,string $source='common'): bool
    {
        $key='idefix-stock-grant:'.$company;
        $saved=$db->one('SELECT preference_value,version FROM application_preferences WHERE preference_key=?',[$key]);
        if(!$saved||(int)$saved['version']<1||self::source($db,$company)!==$source)return false;
        $data=(new DeliveryCipher($path))->open($company,$key.':'.$saved['version'],$saved['preference_value']);
        if(($data['stockSource']??'common')!==$source)return false;
        if($source==='parasut_main'&&(($data['writer']??null)!=='omnigo_only'||($data['integrator']??null)!=='omnigo_dev'))return false;
        foreach(['revoked','revokedAt','cancelled','cancelledAt','denied','deniedAt','rejected','rejectedAt'] as $field){
            if(!empty($data[$field]))return false;
        }
        if(($data['companyId']??null)!==$company||($data['approved']??null)!==true||($data['stageVerified']??null)!==true||
            ($data['scope']??null)!=='inventory-upload'||($data['status']??'approved')!=='approved'||
            !in_array($data['writer']??null,['omnigo_only','parallel_approved'],true)||
            !is_int($data['expiresAt']??null)||$data['expiresAt']<=time()||
            !is_string($data['reference']??null)||!preg_match('/^[a-zA-Z0-9._-]{1,100}$/D',$data['reference'])||
            !is_int($data['connectionVersion']??null)||$data['connectionVersion']<1)return false;
        [,,$tag]=StockGatewayReceipt::split($data['stageReceipt']??'');
        if(!hash_equals(StockGatewayReceipt::tag('954',StockGatewayReceipt::code($data['stageBarcode']??null)),$tag))return false;
        $config=(new IntegrationVault($db,$path))->get($company,'idefix');
        if(($config['enabled']??null)!==true||!in_array($config['environment']??'prod',['prod','production'],true)||
            !is_string($config['apiKey']??null)||$config['apiKey']===''||empty($config['apiSecret'])||
            ($data['clientFingerprint']??null)!==hash('sha256',$config['apiKey'])||
            ($data['vendorId']??null)!==StockGatewayReceipt::seller($config['vendorId']??null)||$data['vendorId']==='954')return false;
        // A competing legacy decision or a newer connection invalidates this grant.
        $rows=$db->all("SELECT r.version FROM records r JOIN application_preferences a ON a.preference_key=? AND a.version=?
            WHERE r.company_id=? AND r.kind='integration_idefix'
            AND NOT EXISTS(SELECT 1 FROM records WHERE company_id=? AND kind='idefix_write_access')
            AND NOT EXISTS(SELECT 1 FROM application_preferences WHERE preference_key=?) LIMIT 2",
            [$key,$saved['version'],$company,$company,'idefix-write-access:'.$company]);
        return count($rows)===1&&(int)$rows[0]['version']===$data['connectionVersion'];
    }
}

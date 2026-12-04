<?php
declare(strict_types=1);
namespace Omnigo;

/** The platform's explicit approval is bound to one unchanged connection, never inferred from GET access. */
final class MarketplaceProviderWrites
{
    public static function idefixApproved(Database $db,int $company):bool
    {
        $approval=$db->one("SELECT payload FROM records WHERE company_id=? AND kind='idefix_write_access'",[$company]);
        $data=json_decode($approval['payload']??'{}',true);
        if(($data['approved']??null)!==true||($data['stageVerified']??null)!==true)return false;
        $connection=$db->one("SELECT version FROM records WHERE company_id=? AND kind='integration_idefix'",[$company]);
        return $connection&&is_int($data['connectionVersion']??null)&&$data['connectionVersion']===(int)$connection['version'];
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

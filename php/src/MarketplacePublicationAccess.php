<?php
declare(strict_types=1);
namespace Omnigo;

/** Reads store-scoped publication approval while retaining existing approval records. */
final class MarketplacePublicationAccess
{
    public static function preferenceKey(int $company, string $provider): string
    {
        return 'publication-access:'.$company.':'.$provider;
    }

    public static function read(Database $db, int $company, string $provider): array
    {
        $legacy=$db->one('SELECT payload FROM records WHERE company_id=? AND kind=?',[$company,$provider.'_publication_access']);
        if($legacy!==null)return self::decode($legacy['payload']);
        if(!IntegrationImportSchema::tableAvailable($db,'application_preferences','preference_value'))return [];
        $preference=$db->one('SELECT preference_value FROM application_preferences WHERE preference_key=?',[self::preferenceKey($company,$provider)]);
        return self::decode($preference['preference_value']??'');
    }

    /** PTT grants access per merchant integration. Keep this separate from staging approval. */
    public static function pttMerchantApproval(array $approval,int $company,?string $seller):bool
    {
        if(($approval['basis']??null)!=='merchant_integration'||($approval['scope']??null)!=='pttavm_products'||
            ($approval['companyId']??null)!==$company||($approval['panelAuthorized']??null)!==true||
            !is_int($approval['actorId']??null)||$approval['actorId']<1||
            !is_string($approval['sellerId']??null)||!preg_match('/^[1-9][0-9]{0,18}$/D',$approval['sellerId'])||
            ($seller!==null&&$seller!==$approval['sellerId'])||
            !is_string($approval['confirmedReceipt']??null)||!is_string($approval['confirmedSku']??null))return false;
        try{
            [,,$tag]=StockGatewayReceipt::split($approval['confirmedReceipt']);
            return hash_equals($tag,StockGatewayReceipt::tag($approval['sellerId'],StockGatewayReceipt::code($approval['confirmedSku'])));
        }catch(\DomainException){return false;}
    }

    private static function decode(string $value): array
    {
        $data=json_decode($value,true);
        return is_array($data)?$data:[];
    }
}

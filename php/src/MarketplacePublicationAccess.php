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

    private static function decode(string $value): array
    {
        $data=json_decode($value,true);
        return is_array($data)?$data:[];
    }
}

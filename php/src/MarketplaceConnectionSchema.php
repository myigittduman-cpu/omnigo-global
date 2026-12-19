<?php
declare(strict_types=1);
namespace Omnigo;
final class MarketplaceConnectionSchema
{
    public static function install(Database $db): void
    {
        self::append($db,['integration_pttavm','sync_pttavm','integration_idefix','sync_idefix','integration_trendyol','sync_trendyol']);
    }

    public static function installDirectConnections(Database $db): void
    {
        self::append($db,['integration_amazontr','integration_ciceksepeti','integration_mediamarkt']);
    }

    public static function installPublicationAccess(Database $db): void
    {
        self::append($db,[
            'n11_publication_access','idefix_publication_access','pttavm_publication_access',
            'pazarama_publication_access','hepsiburada_publication_access','koctas_publication_access',
            'amazontr_publication_access','ciceksepeti_publication_access','mediamarkt_publication_access',
            'teknosa_publication_access',
        ]);
    }

    private static function append(Database $db,array $kinds): void
    {
        if(!$db->mysql())return;
        $type=$db->one("SHOW COLUMNS FROM records LIKE 'kind'")['Type']??'';
        if(!preg_match('/^enum\((\x27[a-z0-9_]+\x27(?:,\x27[a-z0-9_]+\x27)*)\)$/D',$type,$matches))throw new \RuntimeException('Kayıt şeması doğrulanamadı.');
        $values=explode(',',$matches[1]);$before=$values;
        foreach($kinds as $kind)if(!in_array("'".$kind."'",$values,true))$values[]="'".$kind."'";
        if($values!==$before)$db->run('ALTER TABLE records MODIFY kind ENUM('.implode(',',$values).') NOT NULL');
    }
}

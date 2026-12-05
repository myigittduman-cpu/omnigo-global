<?php
declare(strict_types=1);
namespace Omnigo;

/** Only explicit connection fields are eligible for the protected read endpoint. */
final class MarketplaceCredentialDisclosure
{
    private const LEGACY_FIELDS=[
        'hepsiburada'=>['merchantId','username','serviceKey','userAgent'],
        'n11'=>['apiKey','apiSecret'],
        'idefix'=>['vendorId','apiKey','apiSecret'],
        'pttavm'=>['apiKey','accessToken'],
        'pazarama'=>['sellerId','apiKey','apiSecret'],
        'koctas'=>['shopId','apiKey'],
        'trendyol'=>['supplierId','apiKey','apiSecret'],
    ];

    public function __construct(private Database $db,private string $keyPath){}

    public function read(int $company,string $provider):array
    {
        $definition=DirectMarketplaceConnections::PROVIDERS[$provider]??null;
        if($definition){
            $allowed=array_column($definition['fields'],0);
            $record=(new DirectMarketplaceStore($this->db,$this->keyPath))->read($company,$provider);
            $values=$record['fields']??[];
        }else{
            $allowed=self::LEGACY_FIELDS[$provider]??null;
            if(!$allowed)Http::fail(404,'Pazaryeri bulunamadı.');
            $values=(new IntegrationVault($this->db,$this->keyPath))->get($company,$provider)??[];
        }
        $fields=[];
        foreach($allowed as $name){
            $value=$values[$name]??null;
            if((is_string($value)&&$value!=='')||is_int($value))$fields[$name]=(string)$value;
        }
        if(!$fields)Http::fail(404,'Kayıtlı API bilgisi bulunamadı.');
        return $fields;
    }
}

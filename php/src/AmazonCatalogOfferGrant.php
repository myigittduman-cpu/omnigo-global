<?php
declare(strict_types=1);
namespace Omnigo;

/** A seller's validated offers do not grant permission to create or replace catalog content. */
final class AmazonCatalogOfferGrant
{
    public static function fingerprint(array $payload):string
    {
        $attrs=$payload['data']['attributes']??[];
        $quantity=$attrs['fulfillment_availability'][0]['quantity']??null;
        $money=$attrs['purchasable_offer'][0]??[];
        $price=MarketplacePrice::cents($money['our_price'][0]['schedule'][0]['value_with_tax']??null);
        if(($payload['data']['requirements']??null)!=='LISTING_OFFER_ONLY'||($payload['data']['productType']??null)!=='PRODUCT'||
            ($money['currency']??null)!=='TRY'||($money['marketplace_id']??null)!==DirectMarketplaceReadClient::AMAZON_TURKEY||
            !is_int($quantity)||$quantity<=0||!$price||$price<=0||empty($payload['previewId'])||
            !is_string($payload['expectedAsin']??null)||!preg_match('/^[A-Z0-9]{10}$/D',$payload['expectedAsin'])||
            ($attrs['merchant_suggested_asin'][0]['value']??null)!==$payload['expectedAsin']||
            empty($payload['offerBrand'])||empty($payload['sku'])||!InventoryCatalog::validGtin($payload['barcode']??''))
            throw new \DomainException('Amazon katalog teklifi doğrulanamadı.');
        return hash('sha256',json_encode([$payload['sku'],$payload['barcode'],$payload['expectedAsin'],
            $payload['offerBrand'],$quantity,$price],JSON_THROW_ON_ERROR));
    }

    public static function matches(array $grant,int $company,int $actor,int $version,array $config,array $payload):bool
    {
        if($company<1||$version<1||$actor<1||empty($config['sellerId'])||
            ($grant['approved']??null)!==true||($grant['integrator']??null)!=='omnigo_dev'||
            ($grant['basis']??null)!=='amazon_validation_preview'||($grant['scope']??null)!=='LISTING_OFFER_ONLY'||
            ($grant['actorId']??null)!==$actor||($grant['companyId']??null)!==$company||
            ($grant['connectionVersion']??null)!==$version||($grant['sellerId']??null)!==$config['sellerId']||
            !is_array($grant['offers']??null))return false;
        try{return in_array(self::fingerprint($payload),$grant['offers'],true);}
        catch(\DomainException){return false;}
    }
}


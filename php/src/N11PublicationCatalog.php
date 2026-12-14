<?php
declare(strict_types=1);
namespace Omnigo;

/** Reads the exact catalogue match by GTIN before an existing n11 item can be offered. */
final class N11PublicationCatalog
{
    public function __construct(private ?\Closure $transport=null){}

    public function find(N11Credentials $credentials,string $barcode,int $deadline):array
    {
        if(!InventoryCatalog::validGtin($barcode))throw new \InvalidArgumentException('Önce stok kartının barkodunu doğrulayın.');
        if(time()+1>=$deadline)throw new MarketplaceStockFailure(retryable:true);
        $escape=static fn($value)=>htmlspecialchars($value,ENT_XML1|ENT_QUOTES,'UTF-8');
        $xml='<?xml version="1.0" encoding="UTF-8"?><soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/" '.
            'xmlns:n11="http://www.n11.com/ws/schemas"><soap:Body><n11:SearchCatalogRequest><auth><appKey>'.
            $escape($credentials->apiKey).'</appKey><appSecret>'.$escape($credentials->apiSecret).'</appSecret></auth>'.
            '<productTitles></productTitles><categoryId></categoryId>'.
            '<uscs>'.$barcode.'</uscs><brandName></brandName><catalogIds></catalogIds><currentPage>0</currentPage>'.
            '</n11:SearchCatalogRequest></soap:Body></soap:Envelope>';
        $url='https://api.n11.com/ws/catalogService/';
        try{
            $reply=$this->transport?($this->transport)($url,$xml,$deadline):N11FinanceClient::readSoap($url,$xml,$deadline);
        }catch(SyncFailure $failure){
            throw new MarketplaceStockFailure(retryable:true,retryAfter:$failure->retryAfter,httpStatus:$failure->httpStatus);
        }
        if(($reply['status']??null)!==200)throw new MarketplaceStockFailure(
            retryable:in_array($reply['status']??0,[0,408,429,500,502,503,504],true),httpStatus:$reply['status']??503);
        return self::parse($reply['body'],$barcode);
    }

    public static function parse(string $xml,string $barcode):array
    {
        if(strlen($xml)>4194304||preg_match('/<!DOCTYPE|<!ENTITY/i',$xml))throw new MarketplaceStockFailure();
        $doc=new \DOMDocument();
        if(!@$doc->loadXML($xml,LIBXML_NONET))throw new MarketplaceStockFailure();
        $xpath=new \DOMXPath($doc);
        $roots=$xpath->query('/*[local-name()="Envelope"]/*[local-name()="Body"]/*[local-name()="SearchCatalogResponse"]');
        if($roots->length!==1)throw new MarketplaceStockFailure();
        $root=$roots->item(0);
        if($xpath->evaluate('normalize-space(result/status)',$root)!=='success')throw new MarketplaceStockFailure();
        $matches=[];
        foreach($xpath->query('searchResponses/searchResponse',$root) as $group){
            $searched=$xpath->evaluate('normalize-space(searchRequest/usc)',$group);
            if($searched!==''&&ltrim($searched,'0')!==ltrim($barcode,'0'))continue;
            foreach($xpath->query('products/product',$group) as $product){
                $source=$xpath->evaluate('normalize-space(usc)',$product)?:$searched;
                if($source===''||ltrim($source,'0')!==ltrim($barcode,'0'))continue;
                $id=$xpath->evaluate('normalize-space(catalogId)',$product);
                $category=$xpath->evaluate('normalize-space(categoryId)',$product);
                if(!preg_match('/^[1-9][0-9]{0,11}$/D',$id)||!preg_match('/^[1-9][0-9]{0,11}$/D',$category))
                    throw new MarketplaceStockFailure();
                $title=$xpath->evaluate('normalize-space(productTitle)',$product);
                $matches[$id]=['id'=>$id,'categoryId'=>$category,'title'=>mb_substr($title,0,500),
                    'path'=>mb_substr($xpath->evaluate('normalize-space(categoryName)',$product),0,250)];
            }
        }
        return array_values($matches);
    }
}

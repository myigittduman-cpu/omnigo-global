<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';

use Omnigo\{DirectListingPublication,DirectMarketplaceReadClient,MarketplaceStockFailure};

function check(bool $valid,string $message):void{if(!$valid)throw new RuntimeException($message);}
function response(array $reply,int $status=200):array{return ['status'=>$status,'body'=>json_encode($reply,JSON_THROW_ON_ERROR)];}
function refuses(Closure $operation,string $test):void
{
    try{$operation();}catch(DomainException|MarketplaceStockFailure){return;}
    throw new RuntimeException('Unexpected success: '.$test);
}

$market=DirectMarketplaceReadClient::AMAZON_TURKEY;
$sku='ORIGINAL-Test-01';$asin='B123TEST00';$barcode='8421152151167';
$card=['sku'=>$sku,'barcode'=>$barcode,'brand'=>'TEKA'];
$mode='normal';$previews=0;$writes=0;$catalogReads=0;$checked=null;
$client=new DirectListingPublication('amazontr',['clientId'=>'test','clientSecret'=>'test','refreshToken'=>'test','sellerId'=>'ATEST'],time()+30,
    static function($method,$url,$headers,$body)use($sku,$asin,$barcode,$market,&$mode,&$previews,&$writes,&$catalogReads,&$checked){
        $path=parse_url($url,PHP_URL_PATH);
        if($path==='/auth/o2/token')return response(['access_token'=>'test']);
        parse_str(parse_url($url,PHP_URL_QUERY),$query);
        check($query['marketplaceIds']===$market,'Only the Turkish store may be queried.');
        if($path==='/catalog/2022-04-01/items'){
            $catalogReads++;
            check($method==='GET'&&$query['identifiersType']==='EAN'&&$query['identifiers']===$barcode,'Exact EAN search.');
            $item=['asin'=>$mode==='wrongAsin'?'B999TEST00':$asin,
                'summaries'=>[['marketplaceId'=>$market,'brand'=>$mode==='brand'?'Other':'Teka']],
                'identifiers'=>[['marketplaceId'=>$mode==='store'?'OTHER':$market,'identifiers'=>[
                    ['identifierType'=>'EAN','identifier'=>$mode==='ean'?'1234567890128':$barcode]]]]];
            return response(['numberOfResults'=>$mode==='multiple'?2:1,'items'=>$mode==='multiple'?[$item,$item]:[$item],
                'pagination'=>$mode==='partial'?['nextToken'=>'next']:[]]);
        }
        if($path==='/listings/2021-08-01/items/ATEST'){
            check($method==='GET'&&$query['identifiersType']==='ASIN'&&$query['identifiers']===$asin,'Existing seller offers checked by ASIN.');
            return response($mode==='existing'?['numberOfResults'=>1,'items'=>[['sku'=>'another']]]:['numberOfResults'=>0,'items'=>[]]);
        }
        if($path==='/listings/2021-08-01/restrictions'){
            check($method==='GET'&&$query['conditionType']==='new_new'&&$query['sellerId']==='ATEST'&&$query['asin']===$asin,'Check new condition.');
            return response($mode==='unknown'?[]:['restrictions'=>$mode==='restricted'?[['reason'=>'restricted']]:[]]);
        }
        check($path==='/listings/2021-08-01/items/ATEST/'.$sku,'Original SKU retained.');
        if($method==='GET'){
            if(!str_contains($query['includedData'],'issues'))return response([],match($mode){'sku'=>200,'network'=>502,default=>404});
            return response(['sku'=>$sku,'summaries'=>[['marketplaceId'=>$market,'asin'=>$mode==='mismatch'?'B999TEST00':$asin,'status'=>['BUYABLE']]],
                'offers'=>[['marketplaceId'=>$market,'offerType'=>'B2C','price'=>['currency'=>'TRY','amount'=>'1499.00']]],
                'fulfillmentAvailability'=>[['fulfillmentChannelCode'=>'DEFAULT','quantity'=>$mode==='changed'?5:3]]]);
        }
        check($method==='PUT','Only PUT may submit.');
        $data=json_decode($body,true,32,JSON_THROW_ON_ERROR);
        check($data['productType']==='PRODUCT'&&$data['requirements']==='LISTING_OFFER_ONLY'&&
            array_keys($data['attributes'])===['condition_type','merchant_suggested_asin','fulfillment_availability','purchasable_offer'],
            'No product facts, images or GTIN exemptions allowed.');
        if(isset($query['mode'])){
            check($query['mode']==='VALIDATION_PREVIEW'&&str_contains($query['includedData'],'identifiers'),'Preview and verify identity.');
            $checked=$body;
            $reply=['sku'=>$mode==='previewSku'?'UNKNOWN':$sku,'status'=>$mode==='invalid'?'INVALID':'VALID',
                'submissionId'=>'preview-'.(++$previews),'issues'=>$mode==='issue'?[['severity'=>'ERROR']]:[]];
            if($mode==='noPreviewId')unset($reply['submissionId']);
            if($mode!=='noIdentifiers')$reply['identifiers']=[['marketplaceId'=>$market,'asin'=>$mode==='previewAsin'?'B999TEST00':$asin]];
            return response($reply);
        }
        $writes++;
        check($body===$checked,'Final offer exactly matches the last preview.');
        return response(['sku'=>$sku,'status'=>'ACCEPTED','submissionId'=>'offer-1']);
    });
$prepare=static fn()=>$client->prepareAmazonOffer($card,$asin,3,149900,'Teka');
$payload=$prepare();
check($payload['imageCount']===0&&$payload['barcode']===$barcode&&$payload['expectedAsin']===$asin&&
    $payload['previewId']==='preview-1'&&$payload['offerBrand']==='Teka'&&$writes===0,'Verified preview only.');
$queued=json_decode(json_encode($payload,JSON_THROW_ON_ERROR),true,32,JSON_THROW_ON_ERROR);
$grant=['approved'=>true,'companyId'=>4,'actorId'=>1,'sellerId'=>'ATEST','connectionVersion'=>3,'integrator'=>'omnigo_dev',
    'scope'=>'LISTING_OFFER_ONLY','basis'=>'amazon_validation_preview','offers'=>[Omnigo\AmazonCatalogOfferGrant::fingerprint($payload)]];
$approved=static fn(array $p,array $g)=>Omnigo\AmazonCatalogOfferGrant::matches($g,4,1,3,['sellerId'=>'ATEST'],$p);
check($approved($queued,$grant),'Exact offer approval.');
foreach(['companyId'=>5,'actorId'=>2,'sellerId'=>'BTEST','connectionVersion'=>4,'scope'=>'LISTING','approved'=>false] as $field=>$value)
    check(!$approved($queued,[$field=>$value]+$grant),'Reject changed grant '.$field);
$bad=$queued;$bad['data']['attributes']['fulfillment_availability'][0]['quantity']++;
check(!$approved($bad,$grant),'Reject changed offer quantity.');
$bad=$queued;$bad['data']['attributes']['purchasable_offer'][0]['our_price'][0]['schedule'][0]['value_with_tax']++;
check(!$approved($bad,$grant),'Reject changed offer price.');
check($client->submit($queued)==='offer-1'&&$writes===1&&$previews===2&&$catalogReads===2,'Fresh validation before the only live PUT.');
check($client->review('offer-1',$payload)==='approved','Exact ASIN, seller stock and price.');
$mode='mismatch';check($client->review('offer-1',$payload)==='action_required','Wrong ASIN must never be approved.');
$mode='changed';check($client->review('offer-1',$payload)==='waiting','Wrong quantity is not approved.');
$mode='noIdentifiers';check($prepare()['expectedAsin']===$asin,'Preview identifiers are optional.');
foreach(['wrongAsin','brand','store','ean','multiple','partial','existing','sku','network','unknown','restricted','previewSku','invalid','issue','noPreviewId','previewAsin'] as $mode){
    refuses(static fn()=>$client->submit($queued),$mode);
}
$mode='normal';
foreach([['sku'=>'HBCV0000123456'],['barcode'=>'8421152151160'],['brand'=>'Other']] as $bad){
    refuses(static fn()=>$client->prepareAmazonOffer($bad+$card,$asin,3,149900,'Teka'),'Wrong source identity');
}
$bad=$queued;$bad['data']['attributes']['item_name']=[['value'=>'unsafe']];
refuses(static fn()=>$client->submit($bad),'Additional catalog field');
$bad=$queued;$bad['data']['attributes']['purchasable_offer'][0]['currency']='USD';
refuses(static fn()=>$client->submit($bad),'Changed currency');
$bad=$queued;unset($bad['previewId']);
refuses(static fn()=>$client->submit($bad),'Missing original receipt');
check($writes===1,'No unsafe submissions.');
echo "Amazon offer-only publication checks passed.\n";


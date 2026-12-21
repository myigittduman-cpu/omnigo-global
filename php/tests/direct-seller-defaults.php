<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';

use Omnigo\{DirectListingPublication,DirectMarketplaceReadClient,MarketplaceStockFailure};

function check(bool $ok,string $reason):void {if(!$ok)throw new RuntimeException($reason);}
function fixture(array $data,int $status=200):array{return ['status'=>$status,'body'=>json_encode($data,JSON_THROW_ON_ERROR)];}
function unavailable(Closure $read):void{
    try{$read();throw new RuntimeException('Unverified shop or incomplete response was accepted.');}
    catch(DomainException|MarketplaceStockFailure){}
}

$card=['sku'=>'SAMPLE-1','barcode'=>'4006381333931','title'=>'Örnek evye'];
$market=DirectMarketplaceReadClient::AMAZON_TURKEY;
$summary=['marketplaceId'=>$market,'productType'=>'SINK','asin'=>'B000000011'];
$listing=['sku'=>$card['sku'],'summaries'=>[$summary]];
$entry=['asin'=>$summary['asin'],'identifiers'=>[['marketplaceId'=>$market,'identifiers'=>[
    ['identifierType'=>'EAN','identifier'=>$card['barcode']]]]],'productTypes'=>[['marketplaceId'=>$market,'productType'=>'SINK']]];
$catalog=['items'=>[$entry],'numberOfResults'=>1];
$recommendation=['name'=>'SINK','displayName'=>'Lavabo','marketplaceIds'=>[$market]];
$types=[$recommendation];$status=200;$calls=[];
$amazon=new DirectListingPublication('amazontr',['sellerId'=>'SAMPLE','refreshToken'=>'test','clientId'=>'test','clientSecret'=>'test'],time()+30,
    static function(string $method,string $url)use(&$calls,&$listing,&$status,&$catalog,&$types,$market,$card):array{
        $path=parse_url($url,PHP_URL_PATH);
        if($path==='/auth/o2/token')return fixture(['access_token'=>'test']);
        parse_str(parse_url($url,PHP_URL_QUERY),$query);
        check($method==='GET'&&$query['marketplaceIds']===$market,'No Amazon write or cross-market request.');
        $calls[]=$path;
        if($path==='/listings/2021-08-01/items/SAMPLE/SAMPLE-1')return fixture($listing,$status);
        if($path==='/catalog/2022-04-01/items'){
            check($query['identifiers']===$card['barcode']&&$query['identifiersType']==='EAN','Use the original EAN.');
            return fixture($catalog);
        }
        check($path==='/definitions/2020-09-01/productTypes'&&$query['itemName']===$card['title'],'Expected item-name recommendation.');
        return fixture(['productTypes'=>$types]);
    });
check($amazon->sellerDefaults($card)===['categoryId'=>'SINK']&&count($calls)===1,'Existing seller SKU takes priority.');
$listing['sku']='WRONG';
check($amazon->sellerDefaults($card)===[]&&count($calls)===2,'Wrong SKU cannot fall back to title.');
$listing['sku']=$card['sku'];
$listing['attributes']=['externally_assigned_product_identifier'=>[['value'=>'5901234123457']]];
check($amazon->sellerDefaults($card)===['conflictBarcode'=>'5901234123457'],'Conflicting EAN must be reported without a category.');
$status=403;
unavailable(fn()=>$amazon->sellerDefaults($card));
$status=404;
check($amazon->sellerDefaults($card)===['categoryId'=>'SINK'],'One exact Turkish EAN identifies the type.');
$catalog['items'][0]['identifiers'][0]['identifiers'][0]['identifier']='5901234123457';
check($amazon->sellerDefaults($card)===[],'A different EAN blocks a suggestion.');
$catalog=['items'=>[$entry,$entry],'numberOfResults'=>2];
check($amazon->sellerDefaults($card)===[],'Multiple results do not permit guessing from title.');
$catalog=['items'=>[],'numberOfResults'=>0];
check($amazon->sellerDefaults($card)===['categoryId'=>'SINK','categoryName'=>'Lavabo'],'Unique product-type suggestion.');
$types[]=['name'=>'OTHER','displayName'=>'Diğer','marketplaceIds'=>[$market]];
check($amazon->sellerDefaults($card)===[],'Multiple types require a manual choice.');

foreach(['mediamarkt','teknosa'] as $provider){
    $shop=['shop_id'=>25,'shop_state'=>'OPEN','currency_iso_code'=>'TRY','shipping'=>['lead_time_to_ship'=>3]];
    $states=[['code'=>'11','label'=>'Yeni'],['code'=>'10','label'=>'Çok iyi']];
    $classes=[['code'=>'STD','label'=>'Standart'],['code'=>'HVY','label'=>'Ağır']];
    $categories=[['code'=>'K','label'=>'Mutfak'],['code'=>'E','label'=>'Eviye','parent_code'=>'K']];
    $offers=[];$total=0;
    $client=new DirectListingPublication($provider,['shopId'=>'25','apiKey'=>'test','apiHost'=>'https://mediamarkt-test.mirakl.net'],time()+30,
        static function(string $method,string $url)use(&$shop,&$states,&$classes,&$offers,&$total,&$categories,$card):array{
            parse_str(parse_url($url,PHP_URL_QUERY),$query);
            check($method==='GET'&&$query['shop_id']==='25','Every Mirakl request is scoped and read-only.');
            $path=parse_url($url,PHP_URL_PATH);
            if($path==='/api/offers')check($query['sku']===$card['sku'],'Original seller SKU only.');
            return fixture(match($path){
                '/api/account'=>$shop,'/api/offers/states'=>['offer_states'=>$states],
                '/api/shipping/logistic_classes'=>['logistic_classes'=>$classes],
                '/api/hierarchies'=>['hierarchies'=>$categories],
                '/api/offers'=>['offers'=>$offers,'total_count'=>$total],
            });
        });
    $defaults=$client->sellerDefaults($card,'EVİYE');
    check($defaults===['conditions'=>$states,'logistics'=>$classes,'condition'=>'11','leadTime'=>3,
        'categoryId'=>'E','categoryName'=>'Mutfak / Eviye'],'Shop lead time, exact leaf, no invented logistics.');
    $shop['shipping']['lead_time_to_ship']=null;
    $classes=[['code'=>'STD','label'=>'Standart']];
    $categories[]=['code'=>'E2','label'=>'Eviye'];
    $regular=$classes;
    $classes=[['code'=>'M','label'=>'Orta Paket (Takipli) 6-15 desi arası'],['code'=>'L','label'=>'Büyük Paket (Takipli) 15-30 desi arası']];
    check(($client->sellerDefaults($card,'',26)['logisticClass']??null)===($provider==='mediamarkt'?'L':null),'Only an explicit matching MediaMarkt parcel band applies.');
    check(!isset($client->sellerDefaults($card,'',15)['logisticClass']),'Overlapping package classes require review.');
    $classes=$regular;
    $defaults=$client->sellerDefaults($card,'Eviye');
    check(($defaults['leadTime']??null)===($provider==='teknosa'?3:null),'Only a missing Teknosa lead time uses the Fiesta fallback.');
    unset($defaults['leadTime']);
    check(array_keys($defaults)===['conditions','logistics','condition'],'One available class is not a seller default. Ambiguous leaf is ignored.');
    $shop['shipping']=['lead_time_to_ship'=>2,'default_logistic_class'=>'STD'];
    $classes[]=['code'=>'HVY','label'=>'Ağır'];
    check($client->sellerDefaults($card)['logisticClass']==='STD','Explicit shop default.');
    $classes[1]['is_default']=true;
    $states[]=['code'=>'15','label'=>'Yeni'];
    $shop['default_leadtime_to_ship']=5;
    check(array_keys($client->sellerDefaults($card))===['conditions','logistics'],'Disagreeing defaults remain blank.');
    $total=1;
    $offers=[['shop_id'=>25,'shop_sku'=>$card['sku'],'product_references'=>[['reference_type'=>'EAN','reference'=>$card['barcode']]],
        'category_code'=>'EK','state_code'=>11,'logistic_class'=>['code'=>'HVY'],'leadtime_to_ship'=>0]];
    $defaults=$client->sellerDefaults($card,'Eviye');
    check($defaults['categoryId']==='EK'&&$defaults['condition']==='11'&&$defaults['logisticClass']==='HVY'&&$defaults['leadTime']===0,
        'Exact SKU and EAN use the actual sale settings, including zero.');
    $offers[0]['product_references'][0]['reference']='5901234123457';
    check(array_keys($client->sellerDefaults($card))===['conditions','logistics'],'Mismatched product cannot supply defaults.');
    $offers[0]['shop_id']=81;
    unavailable(fn()=>$client->sellerDefaults($card));
    $offers=[];
    unavailable(fn()=>$client->sellerDefaults($card));
    $total=0;$shop['shop_id']=81;
    unavailable(fn()=>$client->sellerDefaults($card));
}
echo "Direct seller defaults passed\n";

<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';

use Omnigo\{DirectListingPublication,MarketplaceStockFailure};

function verify(bool $ok,string $message):void{if(!$ok)throw new RuntimeException($message);}
function reply(array $data,int $status=200):array{return ['status'=>$status,'body'=>json_encode($data,JSON_THROW_ON_ERROR)];}

$market='A33AVAJ2PDY3EV';
$card=['sku'=>'NEW-KITCHEN-SKU','barcode'=>'8421152151167','brand'=>'Örnek'];
$draft=['categoryId'=>'SINK','title'=>'Örnek eviye','description'=>'Tek hazneli eviye','quantity'=>2,'priceCents'=>125050];
$image=['image'=>'https://example.test/eviye.jpg'];
$gallery=[$image['image'],'https://example.test/eviye-angle.jpg'];
verify(DirectListingPublication::draftImages($image)===[reset($gallery)],'Existing one-photo drafts remain usable.');
verify(DirectListingPublication::draftImages($image+['images'=>[]])===[],'Clearing an ordered gallery does not reuse the old first photo.');
$submitted=false;$previewed=false;$duplicate=true;
$amazon=new DirectListingPublication('amazontr',['clientId'=>'fake','clientSecret'=>'fake','refreshToken'=>'fake','sellerId'=>'ABCDE'],time()+25,
    static function($method,$url,$headers,$body)use(&$submitted,&$previewed,&$duplicate,$card,$market){
        $path=parse_url($url,PHP_URL_PATH);
        if($path==='/auth/o2/token')return reply(['access_token'=>'fake']);
        if(str_contains($url,'keywords='))return reply(['productTypes'=>[['name'=>'SINK','displayName'=>'Eviye']]]);
        if(str_contains($path,'/productTypes/SINK'))return reply(['productType'=>'SINK',
            'schema'=>['link'=>['resource'=>'https://selling-partner-definitions-prod-dub.s3.eu-west-1.amazonaws.com/schema/SINK.json/abc?X-Amz-Signature=fake']]]);
        if(str_contains($path,'/schema/SINK.json')){
            verify(!str_contains(implode(' ',$headers),'token'),'Amazon seller token must never be attached to the schema URL.');
            return reply(['properties'=>['brand'=>['title'=>'Marka'],'item_name'=>['title'=>'Ürün adı'],
                'main_product_image_locator'=>['title'=>'Ana görsel'],
                'other_product_image_locator_1'=>['title'=>'Ek görsel'],'purchasable_offer'=>['title'=>'Teklif']],
                'required'=>['brand','item_name']]);
        }
        if($method==='PUT'){
            $data=json_decode($body,true);
            verify($data['attributes']['purchasable_offer'][0]['our_price'][0]['schedule'][0]['value_with_tax']===1250.5,'Amazon preserves the sales price.');
            if(str_contains($url,'mode=VALIDATION_PREVIEW')){$previewed=true;return reply(['status'=>'VALID','issues'=>[]]);}
            $submitted=true;return reply(['status'=>'ACCEPTED','submissionId'=>'amazon-123']);
        }
        if(str_contains($url,'issues'))return reply(['sku'=>$card['sku'],'summaries'=>[['marketplaceId'=>$market,'status'=>['BUYABLE']]]]);
        return $duplicate?reply(['sku'=>$card['sku']]):reply([],404);
    });
verify($amazon->categories('eviye')[0]['id']==='SINK','Amazon product type selection.');
$amazonItem=$amazon->prepare($card,$draft,$image);
verify($amazonItem['imageCount']===1,'Amazon legacy draft has one image.');
$amazonGallery=$amazon->prepare($card,$draft,['images'=>$gallery]);
verify($amazonGallery['imageCount']===2&&
    $amazonGallery['data']['attributes']['main_product_image_locator'][0]['media_location']===$gallery[0]&&
    $amazonGallery['data']['attributes']['other_product_image_locator_1'][0]['media_location']===$gallery[1],
    'Amazon preserves both ordered images using the product type schema.');
try{$amazon->prepare($card,$draft,['images'=>[...$gallery,'https://example.test/third.jpg']]);throw new RuntimeException('Image slot limit not checked.');}
catch(DomainException $error){verify(str_contains($error->getMessage(),'görsel sayısını'),'Amazon does not silently discard a photo.');}
verify($amazon->preview($amazonItem)['status']==='valid'&&$previewed&&!$submitted,'Preview cannot submit an item.');
try{$amazon->submit($amazonItem);throw new RuntimeException('Duplicate guard failed.');}catch(DomainException){verify(!$submitted,'Existing Amazon listing is protected.');}
$duplicate=false;
verify($amazon->submit($amazonItem)==='amazon-123'&&$amazon->review('amazon-123',$amazonItem)==='approved','Amazon checks the returned seller SKU.');

$cicekWritten=false;
$cicekBarcode=$card['barcode'];
$cicekBatchStatus='Success';
$cicek=new DirectListingPublication('ciceksepeti',['apiKey'=>'fake','sellerId'=>'42','environment'=>'sandbox'],time()+25,
    static function($method,$url,$headers,$body)use($card,&$cicekWritten,&$cicekBarcode,&$cicekBatchStatus){
        verify(parse_url($url,PHP_URL_HOST)==='sandbox-apis.ciceksepeti.com','Çiçeksepeti sandbox host.');
        $path=parse_url($url,PHP_URL_PATH);
        if($path==='/api/v1/Categories')return reply(['categories'=>[['id'=>2,'name'=>'Mutfak','subCategories'=>[['id'=>42,'name'=>'Eviyeler']]]]]);
        if($path==='/api/v1/Categories/42/attributes')return reply(['categoryAttributes'=>[
            ['attributeId'=>99,'attributeName'=>'Renk','required'=>true,'attributeValues'=>[['id'=>14,'name'=>'Siyah']]],
        ]]);
        if($method==='POST'){
            $item=json_decode($body,true)['products'][0];
            verify($item['attributes']===[['id'=>99,'valueId'=>14]]&&$item['barcode']===$cicekBarcode&&
                $item['mainProductCode']===$card['sku']&&$item['stockCode']===$card['sku']&&!isset($item['listPrice']),
                'Çiçeksepeti sends seller identity, selected option and only the verified sales price.');
            $cicekWritten=true;return reply(['batchId'=>'test-batch']);
        }
        if(str_contains($path,'/batch-status/'))return reply(['batchId'=>'test-batch','itemCount'=>1,
            'items'=>[['status'=>$cicekBatchStatus,'data'=>['stockCode'=>$card['sku']]]]]);
        return $cicekWritten?reply(['totalCount'=>1,'products'=>[['productCode'=>1,'productName'=>'Örnek eviye',
            'stockCode'=>$card['sku'],'barcode'=>$cicekBarcode,'stockQuantity'=>2,'salesPrice'=>1250.5,'productStatusType'=>3,'isActive'=>true]]])
            :reply(['totalCount'=>0,'products'=>[]]);
    });
verify($cicek->categories()[0]['path']==='Mutfak / Eviyeler','Çiçeksepeti path includes ancestors.');
$cicekDraft=array_replace($draft,['categoryId'=>'42','description'=>'Mutfak için tek hazneli örnek ankastre eviye.']);
try{$cicek->prepare($card,$cicekDraft,$image+['deliveryType'=>2,'deliveryMessageType'=>18]);throw new RuntimeException('Missing field not caught.');}
catch(DomainException $e){verify(str_contains($e->getMessage(),'Renk'),'Required Çiçeksepeti field is explicit.');}
$cicekItem=$cicek->prepare($card,$cicekDraft,$image+['fields'=>[99=>'14'],'deliveryType'=>2,'deliveryMessageType'=>18]);
$cicekGallery=$cicek->prepare($card,$cicekDraft,
    ['images'=>$gallery,'fields'=>[99=>'14'],'deliveryType'=>2,'deliveryMessageType'=>18]);
verify($cicekGallery['data']['products'][0]['images']===$gallery,'Çiçeksepeti receives the full ordered gallery.');
verify($cicek->submit($cicekItem)==='test-batch'&&$cicek->review('test-batch',$cicekItem)==='approved','Çiçeksepeti verifies stock, sale price and barcode after batch success.');
$cicekBatchStatus='Fail';
verify($cicek->review('test-batch',$cicekItem)==='rejected','Çiçeksepeti sandbox uses Fail for rejected rows.');
$cicekBatchStatus='Failed';
verify($cicek->review('test-batch',$cicekItem)==='rejected','Çiçeksepeti also recognizes the Failed status.');
$cicekBatchStatus='Success';
$cicekWritten=false;
$cicekBarcode='TESTSHOP00302';
$withoutGtin=array_replace($card,['barcode'=>'']);
$originalFields=['images'=>$gallery,'fields'=>[99=>'14'],'deliveryType'=>2,'deliveryMessageType'=>6,'sellerBarcode'=>$cicekBarcode];
$originalItem=$cicek->prepare($withoutGtin,$cicekDraft,$originalFields);
verify($originalItem['barcode']===$cicekBarcode&&$originalItem['cardBarcode']===''&&
    $originalItem['data']['products'][0]['deliveryMessageType']===6,'Original seller barcode stays separate from the stock card and the shipping window is retained.');
verify($cicek->preview($originalItem)['status']==='prepared'&&!$cicekWritten,'Çiçeksepeti preview does not publish the listing.');
verify($cicek->submit($originalItem)==='test-batch'&&$cicek->review('test-batch',$originalItem)==='approved',
    'Çiçeksepeti verifies the original alphanumeric barcode with the same seller SKU, price and stock.');
try{$cicek->prepare($withoutGtin,$cicekDraft,array_replace($originalFields,['sellerBarcode'=>'HBCVABCDEF0123']));throw new RuntimeException('Hepsiburada reference accepted.');}
catch(InvalidArgumentException $e){verify(str_contains($e->getMessage(),'satıcı barkodunu'),'Hepsiburada catalog reference is not sent as a seller barcode.');}
try{$cicek->prepare($withoutGtin,array_replace($cicekDraft,['description'=>'<strong>Kısa açıklama</strong>']),$originalFields);throw new RuntimeException('Short description accepted.');}
catch(DomainException $e){verify(str_contains($e->getMessage(),'30 karakter'),'HTML markup cannot satisfy the plain description requirement.');}
try{$amazon->prepare($withoutGtin,$draft,['images'=>$gallery,'sellerBarcode'=>$cicekBarcode]);throw new RuntimeException('Çiçeksepeti override passed to Amazon.');}
catch(DomainException $e){verify(str_contains($e->getMessage(),'geçerli barkod'),'Amazon still requires a verified GTIN on the stock card.');}

foreach(['mediamarkt'=>'mediamarkt-tr.mirakl.net','teknosa'=>'teknosatr-prod.mirakl.net'] as $provider=>$host){
    $catalog=false;$offer=false;
    $gateway=new DirectListingPublication($provider,['shopId'=>'46','apiKey'=>'fake','apiHost'=>'https://'.$host],time()+25,
        static function($method,$url,$headers,$body)use($card,$host,&$catalog,&$offer){
            verify(parse_url($url,PHP_URL_HOST)===$host&&str_contains($url,'shop_id=46'),'Mirakl uses the exact seller host and shop.');
            $path=parse_url($url,PHP_URL_PATH);
            if($path==='/api/hierarchies')return reply(['hierarchies'=>[['code'=>'100','label'=>'Root','parent_code'=>''],
                ['code'=>'101','label'=>'Oven','label_translations'=>[['locale'=>'tr_TR','value'=>'Fırın']],'parent_code'=>'100']]]);
            if($path==='/api/products/attributes'){
                $fields=[];
                foreach(['Category'=>'CATEGORY','Seller SKU'=>'SHOP_SKU','EAN'=>'UNIQUE_IDENTIFIER','Brand'=>'BRAND','Image'=>'MAIN_IMAGE'] as $code=>$role)
                    $fields[]=['code'=>$code,'label'=>$code,'required'=>true,'roles'=>[['type'=>$role,
                        'parameters'=>$role==='UNIQUE_IDENTIFIER'?[['name'=>'code','value'=>'EAN']]:[]]],'type'=>'TEXT'];
                $fields[]=['code'=>'AngleImage','label'=>'Angle image','required'=>false,'type'=>'IMAGE'];
                return reply(['attributes'=>$fields]);
            }
            if($method==='POST'&&$path==='/api/products/imports'){
                verify(str_contains($body,'filename="products.csv"')&&str_contains($body,$card['barcode']),'Mirakl sends product CSV and verified EAN.');
                $catalog=true;return reply(['import_id'=>88],201);
            }
            if($path==='/api/products/imports/88')return reply(['import_id'=>88,'shop_id'=>46,'import_status'=>'COMPLETE','has_error_report'=>false]);
            if($path==='/api/products')return reply(['products'=>$catalog?[['product_id'=>$card['barcode'],'product_id_type'=>'EAN','product_sku'=>'remote']]:[]]);
            if($method==='POST'&&$path==='/api/offers'){
                verify(json_decode($body,true)['offers'][0]['product_id']===$card['barcode'],'Offer is attached to the matched EAN.');
                $offer=true;return reply(['import_id'=>99],201);
            }
            if($path==='/api/offers/imports/99')return reply(['import_id'=>99,'status'=>'COMPLETE','lines_in_success'=>1]);
            if($path==='/api/offers')return $offer?reply(['total_count'=>1,'offers'=>[['shop_sku'=>$card['sku'],'product_sku'=>'remote','currency_iso_code'=>'TRY','quantity'=>2,'price'=>1250.5]]]):reply(['total_count'=>0,'offers'=>[]]);
            throw new RuntimeException('Unexpected fixture route.');
        });
    verify($gateway->categories()===[['id'=>'101','path'=>'Root / Fırın']],'Mirakl excludes parent and uses Turkish category labels.');
    $item=$gateway->prepare($card,array_replace($draft,['categoryId'=>'101']),$image+
        ['fields'=>['Brand'=>'TEKA'],'condition'=>'11','logisticClass'=>'default','leadTime'=>2]);
    $catalogGallery=$gateway->prepare($card,array_replace($draft,['categoryId'=>'101']),['images'=>$gallery,
        'fields'=>['Brand'=>'TEKA'],'condition'=>'11','logisticClass'=>'default','leadTime'=>2]);
    verify($catalogGallery['data']['columns']['Image']===$gallery[0]&&$catalogGallery['data']['columns']['AngleImage']===$gallery[1],
        'The Mirakl schema controls which columns receive the photos.');
    verify($gateway->preview($item)['status']==='prepared'&&!$catalog&&!$offer,'Preview does not create a product or an offer.');
    verify($gateway->submit($item)==='88'&&$gateway->review('88',$item)==='stock_required'&&!$offer,'Catalog acceptance does not mean offer approval.');
    $receipt=$gateway->offer($item);
    verify($gateway->reviewOffer($receipt,$item)==='approved','Mirakl verifies import plus catalog SKU, currency, price and stock.');
}
echo "Four direct publication adapters passed.\n";

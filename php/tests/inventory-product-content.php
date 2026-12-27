<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
use Omnigo\{BackupFiles,Database,DeliveryCipher,InventoryCategories,InventoryChannelTemplates,InventoryImageFile,InventoryProductContent,InventorySchema,InventorySupplierXmlPreview};

function check(bool $ok,string $message):void{if(!$ok)throw new RuntimeException($message);}
function rejects(callable $call,string $type):void{
    try{$call();}catch(Throwable $e){check($e instanceof $type,$e->getMessage());return;}
    throw new RuntimeException('Geçersiz işlem kabul edildi.');
}
$db=new Database(['dsn'=>'sqlite::memory:']);
$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));
InventorySchema::install($db);
$db->run("INSERT INTO companies VALUES (1,'Bir'),(2,'İki')");
$sku=str_repeat('a',64);
foreach([1,2] as $company){
    $db->run("INSERT INTO inventory_products(company_id,product_key,title,sku,barcode,image_url,quantity,updated) VALUES (?,?,'Deneme','SKU-1','123','',7,?)",[$company,$sku,gmdate('c')]);
    $db->run("INSERT INTO records(company_id,kind,payload,updated) VALUES (?,'channels',?,?)",[$company,json_encode(['name'=>'n11','storeName'=>'Deneme','status'=>'active']),gmdate('c')]);
}
$folder=sys_get_temp_dir().'/omnigo-inventory-content-'.bin2hex(random_bytes(8));mkdir($folder,0700);
try{
    $files=new InventoryImageFile($folder);
    $content=new InventoryProductContent($db,$files);
    $templates=new InventoryChannelTemplates($db);
    $categories=new InventoryCategories($db);
    $parent=$categories->save(1,['name'=>'Ev']);
    $child=$categories->save(1,['name'=>'Mutfağım','parentId'=>$parent['id']]);
    $categories->assign(1,['productKey'=>$sku,'categoryId'=>$child['id'],'version'=>0]);
    $terms=['shippingCents'=>12550,'channels'=>['n11'=>['categoryId'=>'M42','commissionBasisPoints'=>825]]];
    $child=$categories->save(1,[...$child,'name'=>'Mutfağım','parentId'=>$parent['id'],'terms'=>json_decode(json_encode($terms,JSON_THROW_ON_ERROR),false,16,JSON_THROW_ON_ERROR)]);
    check($categories->list(1)[1]['terms']==$terms,'Kategori maliyeti ve eşleştirmeler korunmalı.');
    check($content->configuration(1,$sku)['channels'][0]['categoryId']==='M42','Kayıtlı kategori yeni ilan için önerilmeli.');
    rejects(fn()=>$categories->save(1,[...$child,'name'=>'Geçersiz','terms'=>['shippingCents'=>-1,'channels'=>[]]]),InvalidArgumentException::class);
    check($categories->list(1)[1]['name']==='Mutfağım','Hatalı ayar kategori değişikliğini geri almalı.');
    $descriptions=InventoryProductContent::descriptions(['<b>Açıklama & metin</b>','Özellik','','','','']);
    $saved=$content->update(1,$sku,0,$descriptions,[]);
    check($content->read(1,$sku)['descriptions']===$descriptions,'Altı açıklama korunmalı.');
    check($content->read(2,$sku)['version']===0,'İçerik diğer mağazaya geçmemeli.');
    rejects(fn()=>$content->update(1,$sku,0,$descriptions,[]),DomainException::class);
    rejects(fn()=>InventoryProductContent::descriptions(['geçersiz']),InvalidArgumentException::class);
    $png=file_get_contents(dirname(__DIR__,2).'/public/assets/app-192.png');
    $first=$content->update(1,$sku,$saved['version'],null,[],$png);
    $second=$content->update(1,$sku,$first['version'],null,[],$png);
    $ids=array_column($second['images'],'id');
    check(count($ids)===2&&$ids[0]!==$ids[1],'İki ayrı galeri görseli oluşmalı.');
    rejects(fn()=>$content->image(2,$sku,$ids[0]),OutOfBoundsException::class);
    rejects(fn()=>$content->update(2,$sku,0,$descriptions,[$ids[0]]),InvalidArgumentException::class);
    $sort=$content->update(1,$sku,$second['version'],$descriptions,array_reverse($ids));
    check(array_column($sort['images'],'id')===array_reverse($ids),'Galeri sırası kalıcı olmalı.');
    $row=$db->one('SELECT * FROM inventory_product_content WHERE company_id=1');
    check(count(BackupFiles::references(InventoryProductContent::TABLE,$row,new DeliveryCipher($folder.'/private.key')))===2,'Galeri dosyaları yedeğe dahil olmalı.');
    $external='https://example.org/photo.jpg';
    $draft=$content->configure(1,$sku,['version'=>$sort['version'],'section'=>'listingDraft','draft'=>[
        'provider'=>'n11','submissionFields'=>['images'=>['gallery:'.$ids[1],$external,'gallery:'.$ids[0]]],
    ]]);
    $payload=json_decode($db->one('SELECT payload FROM inventory_product_content WHERE company_id=1')['payload'],true,16,JSON_THROW_ON_ERROR);
    $payload['listingDrafts']['amazontr']=['provider'=>'amazontr','publicationDraft'=>[
        'image'=>'gallery:'.$ids[1],'images'=>['gallery:'.$ids[1],'gallery:'.$ids[0],$external],
    ]];
    $db->run('UPDATE inventory_product_content SET payload=? WHERE company_id=1',[json_encode($payload,JSON_THROW_ON_ERROR)]);
    rejects(fn()=>$content->update(1,$sku,$sort['version'],$descriptions,[]),DomainException::class);
    $afterDelete=$content->update(1,$sku,$draft['version'],$descriptions,[$ids[0]]);
    $direct=$afterDelete['listingDrafts']['amazontr']['publicationDraft'];
    check($direct['image']==='gallery:'.$ids[0]&&$direct['images']===['gallery:'.$ids[0],$external],
        'Silinen kapak yerine taslakta kalan ilk görsel seçilmeli.');
    check($afterDelete['listingDrafts']['n11']['submissionFields']['images']===[$external,'gallery:'.$ids[0]],
        'Silinen görselin taslak bağlantısı temizlenmeli, kalan görseller sırasını korumalı.');
    rejects(fn()=>$content->configure(1,$sku,['version'=>$afterDelete['version'],'section'=>'listingDraft','draft'=>[
        'provider'=>'n11','submissionFields'=>['images'=>[$external,'gallery:'.$ids[1]]],
    ]]),DomainException::class);
    check($content->read(1,$sku)===$afterDelete,'Silinen görseli geri getiren taslak kayıtlı içeriği değiştiremez.');
    rejects(fn()=>$content->image(1,$sku,$ids[1]),OutOfBoundsException::class);
    $template=['categoryId'=>$parent['id'],'provider'=>'n11','version'=>0,'title'=>'[name] ([sku])','description'=>'[description] / [description1]'];
    $templates->save(1,$template);
    rejects(fn()=>$templates->save(1,$template),DomainException::class);
    rejects(fn()=>$templates->save(2,$template),OutOfBoundsException::class);
    rejects(fn()=>$templates->save(1,[...$template,'provider'=>'trendyol']),InvalidArgumentException::class);
    $preview=$templates->preview(1,$sku,$descriptions)[0];
    check($preview['title']==='Deneme (SKU-1)'&&$preview['description']==='<b>Açıklama & metin</b> / Özellik'&&$preview['templateCategory']==='Ev','Üst kategori şablonu sürdürülmeli.');
    $templates->save(1,[...$template,'categoryId'=>$child['id'],'title'=>'Alt [name]','description'=>str_repeat('[description]',500)]);
    $expanded=$templates->preview(1,$sku,[str_repeat('ş',8000),'','','','',''])[0];
    check($expanded['title']==='Alt Deneme'&&mb_strlen($expanded['description'])===8000,'Alt şablon seçilmeli ve çıktı sınırı korunmalı.');
    check((int)$db->one('SELECT SUM(quantity) n FROM inventory_products')['n']===14,'İçerik stoğu değiştiremez.');
    $configuration=$content->configuration(1,$sku);
    $request=['version'=>$configuration['version'],'section'=>'listingDraft','draft'=>['provider'=>'n11','sellerFields'=>['sellerSku'=>'TEST-N11','modelCode'=>'MODEL','marketPrice'=>'123,00','documentUrls'=>"https://example.org/one.pdf\nhttps://example.org/two.pdf",'dispatchDays'=>'0','stockOnly'=>false]]];
    $saved=$content->configure(1,$sku,$request);
    check($saved['listingDrafts'][0]['sellerFields']===$request['draft']['sellerFields'],'İlan alanları sıfır ve kapalı seçimle yeniden okunabilir.');
    $legacy=$content->configure(1,$sku,['version'=>$saved['version'],'section'=>'listingDraft','draft'=>['provider'=>'n11','title'=>'Taslak']]);
    check($legacy['listingDrafts'][0]['sellerFields']===$request['draft']['sellerFields'],'Eski istemci ek alanları korumalı.');
    rejects(fn()=>$content->configure(1,$sku,['version'=>$legacy['version'],'section'=>'listingDraft','draft'=>['provider'=>'n11','sellerFields'=>['dispatchDays'=>'-1']]]),InvalidArgumentException::class);
    check(!$content->configuration(2,$sku)['listingDrafts'],'Diğer mağazanın ilanları korunmalı.');
    foreach([['pazarama',['specialTax'=>'100,01']],['pttavm',['imageUrls'=>"https://example.org/ok.jpg\njavascript:invalid"]]] as [$provider,$invalid]){
        rejects(fn()=>\Omnigo\ListingDraftFields::values($provider,$invalid),InvalidArgumentException::class);
    }
    $offerFields=['offerCondition'=>'Yeni','discountPrice'=>'123,45','quantityAlert'=>'0','shippingProvinces'=>'06, 81','discountStart'=>'2028-02-29','discountEnd'=>'2028-03-01'];
    check(\Omnigo\ListingDraftFields::values('koctas',$offerFields)===$offerFields,'Koçtaş teklif alanları korunmalı.');
    foreach([['shippingProvinces'=>'82'],['availabilityStart'=>'2027-02-29'],['discountStart'=>'2026-12-09','discountEnd'=>'2026-12-08'],['minOrderQuantity'=>'10','maxOrderQuantity'=>'2'],['discountPrice'=>'1,234']] as $invalid){
        rejects(fn()=>\Omnigo\ListingDraftFields::values('koctas',$invalid),InvalidArgumentException::class);
    }
    $xml=new InventorySupplierXmlPreview($db);
    $rows=$xml->compare(1,[(object)['sku'=>'sku-1','barcode'=>'999'],(object)['sku'=>'Eksik'],(object)['sku'=>''],(object)['sku'=>'Çift'],(object)['sku'=>'çift']]);
    check(array_column($rows,'state')===['barcode_conflict','card_missing','sku_missing','duplicate_sku','duplicate_sku'],'XML önizlemesinde çelişkili ve eksik kodlar ayrılmalı.');
    check($xml->compare(1,[(object)['sku'=>'SKU-1']])[0]['state']==='matched','Ürün stok koduyla eşleşmeli.');
    $db->run('UPDATE inventory_products SET title=? WHERE company_id=2',['İkinci mağaza kartı']);
    check($xml->compare(1,[(object)['sku'=>'SKU-1']])[0]['title']==='Deneme','XML önizlemesi diğer mağazanın ürününü kullanamaz.');
    check((int)$db->one('SELECT SUM(quantity) n FROM inventory_products')['n']===14,'XML önizlemesi stoğu değiştiremez.');
    check((int)$db->one("SELECT COUNT(*) n FROM records WHERE kind<>'channels'")['n']===0,'İçerik aktarım kaydı oluşturamaz.');
    echo "Açıklama, galeri, görsel sahipliği, yedek başvuruları, şablon mirası ve çıktı sınırı geçti.\n";
}finally{BackupFiles::removeStaging($folder);}

<?php
declare(strict_types=1);

use Omnigo\{InventoryLiveSkuIdentity,ReportStockInsights};

require __DIR__.'/assistant-inventory.php';

$db->run('PRAGMA query_only=OFF');
$profile($company,$client,true);
$record($company,'sync_koctas',['startDate'=>$date(25),'watermark'=>$stamp]);
$record($company,'order_koctas',['createdAt'=>$date(1),'orders'=>1,'grossCents'=>12345,'cancelCents'=>0,'returnCents'=>0,
    'products'=>[['sku'=>'SKU-1','title'=>'Test','quantity'=>7,'netQuantity'=>7,'grossCents'=>12345,
        'cancelCents'=>0,'returnCents'=>0,'netCents'=>12345]]]);
$db->run("UPDATE inventory_products SET sku='MAIN-1' WHERE company_id=? AND product_key=?",[$company,$key]);
$db->run('UPDATE inventory_listings SET observed_at=? WHERE company_id=?',[$stamp,$company]);
$question='SKU-1 Koçtaş net kargo 0 net gider 0 KDV %20 komisyon %0 marj %0';
$report=new ReportStockInsights($db);
$assertIdentity=static function()use($admin,$company,$client,$service,$question,$report,$db):void{
    $db->run('PRAGMA query_only=ON');
    $products=$report->report($client,$company)['products'];
    check(count($products)===1&&$products[0]['sku']==='MAIN-1'&&$products[0]['stock']===3,'sales linked to main card');
    check(str_contains($service->answer($client,$company,'stock','stok'),'MAIN-1 (3 adet, ~3 gün)'),'forecast by card');
    check($service->answer($client,$company,'price',$question)==='','cost remains restricted');
    foreach([$question,str_replace('SKU-1','MAIN-1',$question)] as $prompt){
        $result=$service->answer($admin,$company,'price',$prompt);
        check(str_contains($result,'MAIN-1')&&str_contains($result,'155,00 TL')&&str_contains($result,'120,00 TL'),'price '.$result);
    }
    $db->run('PRAGMA query_only=OFF');
};
$assertIdentity();
$member=hash('sha256','alias');
$db->run("INSERT INTO inventory_products(company_id,product_key,title,sku,barcode,image_url,updated)
    VALUES(?,?,'Member','MEMBER','','',?)",[$company,$member,$stamp]);
$db->run('UPDATE inventory_listings SET product_key=? WHERE company_id=? AND product_key=?',[$member,$company,$key]);
$payload=json_decode($db->one('SELECT payload FROM company_profiles WHERE company_id=?',[$company])['payload'],true,flags:JSON_THROW_ON_ERROR);
$payload[InventoryLiveSkuIdentity::POLICY]=['members'=>[$member=>$key]];
$db->run('UPDATE company_profiles SET payload=? WHERE company_id=?',[json_encode($payload,JSON_THROW_ON_ERROR),$company]);
$assertIdentity();
$record($company,'order_koctas',['createdAt'=>$date(8),'orders'=>1,'grossCents'=>12345,'cancelCents'=>0,'returnCents'=>0,
    'products'=>[['sku'=>'SECOND','title'=>'Test','quantity'=>4,'netQuantity'=>4,'grossCents'=>12345,
        'cancelCents'=>0,'returnCents'=>0,'netCents'=>12345]]]);
$db->run("INSERT INTO inventory_listings(company_id,provider,listing_key,remote_id,product_key,sku,evidence,source_quantity,observed_at)
    VALUES(?,'Koçtaş','second','offer2',?,'SECOND',?,3,?)",[$company,$key,'{"identityVerified":true,"saleActive":1}',$stamp]);
$combined=$report->report($admin,$company)['products'];
check(count($combined)===1&&$combined[0]['previous']===4&&$combined[0]['recent']===7
    &&$combined[0]['stock']===3,'combine sales, never add shared stock twice');
$db->run("UPDATE inventory_listings SET sku='SKU-1' WHERE company_id=? AND sku='ZERO'",[$company]);
$db->run('PRAGMA query_only=ON');
$separate=array_column($report->report($admin,$company)['products'],'stock','sku');
check(count($separate)===2&&array_key_exists('SKU-1',$separate)&&$separate['SKU-1']===null,'ambiguous seller SKU');
check(str_contains($service->answer($admin,$company,'price',$question),'Tek bir görünür'),'ambiguous price');
echo "stock insights card identity OK\n";

<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';

use Omnigo\{IdefixStockGateway, InventoryCatalogClient, InventoryCatalogPage};

$checks = 0;
$check = static function (bool $ok, string $message) use (&$checks): void {
    if (!$ok) throw new RuntimeException($message);
    ++$checks;
};

// Supply both pages in memory. No real HTTP client or stored seller configuration is used.
$rows = [];
for ($i = 0; $i <= 100; ++$i) {
    $rows[] = [
        'barcode'=>'B-'.$i, 'stockCode'=>'SKU-'.$i, 'inventoryQuantity'=>7,
        'price'=>125.35, 'active'=>true,
    ];
}
$rows[1]['active'] = false;
$rows[2]['isActive'] = false;
unset($rows[3]['active']);
$rows[4]['active'] = 'true';
$rows[5]['inventoryQuantity'] = 0;
$rows[6]['price'] = null;
$requests = 0;
$transport = static function (string $method, string $url, array $headers, ?string $body, int $deadline)
    use ($rows, &$requests): array {
    parse_str((string)parse_url($url, PHP_URL_QUERY), $params);
    ++$requests;
    if ($method !== 'GET' || $body !== null || $requests > 2
        || parse_url($url, PHP_URL_PATH) !== '/pim/catalog/12/inventory/list'
        || $params !== ['page'=>(string)$requests, 'limit'=>'100']) {
        throw new RuntimeException('Beklenmeyen İdefix envanter isteği.');
    }
    $reply = ['totalCount'=>count($rows), 'items'=>array_slice($rows, ($requests-1)*100, 100)];
    return ['status'=>200, 'body'=>json_encode($reply, JSON_THROW_ON_ERROR)];
};
$config = ['enabled'=>true, 'vendorId'=>12, 'apiKey'=>'fixture', 'apiSecret'=>'fixture'];
$inventory = (new IdefixStockGateway($transport))->inventoryIndex($config, time()+20);
$check($requests === 2 && count($inventory) === 101, 'İkinci envanter sayfası eksik.');
foreach ([0=>true, 1=>false, 2=>null, 3=>null, 4=>null, 100=>true] as $index=>$expected) {
    $row = $inventory['B-'.$index];
    $check(array_key_exists('active', $row) && $row['active'] === $expected,
        'Satış bilgisi eksik, çelişkili veya yanlış yorumlanmış. Satır '.$index);
}
foreach ([[[...$rows[0], 'vendorId'=>99]], [$rows[0], $rows[0]]] as $invalid) {
    $reply = ['totalCount'=>count($invalid), 'items'=>$invalid];
    $gateway = new IdefixStockGateway(static fn()=>[
        'status'=>200,'body'=>json_encode($reply, JSON_THROW_ON_ERROR),
    ]);
    $rejected = false;
    try {
        $gateway->inventoryIndex($config, time()+20);
    } catch (DomainException) {
        $rejected = true;
    }
    $check($rejected, 'Başka bir satıcı veya tekrarlı barkod içeren envanter reddedilmeli.');
}

$poolRow = static fn(int $id): array => [
    'barcode'=>'B-'.$id, 'vendorStockCode'=>'SKU-'.$id, 'title'=>'Örnek ürün '.$id,
    'status'=>'ready_for_sale', 'active'=>true, 'inventoryQuantity'=>98,
    'price'=>987.65, 'productMainId'=>'MODEL-'.$id,
];
$raw = $poolRow(0);
$raw['saleActive'] = true;
$raw['confirmedIdefixOffers'] = ['B-0'=>['sku'=>'SKU-0', 'active'=>true]];
$untrusted = InventoryCatalogPage::normalize('idefix', ['products'=>[$raw]], 0);
$check($untrusted['items'][0]['saleActive'] === null, 'Havuz yanıtı tek başına satış kanıtı olamaz.');

$join = new ReflectionMethod(InventoryCatalogClient::class, 'idefixInventory');
$normalize = static function (array $products, array $index, array $policy = []) use ($join): array {
    $client = new InventoryCatalogClient(1);
    $args = [&$products, $policy, [], time()+20, [], $index];
    $join->invokeArgs($client, $args);
    $page = InventoryCatalogPage::normalize('idefix', ['products'=>$products], 0,
        confirmedIdefixSellerSkus:$client->confirmedIdefixSellerSkus(),
        confirmedIdefixOffers:$client->confirmedIdefixOffers());
    return array_column($page['items'], null, 'id');
};
$products = array_map($poolRow, [0,1,2,3,4,5,6,7,8,100,101]);
$products[7]['status'] = 'waiting_vendor_approve';
$products[8]['vendorStockCode'] = 'OTHER-SELLER-SKU';
$items = $normalize($products, $inventory);
$check($items['B-0']['saleActive'] === true && $items['B-100']['saleActive'] === true,
    'Her iki sayfadaki doğrulanmış satıcı ilanları satışa açık görünmeli.');
$check($items['B-0']['quantity'] === 7 && $items['B-0']['offerPriceCents'] === 12535,
    'Satıcının güncel fiyatı ve adedi havuz değerlerinin önüne geçmeli.');
$check($items['B-1']['saleActive'] === false, 'Stoklu fakat kapalı ilan açık gösterilemez.');
foreach ([2,3,4,8,101] as $id) {
    $check($items['B-'.$id]['saleActive'] === null, 'Eşleşmeyen veya kanıtsız kayıt doğrulanmamalı. Satır '.$id);
}
$check($items['B-7']['saleActive'] !== true, 'Havuz onayı bekleyen ürün satışa açılamaz.');
$check($items['B-5']['quantity'] === 0, 'Satıcının sıfır stoğu havuz miktarına dönmemeli.');
$check($items['B-6']['offerPriceCents'] === null, 'Eksik satıcı fiyatı eski havuz fiyatından alınmamalı.');
$ambiguous = $normalize([$poolRow(0), $poolRow(0)], $inventory);
$check($ambiguous['B-0']['saleActive'] === null, 'Havuzdaki tekrarlı barkod tekil satıcı eşleşmesi sayılmamalı.');
$verified = $normalize([$poolRow(6), $poolRow(101)], $inventory, ['source'=>'verified-inventory']);
$check($verified['B-6']['offerPriceCents'] === null && $verified['B-101']['saleActive'] === null,
    'Doğrulanmış envanter kuralında eksik fiyat ve eşleşmeyen ürün açık varsayılmamalı.');

$alias = $poolRow(0);
$alias['vendorStockCode'] = 'OLD-SKU';
$policy = ['source'=>'inventory', 'aliases'=>['B-0'=>[
    'poolSku'=>'OLD-SKU', 'inventorySku'=>'SKU-0', 'model'=>'MODEL-0',
]]];
$matched = $normalize([$alias], $inventory, $policy)['B-0'];
$check($matched['saleActive'] === true && $matched['quantity'] === 7 && $matched['offerPriceCents'] === 12535,
    'Önceden doğrulanmış stok kodu eşlemesi yalnız aynı modelde uygulanmalı.');
$alias['productMainId'] = 'OTHER-MODEL';
$mismatch = $normalize([$alias], $inventory, $policy)['B-0'];
$check($mismatch['saleActive'] === null && $mismatch['quantity'] !== 7 && $mismatch['offerPriceCents'] !== 12535,
    'Farklı modeldeki ürün satıcı kaydının fiyat ve stok bilgilerini devralamaz.');

$wrongSku = InventoryCatalogPage::normalize('idefix', ['products'=>[$poolRow(0)]], 0,
    confirmedIdefixOffers:['B-0'=>['sku'=>'SKU-1','active'=>true]]);
$check($wrongSku['items'][0]['saleActive'] === null, 'Başka stok koduna ait satış kanıtı kullanılamaz.');

$poolOnly = $items['B-101'];
$check($poolOnly['idefixPoolStatus']==='ready_for_sale' && $poolOnly['quantity']===null && $poolOnly['offerPriceCents']===null,
    'Havuzda hazır görünen ürünün adedi ve fiyatı satıcı ilanına ait olamaz.');
foreach (['vendor_declined','waiting_vendor_approve'] as $status) {
    $pending=$normalize([array_replace($poolRow(101),['status'=>$status])],$inventory)['B-101'];
    $check($pending['idefixPoolStatus']===$status && $pending['quantity']===null && $pending['offerPriceCents']===null,
        'Satıcı bekleme veya ret bilgisi korunmalı.');
}
$otherSku=$normalize([array_replace($poolRow(101),['vendorStockCode'=>'sku-1'])],$inventory)['B-101'];
$check(!isset($otherSku['idefixPoolStatus'])&&!isset($items['B-8']['idefixPoolStatus'])&&!isset($ambiguous['B-0']['idefixPoolStatus']),
    'Çakışan barkod veya satıcı kodunda ilan yok kararı verilemez.');
$empty=$normalize([$poolRow(101)],[])['B-101'];
$check(!isset($empty['idefixPoolStatus']), 'Boş bir indeks bütün mağazayı kapatmamalı.');

$db=new \Omnigo\Database(['dsn'=>'sqlite::memory:']);
$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));
\Omnigo\InventorySchema::install($db);
$db->run("INSERT INTO companies VALUES(2,'Test')");
$progress=new \Omnigo\InventoryProgress($db);
$progress->ensure(2,'idefix');
$ingest=static function(array $item)use($db,$progress):array{
    $db->run("UPDATE inventory_catalog_jobs SET next_run=0 WHERE company_id=2 AND provider='idefix'");
    $job=$progress->claim(2,'idefix');
    $progress->commit(2,$job,['items'=>[$item],'next'=>false]);
    return $db->one("SELECT * FROM inventory_listings WHERE company_id=2 AND provider='idefix' AND remote_id=?",[$item['id']]);
};
$state=static fn()=>$db->one("SELECT state FROM inventory_catalog_progress WHERE company_id=2 AND provider='idefix'")['state'];
$ingest($normalize([$poolRow(101)],[])['B-101']);
$events=static fn()=>(int)$db->one("SELECT count(*) AS n FROM audit WHERE action='catalog_observed:idefix'")['n'];
$baseline=$events();
$row=$ingest($poolOnly);
$check($baseline>0 && $events()===$baseline, 'Havuz düzeltmesi satıcı fiyat ve stok değişikliği bildirimi üretmemeli.');
$proof=json_decode($row['evidence'],true,32,JSON_THROW_ON_ERROR);
$check($state()==='complete' && $row['source_quantity']===null && $proof['saleActive']===0 && $proof['idefixPoolStatus']==='ready_for_sale',
    'Satıcı envanterinde olmayan havuz kaydı katalog taramasını bozmamalı.');
$source=new \Omnigo\InventorySourceStock($db);
$check(!$source->forKeys(2,[$row['product_key']]), 'Havuz adedi ortak stoğa girmemeli.');
$index=$inventory;
$index['B-101']=array_replace($inventory['B-0'],['sku'=>'SKU-101']);
$opened=$normalize([$poolRow(101)],$index)['B-101'];
$row=$ingest($opened);
$check($events()>$baseline, 'Gerçek satışa açılış kayda girmeli.');
$proof=json_decode($row['evidence'],true,32,JSON_THROW_ON_ERROR);
$check(!isset($proof['idefixPoolStatus']) && $proof['saleActive']===1 && $proof['offerPriceCents']===12535 && (int)$row['source_quantity']===7
    && !empty($source->forKeys(2,[$row['product_key']])), 'İlan açılınca aynı kartta güncel envanter görünmeli.');
$ingest(array_replace($opened,['quantity'=>null]));
$check($state()==='incomplete', 'Gerçek ilanın eksik adedi eksik aktarım sayılmalı.');

echo "$checks İdefix satıcı kataloğu kontrolü geçti.\n";

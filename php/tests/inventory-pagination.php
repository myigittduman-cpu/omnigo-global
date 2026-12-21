<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
use Omnigo\{Database,InventorySchema,InventoryCatalog,InventoryProgress,InventoryRead,InventorySettings};

$db=new Database(['dsn'=>'sqlite::memory:']);
$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));
InventorySchema::install($db);
$db->run("INSERT INTO companies VALUES(1,'Bir'),(2,'İki')");
foreach([1,2] as $company){
 $db->run('INSERT INTO company_profiles(company_id,payload,version) VALUES(?,?,1)',[$company,json_encode(['workspacePolicy'=>['inventory'=>['mode'=>'both']]])]);
 (new InventorySettings($db))->ensureJob($company);
 foreach(['hepsiburada','n11'] as $provider)(new InventoryProgress($db))->ensure($company,$provider);
}
$db->run('UPDATE inventory_catalog_jobs SET last_success=?',[gmdate('c')]);
$catalog=new InventoryCatalog($db);$read=new InventoryRead($db);$checks=0;
function verify(bool $ok,string $message):void{global $checks;if(!$ok)throw new RuntimeException($message);$checks++;}
for($i=1;$i<=51;$i++){
 $code=sprintf('SKU%03d',$i);
 $catalog->ingest(1,$i<=31?'Hepsiburada':'n11',['id'=>'ID'.$i,'sku'=>$code,'title'=>sprintf('Ürün %03d',$i),'quantity'=>2,'saleActive'=>true]);
}
$catalog->ingest(2,'Hepsiburada',['id'=>'ID1','sku'=>'SKU001','title'=>'Başka müşteri ürünü','quantity'=>9,'saleActive'=>true]);
$first=$read->listing(1);
$second=$read->listing(1,'',1);
verify($first['pageSize']===10&&count($first['items'])===10&&$first['total']===51,'İlk sayfa varsayılan 10 ürün ve doğru toplam.');
verify($first['items'][9]['sku']==='SKU010'&&$second['items'][0]['sku']==='SKU011','10/11 sınırında ürün kaybı veya tekrar yok.');
$seen=[];
for($page=0;$page<6;$page++)foreach($read->listing(1,'',$page)['items'] as $item)$seen[]=$item['sku'];
verify(count($seen)===51&&count(array_unique($seen))===51,'Altı sayfa tüm ürünleri bir kez gösterir.');
$twenty=$read->listing(1,'',2,'stocked','',20);
verify(count($twenty['items'])===11&&$twenty['items'][0]['sku']==='SKU041','20 ürün seçimi ve son sayfa.');
verify(count($read->listing(1,'',0,'stocked','',100)['items'])===51,'100 ürün seçimi.');
$fifty=$read->listing(1,'',0,'stocked','',50);
$last=$read->listing(1,'',1,'stocked','',50);
verify($fifty['pageSize']===50&&count($fifty['items'])===50&&$fifty['items'][49]['sku']==='SKU050','50 ürün seçimi.');
verify(count($last['items'])===1&&$last['items'][0]['sku']==='SKU051','51. ürün sonraki sayfada.');
$filtered=$read->listing(1,'',1,'stocked','n11',10);
verify($filtered['total']===20&&count($filtered['items'])===10&&$filtered['items'][0]['sku']==='SKU042','Pazaryeri filtresi sayfalamadan önce uygulanır.');
$searched=$read->listing(1,'SKU051',5,'stocked','n11',50);
verify($searched['total']===1&&$searched['page']===0&&$searched['items'][0]['sku']==='SKU051','Arama sonucunda taşan sayfa ilk sayfaya sınırlandırılır.');
verify(count($read->listing(1,'',0,'stocked','',1000)['items'])===10,'Desteklenmeyen sayfa boyutu sınırlanır.');
verify($read->listing(2)['total']===1&&$read->listing(2)['items'][0]['title']==='Başka müşteri ürünü','Müşteri kayıtları ayrı tutulur.');
verify($read->listing(1,'bulunmayan')['total']===0&&$read->listing(1,'bulunmayan')['page']===0,'Boş sonuç güvenli sayfada.');
$cutoff=time()-120;
InventoryProgress::recordVerifiedPass($db,1,'hepsiburada',$cutoff,time());
$db->run("UPDATE inventory_listings SET observed_at=? WHERE company_id=1 AND provider='Hepsiburada' AND sku='SKU001'",[gmdate('c',$cutoff-60)]);
$db->run("UPDATE inventory_listings SET source_quantity=0 WHERE company_id=1 AND provider='Hepsiburada' AND sku='SKU002'");
$catalog->ingest(1,'n11',['id'=>'N2','sku'=>'SKU002','title'=>'Aynı ürün','quantity'=>9,'saleActive'=>true]);
$catalog->ingest(1,'Hepsiburada',['id'=>'ID3-secondary','sku'=>'SKU003','title'=>'İkinci ilan','quantity'=>2,'saleActive'=>true]);
verify($read->productPage(1,filter:'all',provider:'hepsiburada')['total']===30,'Tam katalogda bulunmayan kart sayılmaz ve iki ilan aynı kartı çoğaltmaz.');
verify($read->listing(1,filter:'all',provider:'hepsiburada')['providerListings']===31,'Aynı kartın iki güncel ilanı ilan toplamında ayrı sayılır.');
$oldSku=Omnigo\InventoryLiveSkuIdentity::skuKey('SKU001');
$history=fn()=>array_column((new Omnigo\InventorySourceStock($db))->forKeys(1,[$oldSku],includeCataloguePresence:true)[$oldSku],null,'provider');
verify($history()['Hepsiburada']['catalogPresent']===false&&$read->productDetail(1,$oldSku)['items'][0]['marketplaceStocks']===[],'Eski ilan geçmiş için tutulur ve güncel katalogdan ayrılır.');
verify($read->productPage(1,filter:'stocked',provider:'hepsiburada')['total']===29,'n11 stoğu sıfır stoklu Hepsiburada kartını listeye sokmaz.');
verify($read->productPage(1,filter:'depleted',provider:'hepsiburada')['total']===1,'Tükenen stok seçili pazaryerinden alınır.');
verify($read->productPage(1,'SKU001',filter:'all')['total']===0&&$read->productPage(1,'SKU001',filter:'catalog-removed')['total']===1,'Eski ilan geçmişi genel katalogdan silinmez.');
InventoryProgress::recordVerifiedPass($db,1,'hepsiburada',time()+10,time()+20);
verify($read->productPage(1,filter:'all',provider:'hepsiburada')['total']===31,'Doğrulanamayan boş geçiş eski kataloğu gizlemez.');
$catalog->ingest(1,'Koçtaş',['id'=>'koctas-legacy','sku'=>'SKU001','title'=>'Ürün 001','quantity'=>2,'saleActive'=>true]);
$catalog->ingest(2,'Koçtaş',['id'=>'koctas-legacy','sku'=>'SKU001','title'=>'Başka müşteri ürünü','quantity'=>9,'saleActive'=>true]);
$db->run("UPDATE inventory_listings SET observed_at=? WHERE company_id=1 AND provider='Koçtaş'",[gmdate('c',time()-120)]);
InventoryProgress::recordVerifiedPass($db,1,'koctas',time()-10,time());
verify($read->listing(1,filter:'all',provider:'koctas')['providerListings']===1,'Tek boş katalog cevabı eski ilanı gizlememeli.');
$db->run("UPDATE company_profiles SET payload=JSON_SET(payload,'$.inventoryStockCodeIdentity.emptyCatalogues.koctas.observedAt',CAST(? AS INTEGER)) WHERE company_id=1",[time()-10]);
verify($read->listing(1,filter:'all',provider:'koctas')['providerListings']===0,'Çapraz doğrulanmış boş katalog eski ilanı göstermemeli.');
verify($read->listing(2,filter:'all',provider:'koctas')['providerListings']===1,'Boş katalog kararı yalnız seçili mağazaya uygulanmalı.');
$card=$read->productDetail(1,Omnigo\InventoryLiveSkuIdentity::skuKey('SKU001'))['items'][0];
verify(!in_array('Koçtaş',$card['listedOn'],true)&&!in_array('Koçtaş',array_column($card['marketplaceStocks'],'provider'),true)&&$history()['Koçtaş']['catalogPresent']===false,
    'Tarihsel ilan saklanmalı ve güncel pazaryeri logosu kaldırılmalı.');
echo "inventory pagination: $checks checks passed\n";

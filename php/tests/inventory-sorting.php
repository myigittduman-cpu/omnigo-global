<?php
declare(strict_types=1);
require __DIR__.'/inventory-pagination.php';
$original=array_column($read->listing(1,'',0,'stocked','',50)['items'],'key');
foreach($db->all('SELECT product_key,sku FROM inventory_products WHERE company_id=1') as $row)$db->run('UPDATE inventory_products SET title=? WHERE company_id=1 AND product_key=?',[sprintf('Ürün %03d',100-(int)substr($row['sku'],3)),$row['product_key']]);
verify(array_column($read->listing(1,'',0,'stocked','',50)['items'],'key')===$original,'Canlı aktarımla ürün başlığı değişse de stok koduna göre sıra sabittir.');
$asc=$read->listing(1,'',0,'stocked','',10,'','name_asc');$desc=$read->listing(1,'',0,'stocked','',10,'','name_desc');
verify($asc['items'][0]['sku']==='SKU051'&&$desc['items'][0]['sku']==='SKU001','Ad A-Z ve Z-A sıralaması sayfalama öncesinde uygulanır.');
$db->run("UPDATE inventory_products SET title='Çamaşır Makinesi' WHERE company_id=1 AND sku IN ('SKU001','SKU003')");
$db->run("UPDATE inventory_products SET title='Bulaşık Makinesi' WHERE company_id=1 AND sku IN ('SKU002','SKU004')");
$group=$read->listing(1,'',0,'stocked','',50,'','category');$next=$read->listing(1,'',1,'stocked','',50,'','category');$names=array_column([...$group['items'],...$next['items']],'title');
foreach(['Çamaşır Makinesi','Bulaşık Makinesi'] as $name){$positions=array_keys($names,$name,true);verify(count($positions)===2&&$positions[1]===$positions[0]+1,'Aynı ürün grubu yan yana: '.$name);}
try{$read->listing(1,'',0,'stocked','',10,'','title; DROP TABLE users');throw new RuntimeException('Geçersiz sıralama kabul edildi.');}catch(InvalidArgumentException){}
verify($read->listing(2)['total']===1,'Sıralama başka müşterinin verisini değiştirmez.');
$target=$db->one("SELECT product_key FROM inventory_products WHERE company_id=1 AND sku='SKU003'")['product_key'];
$settings=json_decode($db->one('SELECT payload FROM company_profiles WHERE company_id=1')['payload'],true);$settings['workspacePolicy']['inventory']['mode']='horoz';$db->run('UPDATE company_profiles SET payload=? WHERE company_id=1',[json_encode($settings)]);
$db->run('INSERT INTO inventory_purchase_prices(company_id,product_key,amount_cents,version,actor_id,updated) VALUES(?,?,?,?,?,?)',[1,$target,3061122,1,1,gmdate('c')]);
$catalog->ingest(1,'Hepsiburada',['id'=>'ID3','sku'=>'SKU003','title'=>'Çamaşır Makinesi','quantity'=>0,'saleActive'=>true]);
verify($read->listing(1,'SKU003')['total']===1,'İkinci ilanda stok varken kart aktif listede bir kez görünür.');
$catalog->ingest(1,'Hepsiburada',['id'=>'ID3-secondary','sku'=>'SKU003','title'=>'İkinci ilan','quantity'=>0,'saleActive'=>true]);
verify(!array_filter($read->listing(1,'SKU003')['items'],fn($item)=>$item['key']===$target),'Sıfır stok aktif listeden çıkar.');
$depleted=$read->listing(1,'SKU003',0,'depleted')['items'];
verify(count($depleted)===1&&$depleted[0]['key']===$target&&$depleted[0]['purchasePriceCents']===3061122,'Stoğu biten ürünün fiyatı kendi kimliğiyle korunur.');
$catalog->ingest(1,'Hepsiburada',['id'=>'ID3','sku'=>'SKU003','title'=>'Çamaşır Makinesi','quantity'=>7,'saleActive'=>true]);
foreach(['sku','name_asc','name_desc','category'] as $sort){
 $rows=[...$read->listing(1,'',0,'stocked','',50,'',$sort)['items'],...$read->listing(1,'',1,'stocked','',50,'',$sort)['items']];$returned=array_values(array_filter($rows,fn($item)=>$item['key']===$target));
 verify(count($returned)===1&&$returned[0]['sku']==='SKU003'&&$returned[0]['purchasePriceCents']===3061122,'Geri gelen ürün seçili sırada tek satır ve kendi fiyatıyla görünür: '.$sort);
}
$db->run("INSERT INTO records(company_id,kind,payload,updated) VALUES(1,'channels',?,?),(1,'integration_hepsiburada','{}',?)",[
 json_encode(['name'=>'Hepsiburada','status'=>'active','selected'=>true],JSON_THROW_ON_ERROR),gmdate('c'),gmdate('c',time()-3600),
]);
$db->run("UPDATE inventory_listings SET evidence=JSON_SET(evidence,'$.saleActive',0) WHERE company_id=1 AND provider='Hepsiburada'");
$db->run("UPDATE inventory_listings SET evidence=JSON_SET(evidence,'$.saleActive',1),source_quantity=2
 WHERE company_id=1 AND provider='Hepsiburada' AND sku IN ('SKU001','SKU029','SKU031')");
$db->run("UPDATE inventory_listings SET observed_at=? WHERE company_id=1 AND provider='Hepsiburada' AND sku='SKU001'",[gmdate('c',time()-10800)]);
$center=new Omnigo\FileCenterProducts($db);
foreach(['stable','name_asc'] as $sort){
 $order=[];for($page=0;$page<6;$page++)$order=array_merge($order,array_column($read->productPage(1,page:$page,filter:'all',sort:$sort)['rows'],'sku'));
 $active=array_values(array_intersect($order,['SKU029','SKU031']));
 $expected=[...$active,...array_values(array_diff($order,$active))];
 $actual=[];for($page=0;$page<6;$page++)$actual=array_merge($actual,array_column($center->listing(1,$page,sort:$sort)['items'],'sku'));
 $stocked=$center->listing(1,4,sort:$sort,availability:'stocked');
 verify($stocked['total']===2&&$stocked['page']===0&&array_column($stocked['items'],'sku')===$active,'Dosya Merkezi stok filtresi toplam ve sıralamayı sayfalama öncesi uygular.');
 $other=$center->listing(1,0,sort:$sort,availability:'other');
 verify($other['total']===count($order)-2&&array_column($other['items'],'sku')===array_slice($expected,2,10),'Diğer ürünler aynı sıralı listenin tamamlayıcısıdır.');
 verify($actual===$expected,'Dosya Merkezi güncel, satışa açık stokları sayfalamadan önce öne alır ve seçili sırayı korur: '.$sort);
}
$db->run("UPDATE inventory_listings SET evidence=JSON_SET(evidence,'$.saleActive',1),source_quantity=0 WHERE company_id=1 AND remote_id='ID3'");
$db->run("UPDATE inventory_listings SET source_quantity=3 WHERE company_id=1 AND remote_id='ID3-secondary'");
verify($center->listing(1,0,'SKU003',availability:'stocked')['total']===0,'Satışa açık stok sıfırken kapalı ilanın adedi kullanılamaz.');
verify($center->listing(1,0,'SKU003')['items'][0]['markets']['Hepsiburada']['status']==='out_of_stock','Açık görünen sıfır stoklu teklif satışta sayılmaz.');
$db->run("UPDATE inventory_listings SET evidence=JSON_SET(evidence,'$.saleActive',1),source_quantity=2 WHERE company_id=1 AND sku='SKU003'");
verify($center->listing(1,0,'SKU003',availability:'stocked')['total']===1,'Birden çok uygun ilan aynı kartı çoğaltmaz.');
verify($center->listing(2,0,availability:'stocked')['total']===0,'Bağlı güncel pazaryeri bulunmayan mağaza başka mağazanın stoğunu göstermez.');
$readOffer=static fn()=>$center->listing(1,0,'SKU029')['items'][0]['markets']['Hepsiburada'];
$stockedCount=static fn()=>$center->listing(1,0,'SKU029',availability:'stocked')['total'];
foreach([
 [['saleActive'=>true],3,'active'],
 [['saleActive'=>false],3,'closed'],
 [['saleActive'=>1],0,'out_of_stock'],
 [[],0,'out_of_stock'],
 [[],null,'unknown'],
 [['saleActive'=>1],null,'unknown_stock'],
 [['saleActive'=>1,'saleState'=>'depleted'],3,'depleted'],
] as [$flags,$quantity,$expected]){
 $db->run("UPDATE inventory_listings SET evidence=?,source_quantity=? WHERE company_id=1 AND sku='SKU029'",[json_encode(['identityVerified'=>true]+$flags,JSON_THROW_ON_ERROR),$quantity]);
 verify($readOffer()['status']===$expected&&$stockedCount()===(int)($expected==='active'),'Teklif ile stok filtresi aynı sonucu vermeli. '.$expected);
}
foreach([['deleted'=>true],['catalogRemoved'=>true],['identityVerified'=>false]] as $flags){
 $db->run("UPDATE inventory_listings SET evidence=?,source_quantity=3 WHERE company_id=1 AND sku='SKU029'",[json_encode($flags+['saleActive'=>1],JSON_THROW_ON_ERROR)]);
 verify($readOffer()['status']!=='active'&&$stockedCount()===0,'Geçersiz teklif satışta sayılamaz. '.array_key_first($flags));
}
$db->run("UPDATE inventory_listings SET evidence=?,observed_at=? WHERE company_id=1 AND sku='SKU029'",['{"identityVerified":true,"saleActive":1}',gmdate('c',time()+600)]);
verify($readOffer()['status']!=='active'&&$stockedCount()===0,'Gelecek tarihli gözlem kullanılamaz.');
$db->run("UPDATE inventory_listings SET observed_at=? WHERE company_id=1 AND sku='SKU029'",[gmdate('c')]);
$db->run("INSERT INTO records(company_id,kind,payload,updated) VALUES(1,'catalog_fault_hepsiburada','{}',?)",[gmdate('c')]);
verify($readOffer()['status']==='awaiting'&&$stockedCount()===0,'Katalog hatası sırasında doğrulanmış gibi gösterilmez.');
$db->run("DELETE FROM records WHERE company_id=1 AND kind='catalog_fault_hepsiburada'");
$db->run("UPDATE records SET updated=? WHERE company_id=1 AND kind='integration_hepsiburada'",[gmdate('c',time()+1)]);
verify($readOffer()['status']==='awaiting'&&$stockedCount()===0,'Bağlantı değiştiğinde eski mağaza gözlemi kullanılmaz.');
echo "Stok sıralaması: güncellenen başlık, tam sonuçta A-Z/Z-A, grup ve güvenli izin listesi geçti.\n";

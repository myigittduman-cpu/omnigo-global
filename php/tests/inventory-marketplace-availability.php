<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
use Omnigo\{Database,InventorySchema,InventoryCatalog,InventoryProgress,InventoryMarketplaceAvailability};
$checks=0;
function verify(bool $ok,string $message):void{global $checks;if(!$ok)throw new RuntimeException($message);$checks++;}
$fresh=['last_success'=>gmdate('c'),'error'=>null];
$source=['observedAt'=>gmdate('c'),'health'=>'current','quantity'=>0,'saleActive'=>true];
verify(InventoryMarketplaceAvailability::state('n11',[$source],$fresh)['status']==='active','Sıfır stok satışa kapalı varsayılmaz.');
verify(InventoryMarketplaceAvailability::state('n11',[[...$source,'saleActive'=>false]],$fresh)['status']==='closed','Açıkça kapalı bildirilen tanımlı ürün ayrılır.');
verify(InventoryMarketplaceAvailability::state('n11',[[...$source,'saleActive'=>null]],$fresh)['status']==='unknown','Kaynak doğrulamıyorsa satış durumu tahmin edilmez.');
verify(InventoryMarketplaceAvailability::state('n11',[$source,[...$source,'saleActive'=>false]],$fresh)['status']==='active','Birden fazla teklifte açık teklif korunur.');
$missing=InventoryMarketplaceAvailability::state('n11',[], $fresh);
verify($missing['status']==='not_found'&&$missing['label']==='Pazaryerinde tanımlı değil','Tamamlanmış katalogda olmayan ürün ayrılır.');
verify(InventoryMarketplaceAvailability::state('MediaMarkt Türkiye',[],$fresh)['label']==='Satıcı teklifi bulunamadı',
    'MediaMarkt teklif sonucu katalogdaki ürünün yokluğu olarak sunulmamalı.');
$flowerListing=['productCode'=>'test-offer','productName'=>'Örnek ürün','stockCode'=>'TEST1','StockQuantity'=>0,'isActive'=>true,'salesPrice'=>125.50];
foreach(['PASİF'=>'closed','STOĞU BİTENLER'=>'depleted','YAYINDA'=>'active'] as $apiState=>$expected){
    $raw=['totalCount'=>1,'products'=>[[...$flowerListing,'productStatusType'=>$apiState]]];
    $parsed=Omnigo\DirectMarketplacePages::catalog('ciceksepeti',$raw,0)['items'][0];
    verify($parsed['saleState']===$expected&&$parsed['saleActive']===($expected==='active')&&$parsed['quantity']===0,
        'Çiçeksepeti stok ve satış durumu birbirinden bağımsız okunmalı.');
    verify($parsed['offerPriceCents']===12550,'Çiçeksepeti satış fiyatı kuruş olarak korunmalı.');
}
verify(InventoryMarketplaceAvailability::state('n11',[], $fresh,true)['status']==='unmatched','Aynı koddaki eşleşme sorunu yok sayılmaz.');
foreach([[],[...$fresh,'error'=>'Kesinti'],[...$fresh,'last_success'=>gmdate('c',time()-3600)]] as $stale){
 verify(InventoryMarketplaceAvailability::state('n11',[],$stale)['status']==='unknown','Eksik veya eski katalog ürünün olmadığına kanıt değildir.');
}
verify(InventoryMarketplaceAvailability::state('n11',[[...$source,'saleActive'=>false,'observedAt'=>gmdate('c',time()-3600)]],$fresh)['status']==='unknown','Eski teklif kapalı sayılmaz.');
$db=new Database(['dsn'=>'sqlite::memory:']);$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));InventorySchema::install($db);
$db->run("INSERT INTO companies VALUES(1,'Bir'),(2,'İki')");
foreach([1,2] as $company){foreach(['hepsiburada','n11','idefix'] as $provider)(new InventoryProgress($db))->ensure($company,$provider);}
$db->run('UPDATE inventory_catalog_jobs SET last_success=?',[gmdate('c')]);
$catalog=new InventoryCatalog($db);$key=$catalog->ingest(1,'Hepsiburada',['id'=>'first','sku'=>'ABC','title'=>'Ürün','quantity'=>1]);
// Same code in another tenant must not turn this tenant's missing product into a match.
$catalog->ingest(2,'n11',['id'=>'other-tenant','sku'=>'ABC','title'=>'Diğer','quantity'=>1]);
$products=$db->all('SELECT * FROM inventory_products WHERE company_id=1');
$service=new InventoryMarketplaceAvailability($db);
$map=array_column($service->forProducts(1,$products,[],[])[$key],null,'provider');
verify($map['n11']['status']==='unknown','Son başarılı sorgu tek başına tam katalog kanıtı değildir.');
$verifiedN11=[['name'=>'n11','ready'=>true,'complete'=>true,'since'=>gmdate('c',time()-120)]];
$map=array_column($service->forProducts(1,$products,[],[],$verifiedN11)[$key],null,'provider');
verify($map['n11']['status']==='not_found','Diğer müşterinin kataloğu bu müşterinin eşleşmesine karışmaz.');
// Explicit alias for a distinct identity simulates a source matching issue without merging it.
$other=$catalog->ingest(1,'n11',['id'=>'different','sku'=>'XYZ','title'=>'Farklı ürün','quantity'=>2]);
$db->run('INSERT INTO inventory_aliases(company_id,provider,alias_key,product_key) VALUES(?,?,?,?)',[1,'n11',hash('sha256','ABC'),$other]);
$map=array_column($service->forProducts(1,$products,[],[],$verifiedN11)[$key],null,'provider');
verify($map['n11']['status']==='not_found','Eski takma kod farklı satıcı SKU’sunu pazaryerine bağlamaz.');
$map=array_column($service->forProducts(1,$products,[],[$key=>[['provider'=>'Pazarama']]])[$key],null,'provider');
verify(isset($map['idefix'])&&$map['Pazarama']['status']==='unknown','Etkin kataloglar ve geçmiş satış pazaryerleri eksiksiz görünür.');
verify((int)$db->one('SELECT COUNT(*) n FROM inventory_products WHERE company_id=1')['n']===2,'Görünüm okuması ürünleri birleştirmez veya stok değiştirmez.');
$barcode='4006381333931';
$reference=$catalog->ingest(1,'Hepsiburada',['id'=>'gtin-reference','sku'=>'GTIN-REFERENCE','barcode'=>$barcode,'title'=>'Referans ürün','quantity'=>4]);
$separate=$catalog->ingest(1,'n11',['id'=>'gtin-separate','sku'=>'DIFFERENT-CODE','barcode'=>'0'.$barcode,'title'=>'Farklı stok kodu','quantity'=>2]);
$products=$db->all('SELECT * FROM inventory_products WHERE company_id=1 AND product_key=?',[$reference]);
$coverage=[['name'=>'n11','ready'=>true,'complete'=>true,'since'=>gmdate('c',time()-120)]];
$result=fn(array $proof):array=>$service->forProducts(1,$products,[],[],$proof)[$reference][0];
verify($reference!==$separate&&$result($coverage)['status']==='unmatched','Güncel ve geçerli GTIN farklı SKU ile tanımlıysa yok işareti gösterilmez.');
$partial=[[...$coverage[0],'complete'=>false]];
verify($result($partial)['status']==='unmatched','Kısmi taramada kesin yokluk söylenemez; güncel aday gösterilebilir.');
verify($db->one('SELECT product_key,source_quantity FROM inventory_listings WHERE company_id=1 AND provider=? AND remote_id=?',['n11','gtin-separate'])
    ===['product_key'=>$separate,'source_quantity'=>2],'Eşleşme adayı kendi teklif kimliğini ve stoğunu korumalı.');
$db->run('UPDATE inventory_listings SET observed_at=? WHERE company_id=1 AND provider=? AND remote_id=?',[gmdate('c',time()-600),'n11','gtin-separate']);
$catalog->ingest(2,'n11',['id'=>'gtin-other-tenant','sku'=>'OTHER-TENANT','barcode'=>$barcode,'title'=>'Diğer mağazanın ürünü','quantity'=>1]);
verify($result($coverage)['status']==='not_found'&&$result($partial)['status']==='unknown','Eski ya da başka mağazaya ait barkod aday sayılmaz.');
$known=$catalog->ingest(1,'n11',['id'=>'review-candidate','sku'=>'GTIN-REFERENCE','barcode'=>$barcode,'title'=>'Referans ürün','quantity'=>4]);
verify($known===$reference,'Aynı satıcı stok kodu ve barkod ortak kartı bulmalı.');
$db->run('UPDATE inventory_listings SET observed_at=? WHERE company_id=1 AND provider=? AND remote_id=?',[gmdate('c',time()-600),'n11','review-candidate']);
$catalog->observe(1,'n11',['id'=>'review-candidate','sku'=>'CHANGED-CODE','barcode'=>'5901234123457','title'=>'İnceleme adayı','quantity'=>8]);
verify($result($coverage)['status']==='unmatched','Son taramada kimlik çakışmasına giren ilan kayıp görünmemeli.');
$db->run("UPDATE inventory_change_events SET created=? WHERE company_id=1 AND state='catalog_review'",[gmdate('c',time()-600)]);
verify($result($coverage)['status']==='not_found','Geçmiş inceleme kaydı yeni tam katalogda varlık kanıtı sayılmaz.');
echo "Marketplace availability: $checks checks passed\n";

<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';

use Omnigo\{Database,InventoryCatalog,InventoryOrderProduct,InventoryProjection,InventorySchema};

function check(bool $ok,string $message):void
{
    if(!$ok)throw new RuntimeException($message);
}

function syncFixture(Database $db):string
{
    $listing=['id'=>'offer-a','title'=>'Test cihazı','sku'=>'MODEL-A','barcode'=>'4006381333931','quantity'=>14];
    $key=(new InventoryCatalog($db))->ingest(1,'n11',$listing);
    (new InventoryProjection($db))->apply(1,['provider'=>'n11','lineKey'=>hash('sha256','order-line'),
        'productKey'=>$key,'orderNumber'=>'ORDER-A','placedAt'=>'2026-01-02T00:00:00Z',
        'ordered'=>1,'cancelled'=>0,'returned'=>0,'invoiceCents'=>10000],1);
    return $key;
}

if(($argv[1]??null)==='worker'){
    $db=new Database(['dsn'=>'sqlite:'.$argv[2]]);
    echo "ready\n";
    fflush(STDOUT);
    if(trim((string)fgets(STDIN))!=='start')exit(1);
    for($attempt=0;;$attempt++){
        try{syncFixture($db);break;}
        catch(PDOException $error){
            // SQLite WAL readers can lose a write race. Replay the entire input.
            if($attempt>=5||((int)($error->errorInfo[1]??0)&255)!==5)throw $error;
            usleep(20000);
        }
    }
    exit;
}

$path=tempnam(sys_get_temp_dir(),'omnigo-replay-');
if($path===false)throw new RuntimeException('Test veritabanı oluşturulamadı.');
$workers=[];
try{
    $db=new Database(['dsn'=>'sqlite:'.$path]);
    $db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));
    InventorySchema::install($db);
    $db->run("INSERT INTO companies VALUES(1,'Vizyona'),(2,'Diğer')");
    for($i=0;$i<2;$i++){
        $process=proc_open([PHP_BINARY,__FILE__,'worker',$path],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
        if(!is_resource($process))throw new RuntimeException('Test süreci başlatılamadı.');
        $workers[]=[$process,$pipes];
        check(trim((string)fgets($pipes[1]))==='ready','İşçi hazır olmalı.');
    }
    foreach($workers as [,$pipes])fwrite($pipes[0],"start\n");
    foreach($workers as [$process,$pipes]){
        fclose($pipes[0]);
        $errors=stream_get_contents($pipes[2]);
        fclose($pipes[1]);fclose($pipes[2]);
        check(proc_close($process)===0,$errors);
    }
    $key=syncFixture($db);
    $history=$db->all('SELECT * FROM inventory_balances');
    check(count($history)===1&&(int)$history[0]['consumed']===1,'Üç aktarım tek sipariş satırı bırakmalı.');
    $catalog=new InventoryCatalog($db);
    $listing=['id'=>'offer-b','title'=>'Örnek model','sku'=>'MODEL-A','barcode'=>'4006381333931','quantity'=>14];
    check($catalog->ingest(1,'Hepsiburada',$listing)===$key,'İki kanal tek kartta olmalı.');
    $renamed=array_replace($listing,['sku'=>'MODEL-B']);
    foreach([1,2,3] as $attempt)check($catalog->ingestReplay(1,'Hepsiburada',$renamed)===$key,'Kod değişikliği tekrarında kart korunmalı.');
    check($catalog->ingest(1,'Pazarama',array_replace($renamed,['id'=>'offer-c']))===$key,'Yeni kanal güncel kodla aynı karta bağlanmalı.');
    check((new InventoryOrderProduct($db))->resolve(1,['provider'=>'Hepsiburada','sku'=>'MODEL-B'])===$key,'Yeni sipariş doğru karta gitmeli.');
    $read=new Omnigo\InventoryRead($db);
    check($read->listing(1,filter:'all')['total']===1,'Stok Kartları listesinde tek ürün görünmeli.');
    try{
        $catalog->ingest(1,'Hepsiburada',array_replace($renamed,['sku'=>'REUSED','barcode'=>'5901234123457']));
        throw new RuntimeException('Farklı barkod aynı ilana bağlandı.');
    }catch(DomainException $expected){}
    $other=$catalog->ingest(2,'n11',$listing);
    check($catalog->ingest(2,'n11',$renamed)!==$other,'Diğer mağazanın mevcut kimlik davranışı korunmalı.');
    check($db->all('SELECT * FROM inventory_balances')===$history,'Geçmiş sipariş aynen korunmalı.');
    foreach(['inventory_products'=>1,'inventory_listings'=>3,'inventory_ledger'=>0] as $table=>$expected)
        check((int)$db->one("SELECT COUNT(*) n FROM $table WHERE company_id=1")['n']===$expected,$table.' sayısı korunmalı.');
    echo "İki eşzamanlı süreç, tekrar, kod değişikliği ve yeni kanal: 1 kart, 3 ilan, 1 sipariş satırı, 0 ilave stok hareketi.\n";
    $barcode='5901234123457';
    $offer=['id'=>$barcode,'barcode'=>$barcode,'sku'=>'SHARED','title'=>'Example','quantity'=>4];
    $shared=$catalog->ingest(1,'Pazarama',$offer);
    $target=$catalog->ingest(1,'n11',array_replace($offer,['id'=>'target','sku'=>'ORIGINAL']));
    $otherOffer=array_replace($offer,['id'=>'9780306406157','barcode'=>'9780306406157','quantity'=>2]);
    $catalog->ingest(1,'Pazarama',$otherOffer);
    $profile=['inventoryStockCodeIdentity'=>['pazaramaOffers'=>[hash('sha256',$barcode)=>['sku'=>'SHARED','barcode'=>$barcode,'target'=>$target]]]];
    $db->run('INSERT INTO company_profiles(company_id,payload,version) VALUES(1,?,1) ON CONFLICT(company_id) DO UPDATE SET payload=excluded.payload',[json_encode($profile,JSON_THROW_ON_ERROR)]);
    foreach([1,2] as $pass){
        check($catalog->ingestReplay(1,'Pazarama',$offer)===$target,'Bound barcode must retain its target.');
        check($catalog->ingestReplay(1,'Pazarama',$otherOffer)===$shared,'Sibling with the same SKU must retain its own target.');
    }
    $line=['provider'=>'Pazarama','sellerStockCode'=>'SHARED','sku'=>$barcode];
    check((new InventoryOrderProduct($db))->resolve(1,$line)===$target,'A new barcode order must use the bound card.');
    check($db->all('SELECT * FROM inventory_balances')===$history,'Binding must preserve order history.');
    check((int)$db->one("SELECT SUM(source_quantity) n FROM inventory_listings WHERE company_id=1 AND provider='Pazarama' AND sku='SHARED'")['n']===6,'Replaying must not add stock.');
    $koctas=array_replace($offer,['id'=>'merchant-offer']);
    $catalog->ingest(1,'Koçtaş',$koctas);
    $row=$db->one('SELECT evidence FROM inventory_listings WHERE company_id=1 AND provider=? AND remote_id=?',['Koçtaş',$koctas['id']]);
    $ev=json_decode($row['evidence'],true,32,JSON_THROW_ON_ERROR);
    $ev['verifiedOfferCard']=['target'=>$target,'sku'=>$koctas['sku'],'barcode'=>$barcode];
    $db->run('UPDATE inventory_listings SET product_key=?,evidence=? WHERE company_id=1 AND provider=? AND remote_id=?',[$target,json_encode($ev,JSON_THROW_ON_ERROR),'Koçtaş',$koctas['id']]);
    foreach([1,2] as $pass)check($catalog->ingestReplay(1,'Koçtaş',$koctas)===$target,'Verified Koçtaş listing must survive replay.');
    check((new InventoryOrderProduct($db))->resolve(1,['provider'=>'Koçtaş','sku'=>'SHARED'])===$target,'Koçtaş order must use its verified listing.');
    $n11=['id'=>'825763174','sku'=>'BARKOD-42','title'=>'Model 42','quantity'=>1];
    $alias=$catalog->ingest(1,'n11',$n11);
    check($alias!==$target,'The n11 offer originally has its own SKU card.');
    $row=$db->one("SELECT evidence FROM inventory_listings WHERE company_id=1 AND provider='n11' AND remote_id=?",[$n11['id']]);
    $ev=json_decode($row['evidence'],true,32,JSON_THROW_ON_ERROR);
    $ev['verifiedOfferCard']=['target'=>$target,'sku'=>$n11['sku'],'barcode'=>'','sourceBarcode'=>''];
    $db->run("UPDATE inventory_listings SET product_key=?,evidence=? WHERE company_id=1 AND provider='n11' AND remote_id=?",
        [$target,json_encode($ev,JSON_THROW_ON_ERROR),$n11['id']]);
    check($catalog->ingestReplay(1,'n11',$n11)===$target,'A verified n11 offer retains the canonical card when its SKU remains the same.');
    try{
        $catalog->ingestReplay(1,'n11',[...$n11,'barcode'=>'DIFFERENT-42']);
        throw new RuntimeException('An offer with a different barcode reused the n11 binding.');
    }catch(\Omnigo\CatalogIdentityConflict){}
    check($db->all('SELECT * FROM inventory_balances')===$history,'History must survive Koçtaş replay.');
    $idefix=['id'=>'POOL-42','barcode'=>'POOL-42','sku'=>'MODEL-42','model'=>'MODEL-42','title'=>'Model 42','quantity'=>3];
    $card=$catalog->ingest(1,'idefix',$idefix);
    $db->run("UPDATE inventory_listings SET sku='POOL-42' WHERE company_id=1 AND provider='idefix' AND remote_id='POOL-42'");
    $lookup=fn()=>$db->one("SELECT sku,product_key,source_quantity FROM inventory_listings WHERE company_id=1 AND provider='idefix' AND remote_id='POOL-42'");
    $before=$lookup();
    $catalog->observe(1,'idefix',array_replace($idefix,['title'=>'Other variant','quantity'=>8]));
    check($lookup()===$before,'A different variant cannot recover the legacy pool SKU.');
    foreach([1,2] as $pass)$catalog->observe(1,'idefix',$idefix);
    check($lookup()===['sku'=>'MODEL-42','product_key'=>$card,'source_quantity'=>3],'Exact live pool, model and card identity recover the existing SKU.');
    check(!$db->one("SELECT 1 FROM inventory_change_events WHERE company_id=1 AND state='catalog_review' AND product_key=?",[$card]),
        'The corroborated listing should clear the open review.');
    check($db->all('SELECT * FROM inventory_balances')===$history,'Catalogue correction must preserve historical sales.');
}finally{
    foreach($workers as [$process,$pipes]){
        foreach($pipes as $pipe)if(is_resource($pipe))fclose($pipe);
        if(is_resource($process)){proc_terminate($process);proc_close($process);}
    }
    unset($catalog,$read,$lookup,$db);
    foreach([$path,$path.'-wal',$path.'-shm'] as $file)if(is_file($file))unlink($file);
}

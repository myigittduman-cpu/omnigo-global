<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';

use Omnigo\{ActiveMarketplaceListingTargets,Database,InventoryCommonStock,InventorySchema,MarketplaceStockSchema};

function checkPazaramaZero(bool $condition,string $message):void
{
    if(!$condition)throw new RuntimeException($message);
}

$db=new Database(['dsn'=>'sqlite::memory:']);
$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));
InventorySchema::install($db);
InventoryCommonStock::install($db);
MarketplaceStockSchema::install($db);
$db->run("INSERT INTO companies VALUES(4,'FIESTA ANKASTRE'),(2,'TERZİOĞLU SHOP')");
$resolver=new ActiveMarketplaceListingTargets($db);
$now=time();
$stamp=static fn(int $seconds):string=>gmdate('Y-m-d\TH:i:s\Z',$now-$seconds);
$cutoffs=['Pazarama'=>$stamp(180),'n11'=>$stamp(180)];
$sku='FA-EXACT-01';
$card=hash('sha256','primary');
$other=hash('sha256','other');
$barcode='8690000000012';
$sibling='8690000000029';
$third='8690000000036';
$addCard=static function(int $company,string $key,string $code,string $ean)use($db,$stamp):void{
    $db->run("INSERT INTO inventory_products(company_id,product_key,title,sku,barcode,image_url,updated)
        VALUES(?,?,'Fixture',?,?,'',?)",[$company,$key,$code,$ean,$stamp(50)]);
};
$addListing=static function(int $company,string $key,string $code,string $ean,int $quantity,string $channel='Pazarama')use($db,$stamp):void{
    $evidence=['identityVerified'=>true,'skuConfirmed'=>1,'sourceBarcode'=>$ean,'barcode'=>$ean,
        'saleActive'=>1,'pazaramaSaleCheckedAt'=>$stamp(50)];
    $db->run('INSERT INTO inventory_listings(company_id,provider,listing_key,remote_id,product_key,sku,evidence,source_quantity,observed_at)
        VALUES(?,?,?,?,?,?,?,?,?)',[$company,$channel,hash('sha256',$ean),$ean,$key,$code,json_encode($evidence,JSON_THROW_ON_ERROR),$quantity,$stamp(30)]);
};
foreach([4,2] as $company){
    $addCard($company,$card,$sku,$barcode);
    $addListing($company,$card,$sku,$barcode,5);
    $addListing($company,$card,$sku,$sibling,0);
}
$rows=static fn(int $company=4):array=>$db->all("SELECT l.*,p.product_key AS local_product,p.sku AS card_sku,p.product_key AS card_key
    FROM inventory_listings l JOIN inventory_products p ON p.company_id=l.company_id AND p.product_key=l.product_key
    WHERE l.company_id=? ORDER BY l.remote_id DESC",[$company]);
$resolve=static fn(int $company=4,bool $scoped=true,bool $automatic=false,bool $confirmed=true):array=>
    $resolver->forRows($company,$rows($company),$cutoffs,$scoped,$automatic,$confirmed);
$isolated=static function(callable $test)use($db):void{
    $db->pdo->beginTransaction();
    try{$test();}finally{$db->pdo->rollBack();}
};
$blocked=static function(string $message,callable $mutate)use($isolated,$resolve):void{
    $isolated(static function()use($message,$mutate,$resolve){
        $mutate();
        checkPazaramaZero($resolve()===[],$message);
    });
};
$pending=static function(string $ean,string $state)use($db,$card,$sku,$stamp):void{
    $db->run("INSERT INTO marketplace_stock_requests(company_id,request_id,product_key,listing_key,sku,remote_id,
        quantity,source_quantity,connection_version,request_hash,state,actor_id,created,updated)
        VALUES(4,'pilot:pazarama:prior',?,?,?,?,0,5,1,'fixture',?,1,?,?)",
        [$card,hash('sha256',$ean),$sku,$ean,$state,$stamp(20),$stamp(10)]);
};

checkPazaramaZero($resolver->forRows(4,$rows(),$cutoffs,true)===[],'Default writes cannot resolve ambiguous SKUs.');
checkPazaramaZero($resolve(confirmed:false)===[],'Explicit confirmation is required.');
checkPazaramaZero($resolve(automatic:true)===[],'Automatic stock must not use the manual exception.');
checkPazaramaZero($resolve(scoped:false)===[],'An unscoped transfer cannot use the exception.');
checkPazaramaZero($resolve(2)===[],'A different marketplace-managed store stays blocked.');
checkPazaramaZero($resolver->forRows(4,$rows(),[],true,false,true)===[],'No verified catalogue cutoff.');
$blocked('A different marketplace stays blocked.',fn()=>$db->run("UPDATE inventory_listings SET provider='n11' WHERE company_id=4"));
$blocked('Two positive quantities.',fn()=>$db->run("UPDATE inventory_listings SET source_quantity=2 WHERE company_id=4 AND remote_id=?",[$sibling]));
$blocked('No positive quantity.',fn()=>$db->run('UPDATE inventory_listings SET source_quantity=0 WHERE company_id=4'));
$blocked('Missing sibling quantity.',fn()=>$db->run('UPDATE inventory_listings SET source_quantity=NULL WHERE company_id=4 AND remote_id=?',[$sibling]));
$blocked('Only the other barcode has stock.',fn()=>$db->run('UPDATE inventory_listings SET source_quantity=5-source_quantity WHERE company_id=4'));
$blocked('Another active listing shares the SKU.',fn()=>$addListing(4,$card,$sku,$third,0));
$blocked('An active offer on a different card shares the SKU.',static function()use($addCard,$addListing,$other,$third,$sku){
    $addCard(4,$other,$sku,$third);
    $addListing(4,$other,$sku,$third,0);
});
$blocked('SKU split across cards.',static function()use($db,$addCard,$other,$sku,$sibling){
    $addCard(4,$other,$sku,$sibling);
    $db->run('UPDATE inventory_listings SET product_key=? WHERE company_id=4 AND remote_id=?',[$other,$sibling]);
});
$blocked('Wrong card SKU.',fn()=>$db->run('UPDATE inventory_products SET sku=? WHERE company_id=4',[strtolower($sku)]));
$blocked('Wrong card barcode.',fn()=>$db->run('UPDATE inventory_products SET barcode=? WHERE company_id=4',[$third]));
$blocked('Pending sibling.',fn()=>$pending($sibling,'queued'));
$blocked('Unresolved sibling.',fn()=>$pending($sibling,'uncertain'));
foreach([$barcode,$sibling] as $ean){
    $isolated(static function()use($db,$rows,$addCard,$addListing,$other,$third,$ean,$resolver,$cutoffs){
        $pair=$rows();
        $addCard(4,$other,'OTHER-SKU',$ean);
        $addListing(4,$other,'OTHER-SKU',$third,1);
        // Simulate a conflicting older listing identity outside the selected card.
        $db->run('UPDATE inventory_listings SET remote_id=?,evidence=JSON_SET(evidence,\'$.sourceBarcode\',?)
            WHERE company_id=4 AND product_key=?',[$ean,$ean,$other]);
        checkPazaramaZero($resolver->forRows(4,$pair,$cutoffs,true,false,true)===[],
            "Conflicting active barcode $ean on another card.");
    });
    $blocked('Unverified listing key.',fn()=>$db->run('UPDATE inventory_listings SET listing_key=? WHERE company_id=4 AND remote_id=?',[hash('sha256','wrong'),$ean]));
    $blocked('Future observation.',fn()=>$db->run('UPDATE inventory_listings SET observed_at=? WHERE company_id=4 AND remote_id=?',[$stamp(-600),$ean]));
    $blocked('Invalid offer evidence.',fn()=>$db->run('UPDATE inventory_listings SET evidence=? WHERE company_id=4 AND remote_id=?',['{',$ean]));
    foreach([
        ['identityVerified',false],['identityVerified',null],['skuConfirmed',0],['skuConfirmed',null],
        ['sourceBarcode',$third],['sourceBarcode',null],['pazaramaSaleCheckedAt',$stamp(600)],
        ['pazaramaSaleCheckedAt',$stamp(10)],['pazaramaSaleCheckedAt',null],['pazaramaSaleCheckedAt','invalid'],
        ['saleActive',0],['saleActive',false],
    ] as [$field,$value]){
        $blocked("Invalid $field on $ean.",static function()use($db,$ean,$field,$value){
            $where=' WHERE company_id=4 AND remote_id=?';
            $evidence=json_decode($db->one('SELECT evidence FROM inventory_listings'.$where,[$ean])['evidence'],true,16,JSON_THROW_ON_ERROR);
            if($value===null)unset($evidence[$field]);else $evidence[$field]=$value;
            $db->run('UPDATE inventory_listings SET evidence=?'.$where,[json_encode($evidence,JSON_THROW_ON_ERROR),$ean]);
        });
    }
}

$expectTarget=static function(array $targets)use($card,$sku,$barcode):void{
    checkPazaramaZero(count($targets)===1,'Expected only the exact positive Pazarama listing.');
    $target=reset($targets);
    checkPazaramaZero($target['provider']==='Pazarama'&&$target['productKey']===$card&&$target['sku']===$sku
        &&$target['remoteId']===$barcode&&$target['key']===hash('sha256',$barcode)&&$target['quantity']===5
        &&$target['requestId']===null,'The exact listing and source quantity must be preserved.');
};
$expectTarget($resolve());
$expectTarget($resolver->forRows(4,array_reverse($rows()),$cutoffs,true,false,true));
$isolated(static function()use($db,$expectTarget,$resolve){
    // A general catalogue observation may keep only the verified approved-offer timestamp.
    $db->run("UPDATE inventory_listings SET evidence=JSON_REMOVE(evidence,'$.saleActive') WHERE company_id=4");
    $expectTarget($resolve());
});
$isolated(static function()use($addCard,$other,$barcode,$expectTarget,$resolve){
    // A barcode-only card with no offers must not replace the exact SKU match.
    $addCard(4,$other,$barcode,$barcode);
    $expectTarget($resolve());
});
$isolated(static function()use($db,$sibling,$expectTarget,$resolve){
    $db->run('DELETE FROM inventory_listings WHERE company_id=4 AND remote_id=?',[$sibling]);
    $expectTarget($resolve(confirmed:false));
});
$isolated(static function()use($pending,$barcode,$resolve){
    $pending($barcode,'uncertain');
    $targets=$resolve();
    checkPazaramaZero($targets===[]||(count($targets)===1&&reset($targets)['requestId']==='pilot:pazarama:prior'),
        'An uncertain request cannot become a new write.');
});
echo "Pazarama confirmed zero target OK\n";

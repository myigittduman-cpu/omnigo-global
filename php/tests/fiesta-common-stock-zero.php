<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
require __DIR__.'/support/MarketplaceStockPilotFixture.php';

use Omnigo\{IntegrationVault,InventoryCommonStock,InventoryCommonStockDispatch,InventoryProjection,
    MarketplaceListingTransfers,MarketplaceListingTransferWorker,MarketplaceStockPilot,MarketplaceStockSchema,OrderNotificationSchema};

function requireSellout(bool $ok,string $message):void
{
    if(!$ok)throw new RuntimeException($message);
}

function selloutCase(string $company,int $remaining,int $peer,bool $stale=false,bool $confirmed=true):array
{
    $fixture=new MarketplaceStockPilotFixture();
    $db=$fixture->db;
    $db->run('UPDATE companies SET name=? WHERE id=2',[$company]);
    MarketplaceStockSchema::installAccess($db);
    OrderNotificationSchema::install($db);
    $db->run('INSERT INTO marketplace_model_access VALUES(2,1)');
    MarketplaceListingTransfers::install($db);
    $card=$fixture->inputs['hepsiburada']['productKey'];
    $db->run('UPDATE inventory_listings SET product_key=? WHERE company_id=2',[$card]);
    $key=tempnam(sys_get_temp_dir(),'sellout-vault-');
    if(!$key)throw new RuntimeException('Temporary test vault unavailable.');
    try{
        if(file_put_contents($key,random_bytes(32))!==32)throw new RuntimeException('Test key unavailable.');
        $vault=new IntegrationVault($db,$key);
        foreach($fixture->gateways as $code=>$gateway){
            $gateway->receiptStatus='done';
            $vault->save(2,['enabled'=>true],$code);
        }
        $db->run("UPDATE records SET updated=? WHERE company_id=2 AND kind LIKE 'integration_%'",[gmdate('c',time()-300)]);
        $common=new InventoryCommonStock($db);
        $dispatch=new InventoryCommonStockDispatch($db,$vault);
        $worker=new MarketplaceListingTransferWorker($db,MarketplaceStockPilot::load());
        requireSellout($common->confirmReference(2,$card,5,$common->revision(null)),'Start with a verified shared quantity.');
        $observe=static function(string $channel,int $amount)use($db,$fixture):void{
            $fixture->gateways[$channel]->quantity=$amount;
            $db->run('UPDATE inventory_listings SET source_quantity=?,observed_at=? WHERE company_id=2 AND remote_id=?',
                [$amount,gmdate('c'),'source-'.$channel]);
        };
        $observe('trendyol',$peer);
        $observe('n11',$remaining);
        requireSellout(!$dispatch->tick(),'An isolated status or stock change is not a sale.');
        $order=['provider'=>'n11','lineKey'=>str_repeat('a',64),'productKey'=>$card,'orderNumber'=>'SAMPLE-ZERO',
            'placedAt'=>gmdate('c'),'ordered'=>5-$remaining,'cancelled'=>0,'returned'=>0];
        $projection=new InventoryProjection($db);
        $projection->apply(2,$order,1);
        $db->run('UPDATE '.InventoryCommonStock::TABLE.' SET observed_after=?,next_run=0 WHERE company_id=2',[time()-2]);
        if(!$confirmed)$observe('n11',1);
        if($stale)$db->run("UPDATE inventory_catalog_jobs SET last_success=? WHERE provider='trendyol'",[gmdate('c',time()-3600)]);
        requireSellout($dispatch->tick(),'The new revision must be evaluated.');
        $plan=(new MarketplaceListingTransfers($db,$vault))->latest(2,$card);
        if($plan['requestId']===null)return [];
        $changes=$plan['changes'];
        foreach($changes as $name=>$change)requireSellout($change===['quantity'=>0,'priceCents'=>null],'Only stock can be sent.');
        requireSellout($worker->tick(),'Fan out to the existing stock queue.');
        $jobs=$db->all('SELECT quantity FROM marketplace_stock_requests WHERE company_id=2');
        requireSellout(count($jobs)===count($changes),'Exactly one job per eligible peer in this fixture.');
        foreach($jobs as $job){
            requireSellout((int)$job['quantity']===0,'A nonzero quantity was queued.');
            $fixture->tick();
            $fixture->tick();
        }
        foreach($fixture->gateways as $code=>$gateway){
            $sent=isset($changes[Omnigo\MarketplaceStockJob::CHANNELS[$code]]);
            requireSellout($gateway->posts===(int)$sent&&(!$sent||$gateway->quantity===0),'Unexpected write on '.$code);
        }
        $db->run('UPDATE marketplace_listing_transfers SET due=0');
        $worker->tick();
        $projection->apply(2,$order,2);
        $db->run('UPDATE '.InventoryCommonStock::TABLE.' SET next_run=0 WHERE company_id=2 AND next_run<>?',[PHP_INT_MAX]);
        $dispatch->tick();
        requireSellout((int)$db->one('SELECT COUNT(*) n FROM marketplace_listing_transfers')['n']===1,'Duplicate sale replayed.');
        $names=array_keys($changes);sort($names);
        return $names;
    }finally{unlink($key);}
}

$fiesta='FIESTA ANKASTRE';
requireSellout(selloutCase($fiesta,0,7)===['Hepsiburada','Trendyol'],'Different matched stock must not prevent a verified sellout.');
requireSellout(selloutCase($fiesta,0,5)===['Hepsiburada','Trendyol'],'Matching quantities must also be stopped.');
requireSellout(selloutCase($fiesta,0,0)===['Hepsiburada'],'Already zero must not be sent again.');
requireSellout(selloutCase($fiesta,0,7,true)===['Hepsiburada'],'No write to an unverified channel.');
requireSellout(selloutCase($fiesta,0,7,false,false)===[],'The sale must be corroborated by its source.');
requireSellout(selloutCase($fiesta,1,7)===[],'A positive target still requires consistent peers.');
requireSellout(selloutCase('TERZİOĞLU SHOP',0,7)===[],'Other companies keep their discrepancy policy.');
echo "Fiesta zero shared stock dispatch, readback and isolation passed.\n";

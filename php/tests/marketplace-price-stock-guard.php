<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
require __DIR__.'/support/MarketplaceStockPilotFixture.php';
use Omnigo\{MarketplacePriceQueue,MarketplacePriceWorker,MarketplaceStockFailure,MarketplaceStockPilot,MarketplaceStockSchema};

function checkStockGuard(bool $ok,string $reason):void
{
    if(!$ok)throw new RuntimeException($reason);
}

foreach(['sale','stable','increase','closed','unknown','storage','other','lost','missing','wrong-sku'] as $scenario){
    $fixture=new MarketplaceStockPilotFixture();
    $db=$fixture->db;
    MarketplaceStockSchema::installAccess($db);
    $db->run('INSERT INTO marketplace_model_access VALUES(2,1)');
    if($scenario!=='other')$db->run("UPDATE companies SET name='FIESTA ANKASTRE' WHERE id=2");
    $card=$fixture->inputs['n11'];
    $queue=new MarketplacePriceQueue($db);
    $id='price-protection-'.$scenario;
    $queue->add(2,['productKey'=>$card['productKey'],'requestId'=>$id,'confirmed'=>true,'priceCents'=>12345],$fixture->actor);
    $prefs=fn()=>$db->all('SELECT preference_key,preference_value FROM application_preferences ORDER BY preference_key');
    $initial=$prefs();
    $gateway=new class {
        public ?int $quantity=7;
        public int $posts=0,$price=9900;
        public bool $lost=false,$wrong=false;
        public function read(array $config,string $sku,int $deadline):array
        {
            return ['merchantSku'=>$this->wrong?'OTHER':$sku,'remoteIds'=>['source-n11'],'quantity'=>$this->quantity,
                'salePriceCents'=>$this->price,'saleActive'=>$this->quantity!==0];
        }
        public function submitPrice(array $config,array $listing,int $price,int $deadline):string
        {
            $this->posts++;
            $this->price=$price;
            if($this->lost)throw new MarketplaceStockFailure(uncertain:true);
            return 'receipt-1';
        }
    };
    // Recreate the worker between the external call and each subsequent read.
    $step=function()use($db,$gateway,$queue,$id){
        $worker=new MarketplacePriceWorker($db,MarketplaceStockPilot::load(),fn()=>[],fn()=>$gateway);
        $db->run('UPDATE marketplace_price_jobs SET due=0');
        checkStockGuard($worker->tick(time()+15),'No job to process');
        return $queue->results(2,$id)[0];
    };
    if($scenario==='unknown')$gateway->quantity=null;
    if($scenario==='storage')$db->run("CREATE TRIGGER prevent_snapshot BEFORE INSERT ON application_preferences BEGIN SELECT RAISE(ABORT,'storage unavailable'); END");
    $gateway->lost=$scenario==='lost';
    $submitted=$step();
    if(in_array($scenario,['unknown','storage'],true)){
        checkStockGuard($submitted['state']==='failed'&&$gateway->posts===0&&$prefs()===$initial,'No write without a durable live stock snapshot');
        continue;
    }
    checkStockGuard($submitted['state']==='checking'&&$gateway->posts===1,'Expected one price write');
    checkStockGuard(count($prefs())===count($initial)+($scenario==='other'?0:1),'Only Fiesta keeps a price guard');
    $gateway->quantity=match($scenario){'stable'=>7,'increase'=>8,'closed'=>0,'missing'=>null,default=>6};
    $gateway->wrong=$scenario==='wrong-sku';
    $after=$step();
    $message=$after['message']??'';
    if($scenario==='wrong-sku'){
        checkStockGuard($after['state']==='uncertain'&&!str_contains($message,'adetten'),'Wrong listing compared');
        $gateway->wrong=false;
        $after=$step();
        $message=$after['message']??'';
    }
    if($scenario==='closed'){
        checkStockGuard($after['state']==='uncertain'&&str_contains($message,'7 adetten 0 adede'),'Closed listing lost stock warning');
    }else{
        checkStockGuard($after['state']==='succeeded'&&$prefs()===$initial,'Price not confirmed or temporary snapshot left behind');
        if(in_array($scenario,['other','stable'],true))checkStockGuard($message==='','Unexpected stock warning');
        elseif($scenario==='missing')checkStockGuard(str_contains($message,'karşılaştırılamadı'),'Missing stock was treated as unchanged');
        else checkStockGuard(str_contains($message,"7 adetten {$gateway->quantity} adede")&&str_contains($message,'geri yazılmadı'),'Missing live quantity difference');
    }
    checkStockGuard($gateway->posts===1&&!$db->one('SELECT 1 FROM marketplace_stock_requests'),'Price check issued another write');
    checkStockGuard((int)$db->one('SELECT source_quantity FROM inventory_listings WHERE listing_key=?',[$card['listingKey']])['source_quantity']===5,
        'Price verification overwrote local stock');
}
echo "Fiesta price-only stock protection passed.\n";

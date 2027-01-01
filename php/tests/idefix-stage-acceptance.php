<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
use Omnigo\{IdefixStageAcceptance,IdefixStockGateway,MarketplaceStockFailure};

function assertStage(bool $ok): void
{
    if (!$ok) throw new LogicException('Stage acceptance assertion failed.');
}
function rejectStage(Closure $run): void
{
    try { $run(); } catch (DomainException|MarketplaceStockFailure $exception) { return; }
    throw new LogicException('Unexpected Stage acceptance.');
}
$config = ['environment'=>'stage','vendorId'=>'954','sku'=>'T1','barcode'=>'B1','quantity'=>5,
    'apiKey'=>'test-credential','apiSecret'=>'test-password'];
$state = [];
$writes = 0;
$requests = 0;
$stock = 3;
$price = 12.34;
$pending = true;
$uncertain = false;
$denied = false;
$persist = static function(array $next) use (&$state): void {
    $state = $next;
    assertStage(!str_contains(json_encode($next, JSON_THROW_ON_ERROR), 'test-'));
};
$gateway = new IdefixStockGateway(static function($method, $url, $headers, $body) use (
    &$state, &$writes, &$requests, &$stock, &$price, &$pending, &$uncertain, &$denied
): array {
    ++$requests;
    assertStage(str_starts_with($url,'https://ide-pimapi.idefiks.net/api/connector/catalog/954/'));
    if ($method === 'POST') {
        ++$writes;
        assertStage($state['state'] === 'submitting' && str_ends_with($url,'/inventory-upload'));
        assertStage(json_decode($body,true) === ['items'=>[['barcode'=>'B1','inventoryQuantity'=>5]]]);
        if ($uncertain) return ['status'=>0,'body'=>''];
        $data = ['batchRequestId'=>'b1'];
    } elseif (str_ends_with($url,'/inventory-result/b1')) {
        assertStage($state['state'] === 'polling');
        $data = ['batchRequestId'=>'b1','status'=>$pending?'PENDING':'COMPLETED',
            'items'=>[['barcode'=>'B1','status'=>$denied?'decline':'completed']]];
    } else {
        assertStage($method === 'GET' && str_contains($url,'/inventory/list?barcode=B1'));
        $data = ['totalCount'=>1,'items'=>[['barcode'=>'B1','stockCode'=>'T1','inventoryQuantity'=>$stock,'price'=>$price]]];
    }
    return ['status'=>200,'body'=>json_encode($data,JSON_THROW_ON_ERROR)];
});
$run = static function(array $overrides=[]) use ($config, &$state, $persist, $gateway): array {
    return IdefixStageAcceptance::run($overrides + $config, $state, $persist, $gateway);
};
foreach ([['environment'=>'prod'],['vendorId'=>'3168'],['enabled'=>false],['apiKey'=>''],['quantity'=>-1]] as $bad) {
    rejectStage(fn()=>$run($bad));
}
assertStage($requests === 0);
rejectStage(fn()=>$run(['quantity'=>$stock]));
assertStage($requests === 1 && $writes === 0 && $state === []);
assertStage(IdefixStageAcceptance::hasQuantityChange(['initialQuantity'=>1,'quantity'=>0]));
assertStage(IdefixStageAcceptance::hasQuantityChange(['initialQuantity'=>0,'quantity'=>1]));
assertStage(!IdefixStageAcceptance::hasQuantityChange(['quantity'=>5]));
rejectStage(fn()=>IdefixStageAcceptance::run($config, [], static function(){ throw new DomainException(); }, $gateway));
assertStage($writes === 0);
assertStage($run()['state'] === 'polling');
rejectStage(fn()=>$run(['apiKey'=>'different']));
rejectStage(fn()=>$run(['quantity'=>7]));
$pending = false;
assertStage($run()['state'] === 'readback');
$stock = 5;
assertStage($run()['state'] === 'verified' && $state['salePriceCents'] === 1234);
$before = $requests;
assertStage($run() === $state && $requests === $before && $writes === 1);
$state['initialQuantity'] = 5;
rejectStage($run);
assertStage($requests === $before && $writes === 1);
$stock = 3;
$state = [];
$denied = true;
assertStage($run()['state'] === 'failed');
assertStage($run()['reason'] === 'rejected' && $writes === 2);
$state = [];
$denied = false;
$pending = true;
$run();
$pending = false;
$price = 13.00;
assertStage($run()['reason'] === 'price_changed');
$state = [];
$uncertain = true;
rejectStage($run);
assertStage($run()['state'] === 'submitting' && $writes === 4);
echo "Idefix stage acceptance OK\n";

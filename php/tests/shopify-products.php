<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
use Omnigo\{ShopifyRead,SyncFailure};

$queries=[];
$read=new ShopifyRead('',static function(string $query,array $variables)use(&$queries):array{
    if(str_contains($query,'mutation')||str_contains($query,'locationId'))throw new RuntimeException('Read-only variant query required');
    $queries[]=$variables;
    return ['shop'=>['currencyCode'=>'TRY'],'productVariants'=>[
        'pageInfo'=>['hasNextPage'=>$variables['after']===null,'endCursor'=>'next'],
        'nodes'=>[['displayName'=>'Test','barcode'=>'00123','sku'=>'SKU2','price'=>'17.30','inventoryQuantity'=>0,'product'=>['status'=>'ACTIVE']]],
    ]];
});
$first=$read->workspaceProducts(null,'');
$second=$read->workspaceProducts($first['next'],'Test "A"');
if($queries[0]['filter']!==null||$queries[1]['after']!=='next'||!str_contains($queries[1]['filter'],'\"A\"'))throw new RuntimeException('Search and pagination');
if($first['currency']!=='TRY'||$second['next']!==null||$first['items'][0]['barcode']!=='00123'||$first['items'][0]['quantity']!==0)throw new RuntimeException('Variant mapping');
try{
    (new ShopifyRead('',static fn()=>[]))->workspaceProducts(null,'');
    throw new RuntimeException('Incomplete page accepted');
}catch(SyncFailure $error){
    if($error->httpStatus!==502)throw $error;
}
echo "Shopify read-only products OK.\n";

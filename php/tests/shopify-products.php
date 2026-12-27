<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
use Omnigo\{ShopifyRead,SyncFailure};

$queries=[];
$read=new ShopifyRead('',static function(string $query,array $variables)use(&$queries):array{
    if(!str_contains($query,'inventoryItem{tracked}')||str_contains($query,'mutation')||str_contains($query,'locationId'))throw new RuntimeException('Read-only variant query required');
    $queries[]=$variables;
    return ['shop'=>['currencyCode'=>'TRY'],'productVariants'=>[
        'pageInfo'=>['hasNextPage'=>$variables['after']===null,'endCursor'=>'next'],
        'nodes'=>[['displayName'=>'Test','barcode'=>'00123','sku'=>'SKU2','price'=>'17.30','inventoryQuantity'=>0,'inventoryItem'=>['tracked'=>true],'product'=>['status'=>'ACTIVE']]],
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
$page=['shop'=>['currencyCode'=>'TRY'],'productVariants'=>[
    'nodes'=>[
        ['displayName'=>'Untracked','inventoryItem'=>['tracked'=>false],'inventoryQuantity'=>0],
        ['displayName'=>'Backordered','inventoryItem'=>['tracked'=>true],'inventoryQuantity'=>-2],
        ['displayName'=>'Unknown','inventoryQuantity'=>20],
    ],
    'pageInfo'=>['hasNextPage'=>false],
]];
$result=(new ShopifyRead('',static fn()=>$page))->workspaceProducts(null,'');
if(array_column($result['items'],'quantity')!==[null,-2,null])throw new RuntimeException('Unknown stock treated as a count');
foreach(['duplicate','empty','too-long','invalid-count'] as $case){
    $invalid=$page;
    $invalid['productVariants']['pageInfo']=['hasNextPage'=>true,'endCursor'=>$case==='too-long'?str_repeat('a',2049):'next'];
    if($case==='empty')$invalid['productVariants']['nodes']=[];
    if($case==='invalid-count')$invalid['productVariants']['nodes'][1]['inventoryQuantity']=true;
    try{
        (new ShopifyRead('',static fn()=>$invalid))->workspaceProducts($case==='duplicate'?'next':null,'');
        throw new RuntimeException('Invalid response accepted: '.$case);
    }catch(SyncFailure $error){
        if($error->httpStatus!==502)throw $error;
    }
}
echo "Shopify read-only products OK.\n";

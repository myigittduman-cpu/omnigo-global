<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';

use Omnigo\{AccountSettingsSchema,Database,InventorySchema,KoctasOfferGrant,MarketplacePublicationAccess,
    MarketplacePublicationQueue,MarketplaceStockFailure,StockGatewayHttp};

function checkKoctasGrant(bool $condition,string $message):void
{
    if(!$condition)throw new RuntimeException($message);
}

function rejectKoctasGrant(Closure $operation,string $case):void
{
    try{$operation();}catch(DomainException|InvalidArgumentException|MarketplaceStockFailure){return;}
    throw new RuntimeException('Unexpected Koctas grant for '.$case);
}

$db=new Database(['dsn'=>'sqlite::memory:']);
$schema=file_get_contents(__DIR__.'/schema.sqlite.sql');
if($schema===false)throw new RuntimeException('Schema unavailable.');
$db->pdo->exec($schema);
InventorySchema::install($db);
AccountSettingsSchema::install($db);
$db->run("INSERT INTO companies VALUES(1,'FIESTA ANKASTRE'),(2,'TERZİOĞLU SHOP')");
$db->run("INSERT INTO users VALUES(1,'owner@example.test','Admin','x','admin',NULL),
    (2,'client@example.test','Client','x','client',1),(3,'other@example.test','Other','x','admin',NULL)");
foreach([1,2] as $company)$db->run("INSERT INTO records(company_id,kind,payload,version,updated)
    VALUES(?,'integration_koctas','{}',1,?)",[$company,gmdate('c')]);

$config=['enabled'=>true,'environment'=>'production','shopId'=>'42','apiKey'=>'00000000-0000-4000-8000-000000000042'];
$audit=['receipt'=>'123','size'=>1,'owner'=>'42','actor'=>1,'version'=>1,'pairs'=>[['MODEL-1','5000000001',2,12550]]];
$record=static function(array $data,int $company=1,int $actor=1)use($db):void{
    $db->run("INSERT INTO audit(user_id,company_id,action,after_value,created) VALUES(?,?,'fiesta.offer201.koc-receipt',?,?)",
        [$actor,$company,json_encode($data,JSON_THROW_ON_ERROR),gmdate('c')]);
};
$account=['shop_id'=>42,'shop_state'=>'OPEN','currency_iso_code'=>'TRY'];
$import=['import_id'=>123,'status'=>'COMPLETE','lines_read'=>1,'lines_in_success'=>1,'offer_inserted'=>1,
    'lines_in_error'=>0,'lines_in_pending'=>0,'offer_updated'=>0,'offer_deleted'=>0,'has_error_report'=>false];
$offer=['shop_sku'=>'MODEL-1','product_sku'=>'5000000001','currency_iso_code'=>'TRY','price'=>125.50,'quantity'=>2,
    'active'=>true,'product_references'=>[['reference_type'=>'EAN','reference'=>'4006381333931']]];
$replies=['/api/account'=>$account,'/api/offers/imports/123'=>$import,'/api/offers'=>['offers'=>[$offer],'total_count'=>1]];
$responses=$replies;
$reads=[];
$http=new StockGatewayHttp(static function(string $method,string $url,array $headers,?string $body)use(&$responses,&$reads,$config):array{
    checkKoctasGrant($method==='GET'&&$body===null&&parse_url($url,PHP_URL_HOST)==='koctas.mirakl.net',
        'Grant verification must be read-only and limited to Koctas.');
    checkKoctasGrant(in_array('Authorization: '.$config['apiKey'],$headers,true),'Missing seller credentials.');
    parse_str((string)parse_url($url,PHP_URL_QUERY),$query);
    $path=parse_url($url,PHP_URL_PATH);
    checkKoctasGrant(isset($responses[$path])&&($query['shop_id']??null)==='42','Unexpected seller or endpoint.');
    if($path==='/api/offers')checkKoctasGrant(($query['sku']??null)==='MODEL-1','Only inspect the recorded seller SKU.');
    $reads[]=$path;
    return ['status'=>200,'body'=>json_encode($responses[$path],JSON_THROW_ON_ERROR)];
},static function(int $deadline,bool $writes,Closure $send):array{
    checkKoctasGrant(!$writes&&$deadline>time(),'The verification gate must never request write access.');
    return $send();
});
$verify=static fn(int $company=1,int $actor=1,int $version=1,array $change=[]):array=>
    KoctasOfferGrant::verify($db,$company,$actor,$version,array_replace($config,$change),time()+20,$http);
$queue=new MarketplacePublicationQueue($db,static fn(int $company,string $provider):array=>$config);
checkKoctasGrant($queue->connectionStatus(1,'koctas')!==null,'A saved connection alone is not publication permission.');
$record($audit,company:2);
rejectKoctasGrant($verify,'receipt from another store');
$record($audit);
foreach([[2],[1,2],[1,3],[1,1,2]] as $args)rejectKoctasGrant(static fn()=>$verify(...$args),'store, actor or version');
foreach([['enabled'=>false],['environment'=>'stage'],['shopId'=>'43']] as $change)
    rejectKoctasGrant(static fn()=>$verify(change:$change),'connection '.key($change));
$db->run('INSERT INTO account_controls(user_id,active) VALUES(1,0)');
rejectKoctasGrant($verify,'inactive administrator');
$db->run('UPDATE account_controls SET active=1 WHERE user_id=1');
$record($audit,actor:3);
rejectKoctasGrant($verify,'audit user mismatch');
// A newer, invalid receipt must never fall back to an older successful import.
foreach([['receipt'=>'0'],['receipt'=>'123/other'],['receipt'=>''],['version'=>2],['owner'=>'43'],
    ['actor'=>3],['size'=>2],['pairs'=>[]]] as $change){
    $record(array_replace($audit,$change));
    rejectKoctasGrant($verify,'audit '.key($change));
}
$record($audit);
checkKoctasGrant($reads===[],'Invalid local evidence must not initiate remote requests.');
foreach([['shop_id'=>43],['shop_state'=>'CLOSED'],['offers_enabled'=>false],['currency_iso_code'=>'EUR']] as $change){
    $responses['/api/account']=array_replace($account,$change);
    rejectKoctasGrant($verify,'account '.key($change));
}
$responses=$replies;
foreach([['import_id'=>124],['shop_id'=>43],['status'=>'RUNNING'],['lines_read'=>2],['lines_in_success'=>0],['offer_inserted'=>0],
    ['lines_in_error'=>1],['lines_in_pending'=>1],['offer_updated'=>1],['offer_deleted'=>1],['has_error_report'=>true]] as $change){
    $responses['/api/offers/imports/123']=array_replace($import,$change);
    rejectKoctasGrant($verify,'import '.key($change));
}
foreach(array_keys($import) as $field){
    $responses['/api/offers/imports/123']=array_diff_key($import,[$field=>true]);
    rejectKoctasGrant($verify,'missing import '.$field);
}
$responses=$replies;
foreach([['active'=>false],['shop_sku'=>'OTHER'],['product_sku'=>'5000000002'],['currency_iso_code'=>'EUR'],
    ['shop_id'=>43],['price'=>125.51],['quantity'=>1],['applicable_pricing'=>['price'=>125.51]],
    ['product_references'=>[]],['product_references'=>[['reference_type'=>'EAN','reference'=>'4006381333932']]]] as $change){
    $responses['/api/offers']=['offers'=>[array_replace($offer,$change)],'total_count'=>1];
    rejectKoctasGrant($verify,'offer '.key($change));
}
foreach([['offers'=>[],'total_count'=>0],['offers'=>[$offer],'total_count'=>2],['offers'=>[$offer,$offer],'total_count'=>2]] as $response){
    $responses['/api/offers']=$response;
    rejectKoctasGrant($verify,'missing or ambiguous seller offer');
}
$responses=$replies;
$reads=[];
$grant=$verify();
checkKoctasGrant($reads===array_keys($replies),'An account, completed import and live offer must all be checked.');
checkKoctasGrant(MarketplacePublicationAccess::read($db,1,'koctas')===[],'Verification must not grant access by itself.');
$expected=['basis'=>'koctas_existing_catalog','approved'=>true,'integrator'=>'omnigo_dev','connectionVersion'=>1,
    'companyId'=>1,'actorId'=>1,'shopId'=>'42','receipt'=>'123','scope'=>'offers','catalogCode'=>'5000000001','sku'=>'MODEL-1'];
foreach($expected as $key=>$value)checkKoctasGrant(($grant[$key]??null)===$value,'Incorrect grant field '.$key);
checkKoctasGrant(is_int($grant['verifiedAt']??null)&&$grant['verifiedAt']>0&&$grant['verifiedAt']<=time(),'Invalid verification date.');
$json=json_encode($grant,JSON_THROW_ON_ERROR);
checkKoctasGrant(!str_contains($json,$config['apiKey'])&&!isset($grant['stageVerified']),'Sensitive or unrelated grant data.');
checkKoctasGrant(KoctasOfferGrant::matches($db,1,1,$config,$grant),'A verified offer grant must match its seller.');
foreach([['basis'=>'other'],['approved'=>false],['scope'=>'products'],['companyId'=>2],['actorId'=>2],
    ['shopId'=>'43'],['connectionVersion'=>2],['integrator'=>'other'],['receipt'=>'124'],['catalogCode'=>'5000000002'],
    ['sku'=>'OTHER'],['verifiedAt'=>time()+3600]] as $change)
    checkKoctasGrant(!KoctasOfferGrant::matches($db,1,1,$config,array_replace($grant,$change)),'Modified grant '.key($change));
foreach([['shopId'=>'43'],['enabled'=>false],['environment'=>'stage']] as $change)
    checkKoctasGrant(!KoctasOfferGrant::matches($db,1,1,array_replace($config,$change),$grant),'Invalid connection '.key($change));
foreach([1,2] as $company)$db->run('INSERT INTO application_preferences(preference_key,preference_value,version,updated) VALUES(?,?,1,0)',
    [MarketplacePublicationAccess::preferenceKey($company,'koctas'),$json]);
checkKoctasGrant($queue->connectionStatus(1,'koctas')===null&&$queue->connectionStatus(2,'koctas')!==null,
    'The queue must accept the verified grant only for its original store.');
$db->run('UPDATE account_controls SET active=0 WHERE user_id=1');
checkKoctasGrant($queue->connectionStatus(1,'koctas')!==null,'A disabled actor cannot authorize an offer.');
$db->run('UPDATE account_controls SET active=1 WHERE user_id=1');
$db->run("UPDATE records SET version=2 WHERE company_id=1 AND kind='integration_koctas'");
checkKoctasGrant($queue->connectionStatus(1,'koctas')!==null,'A changed connection must revoke the prior grant.');
echo "Koctas read-only seller and offer grant checks passed.\n";

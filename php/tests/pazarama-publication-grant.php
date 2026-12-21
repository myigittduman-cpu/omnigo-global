<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';

use Omnigo\{AccountSettingsSchema,Database,IntegrationVault,InventoryImageFile,InventoryProductContent,
    InventorySchema,MarketplacePublicationAccess,MarketplacePublicationQueue,MarketplaceStockFailure,
    PazaramaAuthClient,PazaramaListingPublication,PazaramaPublicationGrant,PazaramaStockGateway};

function expectPazarama(bool $ok,string $message):void
{
    if(!$ok)throw new RuntimeException($message);
}
function denyPazarama(Closure $operation):void
{
    try{$operation();}catch(DomainException|InvalidArgumentException|MarketplaceStockFailure){return;}
    throw new RuntimeException('Unexpected Pazarama grant.');
}
function pazaramaReply(array $body):array
{
    return ['status'=>200,'body'=>json_encode($body,JSON_THROW_ON_ERROR)];
}
$db=new Database(['dsn'=>'sqlite::memory:']);
$schema=file_get_contents(__DIR__.'/schema.sqlite.sql');
if($schema===false)throw new RuntimeException('Schema unavailable');
$db->pdo->exec($schema);
InventorySchema::install($db);
AccountSettingsSchema::install($db);
$db->run("INSERT INTO companies VALUES(1,'FIESTA ANKASTRE'),(2,'TERZİOĞLU SHOP')");
$db->run("INSERT INTO users VALUES(1,'owner@example.test','Admin','x','admin',NULL),(2,'client@example.test','Client','x','client',1)");
$key=tempnam(sys_get_temp_dir(),'grant');
if($key===false)throw new RuntimeException('Test key file could not be created.');
try{
    if(file_put_contents($key,random_bytes(32))!==32)throw new RuntimeException('Test key unavailable.');
    $vault=new IntegrationVault($db,$key);
    $seller='11111111-2222-3333-4444-555555555555';
    $config=['enabled'=>true,'sellerId'=>$seller,'apiKey'=>bin2hex(random_bytes(16)),'apiSecret'=>bin2hex(random_bytes(16))];
    foreach([1,2] as $company)$vault->save($company,$config,'pazarama');
    $claims=['iss'=>'https://isortagimgiris.pazarama.com','client_id'=>$config['apiKey'],'client_seller_id'=>$seller,
        'aud'=>'merchantgatewayapi','scope'=>['merchantgatewayapi.fullaccess'],'nbf'=>time()-10,'exp'=>time()+300];
    $actual=$claims;
    $auth=new PazaramaAuthClient(static function($url,$headers,$body)use(&$actual){
        expectPazarama($url==='https://isortagimgiris.pazarama.com/connect/token'&&str_contains($body,'scope=merchantgatewayapi.fullaccess'),'Unexpected OAuth endpoint or scope.');
        return pazaramaReply(['access_token'=>'fixture.'.base64_encode(json_encode($actual,JSON_THROW_ON_ERROR)).'.fixture','token_type'=>'Bearer','expires_in'=>300]);
    });
    $issue=static fn(int $company=1,int $actor=1,int $version=1,bool $confirmed=true)=>
        PazaramaPublicationGrant::issue($db,$vault,$company,$actor,$version,$seller,$confirmed,time()+20,$auth);
    foreach([[2],[1,2],[1,1,2],[1,1,1,false]] as $args)denyPazarama(static fn()=>$issue(...$args));
    foreach([['scope'=>['catalog.read']],['scope'=>['merchantgatewayapi.fullaccess.extra']],['client_id'=>'other'],
        ['iss'=>null],['iss'=>'https://isortagimgiris.pazarama.com.example.test'],['aud'=>null],['aud'=>['other']],
        ['aud'=>['unexpected'=>'merchantgatewayapi']],['nbf'=>time()+100],['nbf'=>null],
        ['client_seller_id'=>'invalid'],['scope'=>null],['exp'=>time()-1]] as $change){
        $actual=array_replace($claims,$change);
        denyPazarama($issue);
    }
    // A newly issued token can become valid one second after the seller receives it.
    $actual=array_replace($claims,['nbf'=>time()+1]);
    $timedGrant=$issue();
    expectPazarama($timedGrant['verifiedAt']>=$actual['nbf'],'Grant used before validity began.');
    $actual=array_replace($claims,['nbf'=>time()+2]);
    $deferred=false;
    try{PazaramaPublicationGrant::connection(new PazaramaStockGateway(auth:$auth),$config,$actual['nbf']);}
    catch(MarketplaceStockFailure $failure){$deferred=$failure->retryable&&$failure->writeDeferred;}
    expectPazarama($deferred,'Do not use a token that becomes valid at the deadline.');
    $actual=array_replace($claims,['aud'=>['merchantgatewayapi'],'scope'=>'merchantgatewayapi.fullaccess']);
    $grant=$issue();
    $actual=$claims;
    $json=json_encode($grant,JSON_THROW_ON_ERROR);
    foreach(['stageVerified',$config['apiKey'],$config['apiSecret'],'fixture.'] as $value)
        expectPazarama(!str_contains($json,$value),'Sensitive data or unrelated staging approval in record.');
    foreach([['basis'=>'other'],['companyId'=>2],['actorId'=>2],['sellerId'=>'other'],['connectionVersion'=>2],
        ['issuer'=>null],['audience'=>'other'],
        ['integrator'=>'other'],['scope'=>'stock'],['approved'=>false],['grantedScope'=>null],['clientFingerprint'=>'other']] as $change)
        expectPazarama(!PazaramaPublicationGrant::matches($db,1,1,$config,array_replace($grant,$change)),'Grant is not bound to seller scope.');
    foreach([['apiKey'=>'rotated'],['environment'=>'stage'],['enabled'=>false]] as $change)
        expectPazarama(!PazaramaPublicationGrant::matches($db,1,1,array_replace($config,$change),$grant),'Connection should be rejected.');

    $product=str_repeat('a',64);
    $barcode='8421152151167';
    $category='33333333-2222-3333-4444-555555555555';
    $db->run('INSERT INTO inventory_products(company_id,product_key,title,sku,barcode,image_url,quantity,updated) VALUES(1,?,?,?,?,?,2,?)',
        [$product,'Test','SKU1',$barcode,'',gmdate('c')]);
    $content=new InventoryProductContent($db,new InventoryImageFile(dirname(__DIR__).'/storage/inventory-images'));
    $content->configure(1,$product,['section'=>'listingDraft','version'=>0,'draft'=>[
        'provider'=>'pazarama','brandId'=>'44444444-2222-3333-4444-555555555555','categoryId'=>$category,'title'=>'Test',
        'description'=>'Product description','quantity'=>2,'priceCents'=>12500,'vatRate'=>20]]);
    $posts=[];
    $transport=static function($method,$url,$headers,$body)use(&$posts,$category,$barcode){
        expectPazarama(parse_url($url,PHP_URL_HOST)==='isortagimapi.pazarama.com','Unexpected Pazarama host.');
        if($method==='POST'){
            expectPazarama(parse_url($url,PHP_URL_PATH)==='/product/create','Only create may write.');
            $posts[]=json_decode($body,true,32,JSON_THROW_ON_ERROR);
            return pazaramaReply(['success'=>true,'data'=>['batchRequestId'=>'00000000-0000-0000-0000-000000000000']]);
        }
        return match(parse_url($url,PHP_URL_PATH)){
            '/product/products/approved'=>pazaramaReply(['success'=>true,'data'=>['nextCursor'=>null,'sellerProducts'=>[]]]),
            '/product/products/unapproved'=>pazaramaReply(['success'=>true,'data'=>$posts?[
                ['code'=>$barcode,'stockCode'=>'SKU1','status'=>'Onay Bekliyor-İlk Onay']]:[],'hasNextPage'=>false]),
            '/category/getCategoryWithAttributes'=>pazaramaReply(['success'=>true,'data'=>['id'=>$category,'attributes'=>[]]]),
            default=>throw new RuntimeException('Unexpected Pazarama request.'),
        };
    };
    $queue=new MarketplacePublicationQueue($db,static fn($company,$provider)=>$vault->get($company,$provider),
        pazaramaGateway:new PazaramaListingPublication($transport,$auth));
    $input=['provider'=>'pazarama','confirmed'=>true,'version'=>1,'images'=>['https://example.test/product.jpg'],'desi'=>3];
    denyPazarama(static fn()=>$queue->enqueue(1,$product,1,$input));
    foreach([1,2] as $company)$db->run('INSERT INTO application_preferences(preference_key,preference_value,version,updated) VALUES(?,?,1,0)',
        [MarketplacePublicationAccess::preferenceKey($company,'pazarama'),$json]);
    expectPazarama($queue->connectionStatus(1,'pazarama')===null&&$queue->connectionStatus(2,'pazarama')!==null,'Grant must not cross stores.');
    denyPazarama(static fn()=>$queue->enqueue(1,$product,1,array_replace($input,['confirmed'=>false])));
    expectPazarama($queue->enqueue(1,$product,1,$input)['state']==='queued','Authorized enqueue failed.');
    $actual['scope']=['read'];
    expectPazarama($queue->tick(time()+20)&&!$posts&&$queue->status(1,$product,'pazarama')['state']==='rejected','Worker failed to verify token.');
    $actual=$claims;
    $db->run("DELETE FROM marketplace_publications WHERE provider='pazarama'");
    $queue=new MarketplacePublicationQueue($db,static fn($company,$provider)=>$vault->get($company,$provider),
        pazaramaGateway:new PazaramaListingPublication($transport,$auth));
    $queue->enqueue(1,$product,1,$input);
    expectPazarama($queue->tick(time()+20)&&count($posts)===1&&$queue->status(1,$product,'pazarama')['state']==='waiting','Expected exactly one create.');
    expectPazarama($queue->enqueue(1,$product,1,$input)['state']==='waiting'&&count($posts)===1,'Do not duplicate pending listings.');
    $db->run("UPDATE marketplace_publications SET due=0 WHERE provider='pazarama' AND company_id=1");
    expectPazarama($queue->reviewWaiting(1,$product,'pazarama',time()+20),'Missing review.');
    $reviewed=$queue->status(1,$product,'pazarama');
    expectPazarama($reviewed['state']==='waiting'&&$reviewed['receipt']===''&&str_contains($reviewed['message']??'','onay')&&
        count($posts)===1,'Zero UUID must remain a pending review without a second post.');
    $queue=new MarketplacePublicationQueue($db,static fn($company,$provider)=>$vault->get($company,$provider),
        pazaramaGateway:new PazaramaListingPublication($transport,$auth));
    $db->run("UPDATE marketplace_publications SET due=0 WHERE provider='pazarama' AND company_id=1");
    $actual=array_replace($claims,['nbf'=>time()+1]);
    expectPazarama($queue->reviewWaiting(1,$product,'pazarama',time()+20)&&
        $queue->status(1,$product,'pazarama')['state']==='waiting'&&count($posts)===1,
        'A short issuer clock difference must not end a pending review or trigger another create.');
    $vault->save(1,$config,'pazarama');
    expectPazarama($queue->connectionStatus(1,'pazarama')!==null,'Changed version must invalidate grant.');
    echo "Pazarama seller grant checks passed.\n";
}finally{
    unlink($key);
}

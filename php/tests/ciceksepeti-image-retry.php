<?php
declare(strict_types=1);

// Isolated process. Production credentials and network access are never used.
namespace Omnigo {
    final class DirectMarketplaceStore
    {
        public function __construct(Database $db){}
        public function version(int $company,string $provider):?int{return $company===1&&$provider==='ciceksepeti'?3:null;}
        public function read(int $company,string $provider):?array
        {
            return $this->version($company,$provider)===3?['version'=>3,'stored'=>true,'fields'=>[
                'environment'=>'production','sellerId'=>'123','apiKey'=>'fixture']]:null;
        }
    }
    final class MarketplacePublicationImages
    {
        // Stand in for the server's gallery signer. No production key, photo or filesystem access.
        public static function fields(Database $db,int $company,array $card,string $provider,array $fields):array
        {
            foreach($fields['images'] as &$ref){
                if(!str_starts_with($ref,'gallery:'))continue;
                $query=http_build_query(['company'=>$company,'product'=>$card['product_key'],'image'=>substr($ref,8),
                    'provider'=>$provider,'until'=>time()+86400]);
                $ref='https://yonetim.omnigoglobal.com/api/listing-image?'.$query.'&signature='.hash('sha256',$query);
            }
            return $fields;
        }
    }
    final class StockGatewayHttp
    {
        public static string $mode='rejected';
        public static array $posts=[];
        public static int $reads=0;
        public function request(string $method,string $url,array $headers,?array $data,int $deadline):array
        {
            if($method==='POST'){self::$posts[]=$data;return ['batchId'=>'new-id'];}
            if($method!=='GET')throw new \RuntimeException('Unexpected method');
            self::$reads++;
            if(str_contains($url,'/attributes'))return ['categoryAttributes'=>[]];
            if(str_contains($url,'/batch-status/')){
                $item=['data'=>['stockCode'=>'DEMO','barcode'=>'8421152151167'],'status'=>'Fail',
                    'failureReasons'=>[['code'=>1030,'codeStr'=>'1030']]];
                if(self::$mode==='pending')$item['status']='Pending';
                if(self::$mode==='wrong-sku')$item['data']['stockCode']='OTHER';
                if(self::$mode==='wrong-barcode')$item['data']['barcode']='OTHER';
                if(self::$mode==='other-error')$item['failureReasons'][]=['code'=>1010];
                if(self::$mode==='wrong-code')$item['failureReasons'][0]['code']=1040;
                if(self::$mode==='double-count')$item['failureReasons'][]=['code'=>1030];
                if(str_starts_with(self::$mode,'remote-')){
                    $item['failureReasons']=[['code'=>1035,'codeStr'=>'1035']];
                    if(self::$mode==='remote-multiple')$item['failureReasons'][]=['code'=>'1035'];
                    if(self::$mode==='remote-pending')$item['status']='Pending';
                    if(self::$mode==='remote-extra')$item['errors']=['second failure'];
                    if(self::$mode==='remote-mixed')$item['failureReasons'][]=['code'=>1030];
                    if(self::$mode==='remote-conflict')$item['failureReasons'][0]['codeStr']='1030';
                    if(self::$mode==='remote-empty')$item['failureReasons']=[];
                    if(self::$mode==='remote-other')$item['data']['stockCode']='OTHER';
                }
                return ['batchId'=>self::$mode==='wrong-id'?'OTHER':basename($url),'itemCount'=>1,'items'=>[$item]];
            }
            if(!str_contains($url,'StockCode=DEMO'))throw new \RuntimeException('Unexpected catalog read');
            if(self::$mode==='existing')return ['totalCount'=>1,'products'=>[['productCode'=>11,'productName'=>'Product',
                'stockCode'=>'DEMO','barcode'=>'8421152151167','stockQuantity'=>1,'salesPrice'=>1234,'productStatusType'=>3]]];
            return ['totalCount'=>0,'products'=>[]];
        }
    }
}
namespace {
    use Omnigo\{Database,InventoryProductContent,InventorySchema,MarketplacePublicationQueue,DirectListingPublication,StockGatewayHttp};
    require dirname(__DIR__).'/bootstrap.php';
    function check(bool $ok,string $message):void{if(!$ok)throw new RuntimeException($message);}
    function blocked(Closure $fn):void{try{$fn();}catch(DomainException){return;}throw new RuntimeException('Unsafe retry allowed');}
    $db=new Database(['dsn'=>'sqlite::memory:']);
    $db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));
    InventorySchema::install($db);
    MarketplacePublicationQueue::install($db);
    $db->run("INSERT INTO companies VALUES(1,'FIESTA ANKASTRE'),(2,'Other')");
    $db->run("INSERT INTO users VALUES(1,'admin@example.test','Admin','x','admin',NULL)");
    $approved=['approved'=>true,'connectionVersion'=>3,'integrator'=>'omnigo_dev','stageVerified'=>true];
    $db->run("INSERT INTO records(company_id,kind,payload,updated) VALUES(1,'ciceksepeti_publication_access',?,?)",[json_encode($approved),gmdate('c')]);
    $key=str_repeat('b',64);$ean='8421152151167';
    $db->run('INSERT INTO inventory_products(company_id,product_key,title,sku,barcode,image_url,quantity,updated) VALUES (1,?,?,?,?,?,3,?)',
        [$key,'Demo','DEMO',$ean,'',gmdate('c')]);
    $card=InventoryProductContent::product($db,1,$key);
    $gallery=array_map(fn($n)=>"https://example.test/$n.jpg",range(1,7));
    $draft=['provider'=>'ciceksepeti','categoryId'=>'42','title'=>'Kahve makinesi','description'=>'Kapsül kahve makinesi, 19 bar basınç ve dahili süt köpürtücü.',
        'quantity'=>3,'priceCents'=>123400,'publicationDraft'=>['images'=>$gallery,'sellerBarcode'=>$ean,'deliveryType'=>2,'deliveryMessageType'=>5]];
    $gateway=new DirectListingPublication('ciceksepeti',['sellerId'=>'123','apiKey'=>'fixture','environment'=>'production'],time()+60);
    $new=$gateway->prepare($card,$draft,$draft['publicationDraft']);
    check($new['imageCount']===5&&$new['data']['products'][0]['images']===array_slice($gallery,0,5),'First five in source order');
    $old=$new;$old['imageCount']=7;$old['data']['products'][0]['images']=$gallery;
    foreach(['pending','wrong-sku','wrong-barcode','wrong-id','wrong-code','other-error','double-count','remote-failed'] as $mode){
        StockGatewayHttp::$mode=$mode;
        blocked(fn()=>$gateway->cicekImageRetry('original-id',$old,$new));
    }
    StockGatewayHttp::$mode='rejected';
    $altered=$new;$altered['data']['products'][0]['salesPrice']++;
    blocked(fn()=>$gateway->cicekImageRetry('original-id',$old,$altered));
    $altered=$new;$altered['data']['products'][0]['images']=array_reverse($altered['data']['products'][0]['images']);
    blocked(fn()=>$gateway->cicekImageRetry('original-id',$old,$altered));
    blocked(fn()=>$gateway->cicekImageRetry('original-id',$new,$new));
    $retry=$gateway->cicekImageRetry('original-id',$old,$new);
    blocked(fn()=>$gateway->submit($retry+['catalogCheckedAt'=>time()-901]));
    $retry['catalogCheckedAt']=time();
    StockGatewayHttp::$mode='existing';
    blocked(fn()=>$gateway->submit($retry));
    check(StockGatewayHttp::$posts===[],'Existing barcode must block a duplicate');
    StockGatewayHttp::$mode='rejected';
    $content=new InventoryProductContent($db,new Omnigo\InventoryImageFile(dirname(__DIR__).'/storage/inventory-images'));
    $stored=$content->configure(1,$key,['section'=>'listingDraft','version'=>0,'draft'=>$draft]);
    $catalog=['company'=>1,'connectionVersion'=>3,'complete'=>true,'checkedAt'=>time(),'totalCount'=>1,
        'items'=>['OTHER'=>['stockCode'=>'OTHER','barcode'=>'999']]];
    $input=['version'=>$stored['version'],'confirmed'=>true,'rejectedReceipt'=>'original-id','catalog'=>$catalog];
    $queue=new MarketplacePublicationQueue($db);
    $db->run("INSERT INTO marketplace_publications(company_id,provider,barcode,product_key,actor_id,connection_version,payload,state,receipt,due,created)
        VALUES(1,'ciceksepeti',?,?,1,3,?,'rejected','original-id',0,?)",[$ean,$key,json_encode($old),time()]);
    $run=fn(array $args)=>$queue->retryCiceksepetiImages(1,$card,1,$args,time()+60);
    blocked(fn()=>$run(['confirmed'=>false]+$input));
    blocked(fn()=>$run(['rejectedReceipt'=>'wrong-id']+$input));
    foreach([['checkedAt'=>time()-901],['company'=>2],['connectionVersion'=>2],['complete'=>false],['totalCount'=>2],
        ['items'=>[['stockCode'=>'OTHER','barcode'=>$ean]]],['items'=>[['stockCode'=>'DEMO','barcode'=>'999']]]] as $invalid)
        blocked(fn()=>$run(['catalog'=>$invalid+$catalog]+$input));
    foreach(['uncertain','waiting','approved','sending','queued'] as $state){
        $db->run('UPDATE marketplace_publications SET state=?',[$state]);blocked(fn()=>$run($input));
    }
    $db->run("UPDATE marketplace_publications SET state='rejected'");
    $job=$run($input);
    check($job['state']==='queued'&&$job['previousReceipt']==='original-id','Preserve earlier receipt');
    blocked(fn()=>$run($input));
    $review=fn(int $company,string $product)=>$queue->reviewWaitingCiceksepeti($company,$product,time()+60);
    check(!$review(1,$key)&&!StockGatewayHttp::$posts,'Waiting review cannot send queued job');
    check($queue->dispatchQueued(1,$key,'ciceksepeti',time()+60),'Dispatch new job');
    check(StockGatewayHttp::$posts===[$new['data']],'Only first five images change on wire');
    $job=$queue->status(1,$key,'ciceksepeti');
    check($job['state']==='waiting'&&$job['previousReceipt']==='original-id'&&$job['receipt']==='new-id','Both receipts remain available');
    check(!$review(1,$key),'Do not review early');
    $db->run('UPDATE marketplace_publications SET due=0');
    check(!$review(2,$key)&&!$review(1,str_repeat('a',64)),'No cross-store or unrelated review');
    $reads=StockGatewayHttp::$reads;
    check($review(1,$key)&&StockGatewayHttp::$reads===$reads+1&&count(StockGatewayHttp::$posts)===1,'Only GET when waiting');
    check($queue->status(1,$key,'ciceksepeti')['state']==='rejected','Rejected after second response');
    blocked(fn()=>$run(['rejectedReceipt'=>'new-id']+$input));

    $remoteFixture=function(int $count)use($db,$card,$key,$new,$gallery):array{
        $old=$new;$old['imageCount']=$count;
        $images=array_slice($gallery,0,$count);
        $old['data']['products'][0]['images']=$images;
        $ids=array_map(fn($index)=>str_repeat((string)$index,48),range(1,$count));
        $refs=array_map(fn($id)=>'gallery:'.$id,$ids);
        $urls=Omnigo\MarketplacePublicationImages::fields($db,1,$card,'ciceksepeti',['images'=>$refs])['images'];
        $prepared=$old;$prepared['data']['products'][0]['images']=$urls;
        return [$old,$prepared,['company'=>1,'product'=>$key,'sourceImages'=>array_combine($images,$ids),
            'galleryRefs'=>$refs,'signedImages'=>$urls]];
    };
    foreach([1,4,5] as $count){
        [$failed,$replacement,$proof]=$remoteFixture($count);
        StockGatewayHttp::$mode=$count===1?'remote-failed':'remote-multiple';
        $fixed=$gateway->cicekImageRetry('remote-id',$failed,$replacement,$proof);
        check($fixed===$replacement+['previousReceipt'=>'remote-id','previousErrorCode'=>1035,'previousImageCount'=>$count],
            'Only signed replacements in source order');
        blocked(fn()=>$gateway->cicekImageRetry('remote-id',$fixed,$replacement,$proof));
    }
    foreach(['rejected','remote-mixed','remote-conflict','remote-extra','remote-empty','remote-other','remote-pending'] as $mode){
        StockGatewayHttp::$mode=$mode;
        blocked(fn()=>$gateway->cicekImageRetry('remote-id',$failed,$replacement,$proof));
    }
    StockGatewayHttp::$mode='remote-failed';
    foreach([[],['company'=>2]+$proof,['product'=>str_repeat('c',64)]+$proof,['galleryRefs'=>array_reverse($proof['galleryRefs'])]+$proof,
        ['galleryRefs'=>$proof['signedImages']]+$proof,['sourceImages'=>[]]+$proof,
        ['sourceImages'=>array_combine(array_keys($proof['sourceImages']),array_reverse($proof['sourceImages']))]+$proof] as $badProof)
        blocked(fn()=>$gateway->cicekImageRetry('remote-id',$failed,$replacement,$badProof));
    $signed=$proof['signedImages'];
    foreach(['stockCode'=>'OTHER','barcode'=>'OTHER','salesPrice'=>1235,'stockQuantity'=>4,'productName'=>'New title',
        'images'=>array_slice($signed,1)] as $field=>$value){
        $changed=$replacement;$changed['data']['products'][0][$field]=$value;
        blocked(fn()=>$gateway->cicekImageRetry('remote-id',$failed,$changed,$proof));
    }
    foreach(['https://other.test/photo.jpg',str_replace('ciceksepeti','n11',$signed[0]),
        str_replace('company=1','company=2',$signed[0]),str_replace($key,str_repeat('d',64),$signed[0]),
        preg_replace('/until=[0-9]+/','until=1000000000',$signed[0]),$signed[1],$signed[0].'&company=1',
        preg_replace('/signature=.*/','signature=invalid',$signed[0])] as $badUrl){
        $changed=$replacement;$changed['data']['products'][0]['images'][0]=$badUrl;
        $badProof=['signedImages'=>$changed['data']['products'][0]['images']]+$proof;
        blocked(fn()=>$gateway->cicekImageRetry('remote-id',$failed,$changed,$badProof));
    }
    $changed=$replacement;$changed['data']['products'][0]['images'][0]=preg_replace('/signature=.*/','signature='.str_repeat('f',64),$signed[0]);
    blocked(fn()=>$gateway->cicekImageRetry('remote-id',$failed,$changed,$proof));

    // The CLI queue must derive the store, product, gallery references and signed URLs from the saved draft.
    [$failed,$replacement,$proof]=$remoteFixture(4);
    $draft['publicationDraft']['images']=$proof['galleryRefs'];
    // The transport mock signs references, but the fixture must also own the selected images.
    $galleryRow=$db->one('SELECT payload FROM inventory_product_content WHERE company_id=1 AND product_key=?',[$key]);
    $galleryData=json_decode($galleryRow['payload'],true,16,JSON_THROW_ON_ERROR);
    $galleryData['images']=array_values($proof['sourceImages']);
    $db->run('UPDATE inventory_product_content SET payload=? WHERE company_id=1 AND product_key=?',
        [json_encode($galleryData,JSON_THROW_ON_ERROR),$key]);
    $stored=$content->configure(1,$key,['section'=>'listingDraft','version'=>$stored['version'],'draft'=>$draft]);
    $db->run("UPDATE marketplace_publications SET payload=?,state='rejected',receipt='remote-id'",[json_encode($failed)]);
    $input=['version'=>$stored['version'],'rejectedReceipt'=>'remote-id']+$input;
    blocked(fn()=>$run($input));
    blocked(fn()=>$run(['sourceImages'=>array_slice($proof['sourceImages'],1)]+$input));
    $input['sourceImages']=$proof['sourceImages'];
    check($run($input)['state']==='queued','Signed replacements queued');
    blocked(fn()=>$run($input));
    check($queue->dispatchQueued(1,$key,'ciceksepeti',time()+60),'Dispatch signed gallery once');
    $sent=StockGatewayHttp::$posts[1]['products'][0];
    check(count(StockGatewayHttp::$posts)===2&&count($sent['images'])===4,'Exactly one retry with four images');
    foreach(array_values($proof['sourceImages']) as $index=>$id)
        check(str_contains($sent['images'][$index],'&image='.$id.'&provider=ciceksepeti&'),'Source image order');
    $sent['images']=$failed['data']['products'][0]['images'];
    check($sent===$failed['data']['products'][0],'Every non-image field is identical');
    $db->run('UPDATE marketplace_publications SET due=0');
    check($review(1,$key)&&$queue->status(1,$key,'ciceksepeti')['state']==='rejected','Remote rejection read back');
    blocked(fn()=>$run(['rejectedReceipt'=>'new-id']+$input));
    // Only a second, confirmed image rejection may use the exact originals of the signed gallery.
    foreach([[],['https://example.test/not-allowed.jpg'],array_fill(0,4,'https://example.test/not-allowed.jpg')] as $invalid)
        blocked(fn()=>$run(['rejectedReceipt'=>'new-id','originalImages'=>$invalid]+$input));
    $previous=$gateway->cicekImageRetry('remote-id',$failed,$replacement,$proof)+['catalogCheckedAt'=>time()];
    $originals=array_combine(array_map(fn($n)=>'https://productimages.hepsiburada.net/s/777/1500/'.$n.'.jpg',range(1,4)),
        array_values($proof['sourceImages']));
    $evidence=['verifiedOriginals'=>$originals]+$proof;
    blocked(fn()=>$gateway->cicekImageRetry('remote-id',$previous,$replacement,$evidence));
    blocked(fn()=>$gateway->cicekImageRetry('new-id',$previous,$replacement,['verifiedOriginals'=>array_reverse($originals,true)]+$proof));
    $changed=$replacement;$changed['data']['products'][0]['salesPrice']++;
    blocked(fn()=>$gateway->cicekImageRetry('new-id',$previous,$changed,$evidence));
    $changed=$previous;$changed['previousErrorCode']=1030;
    blocked(fn()=>$gateway->cicekImageRetry('new-id',$changed,$replacement,$evidence));
    StockGatewayHttp::$mode='remote-mixed';
    blocked(fn()=>$gateway->cicekImageRetry('new-id',$previous,$replacement,$evidence));
    StockGatewayHttp::$mode='remote-failed';
    $last=$gateway->cicekImageRetry('new-id',$previous,$replacement,$evidence);
    check($last['initialReceipt']==='remote-id'&&$last['previousReceipt']==='new-id','Both rejected attempts are auditable');
    check($last['data']['products'][0]['images']===array_keys($originals),'Ordered originals only');
    blocked(fn()=>$gateway->cicekImageRetry('last-id',$last,$replacement,$evidence));
    echo "Ciceksepeti ordered images, retry and scoped review passed.\n";
}

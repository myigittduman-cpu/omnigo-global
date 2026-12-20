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
    foreach(['pending','wrong-sku','wrong-barcode','wrong-id','wrong-code','other-error'] as $mode){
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
    echo "Ciceksepeti ordered images, retry and scoped review passed.\n";
}

<?php
declare(strict_types=1);
use Omnigo\{CommerceFailure,Database,DeliveryCipher,FiestaParasutInventory,FiestaParasutOrders,FiestaParasutOrderFlow,FiestaWebOrders,InventoryProfitEstimate};
require dirname(__DIR__).'/bootstrap.php';

function checkOrder(bool $ok,string $label):void{if(!$ok)throw new RuntimeException($label);}
function denyOrder(Closure $fn):void{
    try{$fn();}catch(CommerceFailure){return;}
    throw new RuntimeException('Unsafe approval accepted.');
}
$db=new Database(['dsn'=>'sqlite::memory:']);
$cipher=DeliveryCipher::withKey(random_bytes(32));
$db->pdo->exec("CREATE TABLE records(id INTEGER PRIMARY KEY,company_id INTEGER,kind TEXT,payload TEXT,updated TEXT);
 CREATE TABLE recent_orders(id INTEGER PRIMARY KEY,company_id INTEGER,provider TEXT,external_id TEXT,payload TEXT,updated TEXT);
 CREATE TABLE delivery_orders(id INTEGER PRIMARY KEY,company_id INTEGER,provider TEXT,external_id TEXT,payload TEXT,updated TEXT,version INTEGER,document_id INTEGER);
 CREATE TABLE website_projects(company_id INTEGER,project_key TEXT);
 CREATE TABLE website_orders(project_key TEXT,order_key TEXT,status TEXT,total_cents INTEGER,payload TEXT,created TEXT);");
$files=[];
try{
    $files[]=$lock=tempnam(sys_get_temp_dir(),'order');
    $files[]=$desi=tempnam(sys_get_temp_dir(),'desi');
    if(file_put_contents($desi,'[["ABC1",12]]')===false)throw new RuntimeException();
    $page=static fn($rows)=>[['page'=>1,'pages'=>1,'total'=>count($rows),'rows'=>$rows]];
    $stock=FiestaParasutInventory::build($page([['id'=>'11','code'=>'FA12','name'=>'ABC1','archived'=>false,'tracked'=>true,'vat'=>20,'saleCents'=>12000,'purchaseCents'=>8000]]),
        $page([['product'=>'11','warehouse'=>'5','quantity'=>26,'id'=>'3']]),$page([['id'=>'5','name'=>'ANA DEPO','archived'=>false,'primary'=>true]]),time());
    $profit=(new InventoryProfitEstimate($db,$desi))->fromWarehouse($stock,[]);
    checkOrder($profit['total']===1&&$profit['items'][0]['purchaseCents']===8000&&$profit['items'][0]['saleCents']===12000&&$profit['items'][0]['desi']==12,'ERP profit');
    $offers=[];$checks=0;$changed=false;
    $mock=static function(array $input,?string $verify)use(&$offers,&$checks,&$changed):string{
        checkOrder($input['confirmed']&&$input['live']&&$input['total']===24000&&$input['lines'][0]['unit']==='100.0000','line total');
        if($verify!==null){
            $checks++;
            if($changed)throw new CommerceFailure('Changed remote document');
            checkOrder($offers[$input['key']]===$verify,'wrong remote key');
            return $verify;
        }
        checkOrder(!isset($offers[$input['key']]),'duplicate post');
        return $offers[$input['key']]=(string)(1000+count($offers));
    };
    $repository=new Database(['dsn'=>'sqlite::memory:']);
    $calls=[];$loseResponse=false;$wrongBalance=false;
    $document=static function(string $op,array $input)use(&$calls,&$loseResponse,&$wrongBalance):array{
        $calls[]=$op;
        checkOrder($input['warehouse']==='5'&&$input['actor']==='8'&&$input['options']['tax']==='12345678901','document binding');
        if($op==='prepareDocument')return ['type'=>$input['documentType'],'date'=>gmdate('Y-m-d',time()+10800),
            'proof'=>str_repeat('A',40),'expires'=>time()+300,'levels'=>[11=>26],'to'=>$input['documentType']==='e_invoice'?'urn:mail:pk@example.invalid':''];
        if($op==='issueDocument'){
            checkOrder($input['proof']===str_repeat('A',40)&&$input['consent']==='ISSUE_OFFICIAL','invalid consent');
            if($loseResponse)throw new RuntimeException('Lost response');
            return ['state'=>'waiting','invoice'=>'123'];
        }
        checkOrder($op==='checkDocument'&&!isset($input['consent']),'invalid poll');
        return ['state'=>'issued','invoice'=>'123','document'=>'456','number'=>'FA123','type'=>$input['documentType'],
            'date'=>$input['dateOfIssue'],'movements'=>[11=>2],'balances'=>[11=>$wrongBalance?23:24],'warehouse'=>'5'];
    };
    $ledger=new FiestaParasutOrders($db,$cipher,$stock,$mock,$lock,$repository,$document);

    $start=$ledger->run()['since'];
    while(time()<$start)usleep(50000);
    $now=gmdate('c');
    $billing=['name'=>'Örnek Alıcı','kind'=>'person','address'=>'Örnek Mahallesi 42'];
    $products=[['sku'=>'FA12','quantity'=>2,'grossCents'=>24000,'title'=>'ABC1']];
    $base=['createdAt'=>$now,'state'=>'APPROVED','confirmed'=>true,'grossCents'=>24000,'billing'=>$billing,'products'=>$products];
    $put=static function($source,$ref,$values=[],$company=4)use($db,$base,$now){
        $p=json_encode(['externalId'=>$ref]+$values+$base,JSON_THROW_ON_ERROR);
        $db->run('INSERT INTO records(company_id,kind,payload,updated) VALUES(?,?,?,?)',[$company,'order_'.$source,$p,$now]);
        return $p;
    };
    $put('trendyol','HISTORY',['createdAt'=>gmdate('c',$start-1)]);
    $put('trendyol','OTHER',[],1);
    $put('trendyol','TEST-1');$put('trendyol','FIXTURE',['testMode'=>true]);
    $put('trendyol','PENDING',['state'=>'PENDING','confirmed'=>false]);
    $put('n11','UNPAID',['paid'=>false]);$put('n11','MISMATCH',['grossCents'=>24001]);
    $put('n11','WRONGSKU',['products'=>[['sku'=>'X']+$products[0]]]);
    $put('n11','INVOICED',['invoice'=>['id'=>'18']]);
    $put('hepsiburada','REFUND',['returnCents'=>10]);
    $webKey=str_repeat('a',24);$project=FiestaWebOrders::PROJECT;
    $db->run('INSERT INTO website_projects VALUES(4,?)',[$project]);
    $web=['stage'=>'approved','buyer'=>$billing,'lines'=>[['sku'=>'FA12','unitCents'=>12000,'quantity'=>2]]];
    $db->run('INSERT INTO website_orders VALUES(?,?,?,?,?,?)',[$project,$webKey,'paid',24000,$cipher->seal(4,$project.':'.$webKey,$web),$now]);
    foreach(FiestaParasutOrderFlow::CHANNELS as $i=>$src){
        if($src==='website')continue;
        $ref='FA-'.($i+100);
        $p=$put($src,$ref,$src==='trendyol'?['billing'=>null]:[]);
        if($src==='trendyol'){
            $d=['externalId'=>$ref,'orderNumber'=>$ref,'provider'=>'Trendyol','buyerName'=>'Private','phone'=>'','address'=>'','city'=>'',
                'details'=>['invoiceAddress'=>$billing['address'],'invoiceName'=>$billing['name'],'customerType'=>'Bireysel','products'=>$products]];
            $db->run('INSERT INTO delivery_orders VALUES(1,4,?,?,?,?,1,NULL)',['Trendyol',$ref,$cipher->seal(4,'order:Trendyol:'.$ref,$d),$now]);
        }
        $db->run('INSERT INTO recent_orders VALUES(NULL,4,?,?,?,?)',[$src,$ref,$p,$now]);
    }
    for($i=0;$i<6;$i++)$stats=$ledger->run();
    checkOrder(count($offers)===13&&$stats['counts']['review']===6&&$stats['counts']['offered']===13,'channels or state');
    $list=$ledger->handle(8,['filter'=>'offered']);
    $bySource=array_column($list['items'],null,'source');
    $key=$bySource['website']['key'];
    $get=static fn($key)=>$ledger->handle(8,['step'=>'detail','key'=>$key])['job'];
    $webJob=$get($key);
    $approve=['step'=>'approve','key'=>$key,'version'=>$webJob['version'],'confirm'=>true,'type'=>'e_archive'];
    denyOrder(fn()=>$ledger->handle(8,['confirm'=>false]+$approve));
    denyOrder(fn()=>$ledger->handle(8,['version'=>0]+$approve));
    $changed=true;denyOrder(fn()=>$ledger->handle(8,$approve));$changed=false;
    $approved=$ledger->handle(8,$approve)['job'];
    checkOrder($approved['state']==='approved'&&$approved['approval']['by']===8&&$checks===2,'approval');
    denyOrder(fn()=>$ledger->handle(8,$approve));
    $put('omnigo','LAST',['billing'=>null]);
    $ledger->run();checkOrder(count($offers)===13,'oversell');
    $db->run("UPDATE website_orders SET status='cancelled'");
    $ledger->run();
    checkOrder($get($key)['hold']===[]&&$get($key)['state']==='cancelled','cancel');
    $last=$get(Omnigo\FiestaParasutOrderSource::key('omnigo','LAST'));
    checkOrder(array_sum($last['hold'])===2&&$last['state']==='review','missing buyer hold');
    $ledger->handle(8,['step'=>'billing','confirm'=>true,'key'=>$last['key'],'version'=>$last['version'],'buyer'=>$billing]);
    $ledger->run();checkOrder(count($offers)===14,'billing completion');
    $manual=['step'=>'draft','date'=>'2026-12-30','due'=>'2026-12-31','type'=>'e_archive','buyer'=>$billing,
        'lines'=>[['id'=>'11','price'=>10000,'quantity'=>2,'discount'=>10]]];
    $draft=$ledger->handle(8,$manual)['job'];
    checkOrder($draft['order']['total']===21600&&$draft['state']==='manual','manual total');
    denyOrder(fn()=>$ledger->handle(8,['key'=>$draft['key'],'version'=>1]+$approve));
    $ledger->run();
    checkOrder(count($offers)===14&&$ledger->handle(8,['filter'=>'manual'])['total']===1,'manual isolation');
    checkOrder(!$db->one("SELECT name FROM sqlite_master WHERE name='fiesta_parasut_orders'"),'source schema changed');
    foreach($repository->all('SELECT payload FROM fiesta_parasut_orders') as $stored)checkOrder(!str_contains($stored['payload'],'Alıcı'),'encryption');
    $db->pdo->exec("CREATE TABLE inventory_listings(company_id INT,sku TEXT,listing_key TEXT,remote_id TEXT,provider TEXT,source_quantity INT,evidence TEXT,observed_at TEXT);
        CREATE TABLE marketplace_stock_requests(company_id INT,listing_key TEXT,state TEXT)");
    $evidence=json_encode(['skuConfirmed'=>true,'identityVerified'=>true,'saleActive'=>true,'stockWriteEligible'=>true],JSON_THROW_ON_ERROR);
    foreach(Omnigo\MarketplaceStockJob::CHANNELS as $provider=>$label){
        $db->run('INSERT INTO inventory_listings VALUES(4,?,?,?,?,26,?,?)',['FA12','key-'.$provider,'remote-'.$provider,$label,$evidence,gmdate('c')]);
    }
    $id=$bySource['n11']['key'];
    $exec=static fn(string $step,array $data=[],int $actor=8)=>$ledger->handle($actor,$data+['step'=>$step,'key'=>$id,'version'=>$get($id)['version'],'confirm'=>true])['job'];
    $exec('approve',['type'=>'e_invoice']);
    $fields=['options'=>['tax'=>'12345678901','city'=>'Kayseri','district'=>'Talas','scenario'=>'commercial','shipping'=>'pickup',
        'url'=>'https://test.invalid','platform'=>'Kart','payment'=>'ODEMEARACISI','paidOn'=>gmdate('Y-m-d')]];
    $consent=['irreversible'=>true,'reference'=>$get($id)['order']['reference']];
    denyOrder(fn()=>$exec('issue',$consent));
    $preview=$exec('prepare',$fields);
    checkOrder(!isset($preview['fiscal']['proof'])&&!isset($get($id)['fiscal']['proof']),'proof leaked');
    denyOrder(fn()=>$exec('issue',['reference'=>'x']+$consent));denyOrder(fn()=>$exec('issue',$consent,9));
    denyOrder(fn()=>$exec('issue',['irreversible'=>false]+$consent));
    $exec('reopen');denyOrder(fn()=>$exec('issue',$consent));
    $exec('approve',['type'=>'e_archive']);$exec('prepare',$fields);
    $ledger->run();checkOrder($calls===['prepareDocument','prepareDocument'],'automatic issue');
    $loseResponse=true;
    $sent=$exec('issue',$consent);
    checkOrder($sent['state']==='document_pending','uncertain response');
    denyOrder(fn()=>$exec('issue',$consent));
    $wrongBalance=true;checkOrder($exec('refresh')['state']==='document_review','wrong balance accepted');
    $wrongBalance=false;
    $waiting=$exec('refresh');
    checkOrder($waiting['state']==='stock_waiting'&&array_sum($waiting['hold'])===2,'premature release');
    $stock['time']=time()+1;
    foreach($stock['rows'] as &$card)$card['quantity']=$card['available']=24;
    unset($card);
    $beforeSettlement=$repository->one('SELECT * FROM fiesta_parasut_orders WHERE job_key=?',[$id]);
    $renewed=new FiestaParasutOrders($db,$cipher,$stock,$mock,$lock,$repository,$document);
    $final=$renewed->handle(8,['step'=>'refresh','key'=>$id,'version'=>$waiting['version'],'confirm'=>true])['job'];
    checkOrder($final['state']==='issued'&&!$final['hold']&&$final['fiscal']['balances'][11]===24,'inventory double debit');
    checkOrder(!$final['sync']['enabled']&&count($final['sync']['targets'])===11&&array_unique(array_column($final['sync']['targets'],'quantity'))===[0],'reserved quantities');
    $renewed->run();checkOrder(array_count_values($calls)['issueDocument']===1&&!$db->all('SELECT * FROM marketplace_stock_requests'),'live side effect');
    $gateway=new class implements Omnigo\MarketplaceStockGateway{
        public int $writes=0;public int $quantity=26; public string $provider='';public bool $lose=false;
        public function read(array $configuration,string $sku,int $deadline):array{
            return ['merchantSku'=>$sku,'saleActive'=>true,'remoteIds'=>['remote-'.$this->provider],
                'quantity'=>$this->quantity,'configuredQuantity'=>$this->quantity];
        }
        public function submit(array $configuration,array $listing,int $quantity,int $deadline):string{
            $this->writes++;$this->quantity=$quantity;
            if($this->lose)throw new RuntimeException('lost response');
            return 'mock';
        }
        public function status(array $configuration,string $receipt,int $deadline):string{return 'done';}
    };
    $sync=new Omnigo\FiestaParasutStockSync($db,static function(string $p)use($gateway){
        $gateway->provider=$p;
        return [$gateway,['enabled'=>true]];
    });
    // Replay a separate, in-memory settlement from the exact same checkpoint with fake channel adapters.
    $repository->pdo->beginTransaction();
    try{
        $repository->run('UPDATE fiesta_parasut_orders SET payload=?,version=?,state=? WHERE job_key=?',
            [$beforeSettlement['payload'],$beforeSettlement['version'],$beforeSettlement['state'],$id]);
        $channels=[];
        foreach(FiestaParasutOrderFlow::CHANNELS as $provider){
            $channels[$provider]=clone $gateway;
            $channels[$provider]->provider=$provider;
        }
        $active=new Omnigo\FiestaParasutStockSync($db,static fn(string $channel)=>[$channels[$channel],['enabled'=>true]]);
        $worker=new FiestaParasutOrders($db,$cipher,$stock,$mock,$lock,$repository,$document,$active);
        $combined=$worker->handle(8,['step'=>'refresh','key'=>$id,'version'=>$waiting['version'],'confirm'=>true])['job'];
        checkOrder($combined['state']==='syncing'&&array_count_values(array_column($combined['sync']['targets'],'state'))===['accepted'=>11],'receipt checkpoint');
        $scope='fiesta-orders:'.$id;
        $row=$repository->one('SELECT payload FROM fiesta_parasut_orders WHERE job_key=?',[$id]);
        $task=$cipher->open(4,$scope,$row['payload']);
        $task['next']=time()-1;
        $repository->run('UPDATE fiesta_parasut_orders SET payload=? WHERE job_key=?',[$cipher->seal(4,$scope,$task),$id]);
        $worker->run();$worker->run();
        $completed=$get($id);
        checkOrder($completed['state']==='issued'&&array_count_values(array_column($completed['sync']['targets'],'state'))===['verified'=>11],'end-to-end readback');
        checkOrder(array_sum(array_column($channels,'writes'))===11&&array_count_values($calls)['issueDocument']===1,'repeat after cron');
    }finally{$repository->pdo->rollBack();}
    $plans=$sync->targets($stock['rows'],[11=>24],[],'123');
    checkOrder(count($plans)===11&&count(array_unique(array_column($plans,'id')))===11,'plan count');
    $checkpoint=static function(array $state):void{checkOrder($state['state']==='sending','missing checkpoint');};
    foreach($plans as $plan){
        $gateway->quantity=26;
        $accepted=$sync->advance($plan,$checkpoint,time()+20);
        checkOrder($accepted['state']==='accepted'&&$gateway->quantity===24,'not absolute');
        $verified=$sync->advance($accepted,$checkpoint,time()+20);
        checkOrder($verified['state']==='verified'&&$sync->advance($verified,$checkpoint,time()+20)===$verified,'receipt or replay');
    }
    checkOrder($gateway->writes===11,'repeated writes');
    $gateway->quantity=26;$gateway->lose=true;
    $unknown=$sync->advance($plans[0],$checkpoint,time()+20);
    checkOrder($unknown['state']==='uncertain'&&$sync->advance($unknown,$checkpoint,time()+20)===$unknown&&$gateway->writes===12,'ambiguous retry');
    $db->run("INSERT INTO inventory_listings SELECT * FROM inventory_listings WHERE provider='n11'");
    $db->run("INSERT INTO marketplace_stock_requests VALUES(4,'key-trendyol','uncertain')");
    $db->run("UPDATE inventory_listings SET observed_at='2022-01-01' WHERE provider='Hepsiburada'");
    $states=array_column($sync->targets($stock['rows'],[11=>24],[],'123'),'state','provider');
    checkOrder($states['trendyol']==='busy'&&$states['n11']==='ambiguous'&&$states['hepsiburada']==='stale','listings');
    $lookup=new Omnigo\FiestaParasutStockSync($db,static function(string $p)use($gateway){
        $gateway->provider=$p;
        return [$gateway,['enabled'=>true]];
    },true);
    $destinations=array_column($lookup->targets($stock['rows'],[11=>24],[],'124'),null,'provider');
    $destination=$destinations['hepsiburada'];
    checkOrder($destination['state']==='ready'&&$destinations['n11']['state']==='ambiguous'&&$destinations['trendyol']['state']==='busy','destination checks');
    $gateway->lose=false;
    $gateway->quantity=24;
    checkOrder($lookup->advance($destination,$checkpoint,time()+20)['state']==='verified'&&$gateway->writes===12,'duplicate absolute write');
    $gateway->quantity=15;
    checkOrder($lookup->advance($destination,$checkpoint,time()+20)['state']==='blocked'&&$gateway->writes===12,'changed destination');
    $gateway->quantity=26;
    $accepted=$lookup->advance($destination,$checkpoint,time()+20);
    checkOrder($accepted['state']==='accepted'&&$gateway->quantity===24&&$gateway->writes===13,'confirmed destination');
    checkOrder($lookup->advance($accepted,$checkpoint,time()+20)['state']==='verified'&&$gateway->writes===13,'readback');
    echo "PASS fiscal preflight, explicit consent, lost response, held stock, 11 simulated channel submissions and readbacks, blocked stale, duplicate and uncertain listings\n";

    echo "PASS 13 source adapters, price projection, encrypted billing, cutoff, holds, cancellation, deduplication, manual drafts and local approval\n";
}finally{
    foreach($files as $file)if(is_file($file))unlink($file);
}

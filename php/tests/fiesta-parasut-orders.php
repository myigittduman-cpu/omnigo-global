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
    $ledger=new FiestaParasutOrders($db,$cipher,$stock,$mock,$lock,$repository);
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
    echo "PASS 13 source adapters, price projection, encrypted billing, cutoff, holds, cancellation, deduplication, manual drafts and local approval\n";
}finally{
    foreach($files as $file)if(is_file($file))unlink($file);
}

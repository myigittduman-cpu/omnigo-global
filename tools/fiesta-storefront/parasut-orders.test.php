<?php
declare(strict_types=1);
use Omnigo\{Database,DeliveryCipher,WebsiteSchema,WebsiteOrders,FiestaWebOrders,ParasutConnectionCheck,CommerceTransport,HttpError};

function expectInvoice(bool $ok):void
{
    if(!$ok)throw new RuntimeException('Unexpected invoice check outcome.');
}
function rejectInvoice(Closure $action,int $status):void
{
    try{$action();}catch(HttpError $error){expectInvoice($error->getCode()===$status);return;}
    throw new RuntimeException('Invalid invoice accepted.');
}
try{
    $root=dirname(__DIR__,2).'/php';
    require $root.'/bootstrap.php';
    $orderFile=realpath(($argv[1]??'').'/src/WebsiteOrders.php');
    if(!$orderFile)throw new RuntimeException('Supply an assembled website directory.');
    require_once $orderFile;
    $db=new Database(['dsn'=>'sqlite::memory:']);
    $schema=file_get_contents($root.'/tests/schema.sqlite.sql');
    if($schema===false)throw new RuntimeException('Missing fixture schema.');
    $db->pdo->exec($schema);
    WebsiteSchema::install($db);
    $cipher=DeliveryCipher::withKey(random_bytes(32));
    $project=FiestaWebOrders::PROJECT;
    $order=str_repeat('a',24);
    $actor=['id'=>1];
    $db->run("INSERT INTO companies VALUES(4,'FIESTA ANKASTRE')");
    $db->run("INSERT INTO users VALUES(1,'panel@example.test','Panel','x','client',4)");
    $db->run("INSERT INTO website_projects(project_key,company_id,payload,domain_token,created,updated) VALUES(?,4,'{}',?,?,?)",
        [$project,bin2hex(random_bytes(24)),gmdate('c'),gmdate('c')]);
    $add=function(string $key,string $stage,string $status)use($db,$cipher,$project){
        $data=$cipher->seal(4,$project.':'.$key,['stage'=>$stage,'events'=>[]]);
        $db->run("INSERT INTO website_orders VALUES(?,?,?,?,'paytr',?,?,?, ?,?)",
            [$project,$key,bin2hex(random_bytes(16)),bin2hex(random_bytes(32)),$status,2598,$data,gmdate('c'),gmdate('c')]);
    };
    $add($order,'approved','paid');
    $orders=new WebsiteOrders($db,$cipher);
    $count=0;$race=false;
    $http=new CommerceTransport(function($method,$url)use(&$count,&$order,&$race,$db){
        expectInvoice($method==='GET'&&$url==='https://api.parasut.com/v4/42/sales_invoices/123');
        $count++;
        if($race)$db->run("UPDATE website_orders SET status='returned' WHERE order_key=?",[$order]);
        return ['status'=>200,'body'=>['data'=>['type'=>'sales_invoices','id'=>'123','attributes'=>[
            'item_type'=>'invoice','currency'=>'TRL','order_no'=>'OG-'.strtoupper($order),'net_total'=>'25.98',
            'issue_date'=>(new DateTimeImmutable('now',new DateTimeZone('Europe/Istanbul')))->format('Y-m-d'),
            'invoice_no'=>'SYNTHETIC-1','archived'=>false]]]];
    });
    $check=new ParasutConnectionCheck($db,$cipher,$http);
    $link=static fn(string $key)=>$orders->linkParasut(4,$project,$key,'123',$actor,$check);
    expectInvoice(!$orders->detail(4,$project,$order)['parasutConfigured']);
    rejectInvoice(fn()=>$link($order),409);
    $db->run("INSERT INTO application_preferences VALUES('parasut_live:4',?,1,?)",
        [$cipher->seal(4,'parasut_live:4',['mode'=>'live','companyId'=>'42','accessToken'=>'synthetic-access','expiresAt'=>time()+300]),time()]);
    expectInvoice($orders->detail(4,$project,$order)['parasutConfigured']);
    foreach([['new','paid'],['approved','awaiting_card'],['shipped','returned'],['approved','cancelled']] as [$stage,$status]){
        $key=bin2hex(random_bytes(12));$add($key,$stage,$status);rejectInvoice(fn()=>$link($key),409);
    }
    expectInvoice($count===0);
    $invoice=$link($order);
    expectInvoice($invoice['source']==='parasut'&&$invoice['amountCents']===2598&&$invoice['reference']==='SYNTHETIC-1');
    expectInvoice($link($order)===$invoice&&$count===1);
    $saved=$orders->detail(4,$project,$order);
    expectInvoice($saved['invoice']===$invoice&&$saved['status']==='paid'&&$saved['stage']==='approved'&&count($saved['events'])===1);
    $order=str_repeat('b',24);$add($order,'approved','paid');
    rejectInvoice(fn()=>$link($order),409);
    expectInvoice(!isset($orders->detail(4,$project,$order)['invoice']));
    $race=true;
    rejectInvoice(fn()=>$link($order),409);
    expectInvoice(!isset($orders->detail(4,$project,$order)['invoice']));
    expectInvoice((int)$db->one('SELECT COUNT(*) n FROM audit')['n']===1);
    $order=str_repeat('c',24);$add($order,'approved','paid');
    $manual=$orders->recordDocument(4,$project,$order,['document'=>'invoice','parasutId'=>'123','source'=>'parasut',
        'issued'=>$invoice['issued'],'amountCents'=>2598,'reference'=>'MANUAL-1'],$actor);
    expectInvoice($manual['source']==='manual'&&!isset($manual['parasutId']));
    echo "Fiesta order invoice link, duplicate, status, race and manual entry checks passed.\n";
}catch(Throwable $error){
    fwrite(STDERR,get_class($error).' '.basename($error->getFile()).':'.$error->getLine().' '.$error->getMessage()."\n");
    exit(1);
}

<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';require __DIR__.'/support/http-fixture-schema.php';
use Omnigo\{Database,CommerceSchema,CommerceConnections,CommerceTransport,CommerceFailure,CommerceQueue,CommerceOAuth,CommerceWorker,CommercePayments,CommerceInvoice,CommerceCheckout,PaytrGateway,IyzicoGateway,ParasutGateway,DeliveryCipher,WebsiteSchema,WebsiteProjects,HttpError,BackupArchive};
function check(bool $condition,string $message='Doğrulama başarısız.'):void{if(!$condition)throw new RuntimeException($message);}
function reject(callable $fn,int $status=0):Throwable{try{$fn();}catch(HttpError|CommerceFailure $e){check(!$status||$e->getCode()===$status||($e instanceof CommerceFailure&&$e->status===$status),'Beklenen hata kodu farklı.');return $e;}throw new RuntimeException('İşlem reddedilmedi.');}
function fixture():array{
 $db=new Database(['dsn'=>'sqlite::memory:']);$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));installHttpFixtureSchema($db);CommerceSchema::install($db);WebsiteSchema::install($db);
 $db->run("INSERT INTO companies VALUES(1,'Korunan A'),(2,'Pilot'),(3,'Diğer'),(4,'Korunan B')");$db->run("INSERT INTO users VALUES(1,'admin@example.test','Yönetici','x','admin',NULL),(2,'client@example.test','Müşteri','x','client',2)");
 return [$db,DeliveryCipher::withKey(random_bytes(32)),['id'=>1,'role'=>'admin','token'=>str_repeat('a',64)]];
}
function configurations():array{return ['paytr'=>['mode'=>'test','merchantId'=>'12345','merchantKey'=>'synthetic-paytr-key','merchantSalt'=>'synthetic-paytr-salt'],'iyzico'=>['mode'=>'test','apiKey'=>'synthetic-iyzico-key','secretKey'=>'synthetic-iyzico-secret'],'parasut'=>['mode'=>'test','clientId'=>'synthetic-client','clientSecret'=>'synthetic-client-secret','companyId'=>'42','accessToken'=>'synthetic-access','refreshToken'=>'synthetic-refresh','expiresAt'=>time()+300,'refreshExpiresAt'=>time()+3600]];}
function order():array{return ['amountCents'=>2598,'ip'=>'127.0.0.1','buyer'=>['name'=>'Deneme','surname'=>'Alıcı','email'=>'buyer@example.test','phone'=>'+905551112233','address'=>'Test adresi','city'=>'Ankara','identityNumber'=>'11111111111'],'lines'=>[['key'=>str_repeat('b',64),'title'=>'Türkçe ürün','unitCents'=>1299,'quantity'=>2]]];}
function response(array $body,int $status=200,int $retry=0):array{return ['status'=>$status,'body'=>$body,'retryAfter'=>$retry];}
$tests=[];
$tests['PayTR imza, kuruş ve sepet sözleşmesi']=function(){
 $c=configurations()['paytr'];$o=order();$seen=null;$http=new CommerceTransport(function($method,$url,$headers,$body)use(&$seen){check($method==='POST'&&$url==='https://www.paytr.com/odeme/api/get-token');parse_str($body,$seen);return response(['status'=>'success','token'=>str_repeat('t',32)]);});
 $r=(new PaytrGateway($http))->initialize($c,$o,'OG123','https://portal.example.test/return');
 check(json_decode(base64_decode($seen['user_basket']),true)===[['Türkçe ürün','12.99',2]]);check($seen['payment_amount']==='2598'&&$seen['test_mode']==='1'&&$seen['debug_on']==='0');
 $expected=base64_encode(hash_hmac('sha256','12345'.'127.0.0.1'.'OG123'.'buyer@example.test'.'2598'.$seen['user_basket'].'1'.'0'.'TL'.'1'.'synthetic-paytr-salt','synthetic-paytr-key',true));check(hash_equals($expected,$seen['paytr_token']));check($r['paymentStatus']==='awaiting');
 reject(fn()=>(new PaytrGateway($http))->initialize([...$c,'mode'=>'live'],$o,'OG123','https://portal.example.test/return'));
};
$tests['PayTR bildirim sahteciliği ve tutar/ortam kontrolü']=function(){
 $c=configurations()['paytr'];$post=['merchant_oid'=>'OG123','status'=>'success','total_amount'=>'2598','test_mode'=>'1'];$post['hash']=base64_encode(hash_hmac('sha256','OG123'.$c['merchantSalt'].'success2598',$c['merchantKey'],true));
 check(PaytrGateway::verify($c,$post,'OG123',2598)==='test_paid');reject(fn()=>PaytrGateway::verify($c,[...$post,'hash'=>'bad'],'OG123',2598),403);reject(fn()=>PaytrGateway::verify($c,$post,'OG123',2597),409);reject(fn()=>PaytrGateway::verify($c,[...$post,'test_mode'=>'0'],'OG123',2598),409);
};
$tests['iyzico gerçek JSON üzerinden yetki ve yanıt imzası']=function(){
 $c=configurations()['iyzico'];$o=order();$http=new CommerceTransport(function($m,$url,$headers,$body)use($c){$v=json_decode($body,true);check($v['price']==='25.98'&&$v['basketItems'][0]['price']==='25.98');$h=[];foreach($headers as $header){[$k,$value]=explode(': ',$header,2);$h[$k]=$value;}check($h['Authorization']===IyzicoGateway::authorization(parse_url($url,PHP_URL_PATH),$body,$c,$h['x-iyzi-rnd']));return response(['status'=>'success','token'=>'synthetic-token','signature'=>IyzicoGateway::signature([$v['conversationId'],'synthetic-token'],$c['secretKey']),'paymentPageUrl'=>'https://sandbox-cpp.iyzipay.com?token=synthetic-token']);});
 $r=(new IyzicoGateway($http))->initialize($c,$o,'OG123','https://portal.example.test/callback');check($r['paymentStatus']==='awaiting');
 $base=['paymentStatus'=>'SUCCESS','paymentId'=>'101','currency'=>'TRY','basketId'=>'OG123','conversationId'=>'OG123','paidPrice'=>'25.98','price'=>'25.98','token'=>'synthetic-token'];
 $signed=function($r)use($c){$r['signature']=IyzicoGateway::signature(array_values($r),$c['secretKey']);return $r;};
 $gateway=fn($r)=>new IyzicoGateway(new CommerceTransport(fn()=>response($r)));
 check($gateway($signed($base))->retrieve($c,'OG123','synthetic-token',2598)['paymentStatus']==='test_paid');
 reject(fn()=>$gateway([...$signed($base),'price'=>'1.00'])->retrieve($c,'OG123','synthetic-token',2598));reject(fn()=>$gateway($signed([...$base,'currency'=>'USD']))->retrieve($c,'OG123','synthetic-token',2598));
 reject(fn()=>$gateway($signed([...$base,'conversationId'=>'OTHER']))->retrieve($c,'OG123','synthetic-token',2598));
};
$tests['Adres izin listesi, oran sınırı ve gizli hata gövdeleri']=function(){
 $calls=0;$http=new CommerceTransport(function()use(&$calls){$calls++;return response([]);});foreach(['http://www.paytr.com','https://evil.example.test','https://www.paytr.com@evil.example.test','https://www.paytr.com:443/a','https://www.paytr.com/a#x'] as $url)reject(fn()=>$http->send('POST',$url));check($calls===0);
 $e=reject(fn()=>CommerceTransport::accept(response(['error'=>'SECRET-CUSTOMER-DATA'],429,90)),429);check($e instanceof CommerceFailure&&$e->retry&&$e->retryAfter===90&&!str_contains($e->getMessage(),'SECRET'));
 check(!reject(fn()=>CommerceTransport::accept(response([],403)),403)->retry);check(CommerceTransport::cents('1234.56')===123456);foreach(['1,50','1e2','-1.00','1.001'] as $money)reject(fn()=>CommerceTransport::cents($money));
};
$tests['Bağlantılar şifreli, sürümlü ve yalnız yöneticiye açık']=function(){
 [$db,$cipher,$admin]=fixture();$connections=new CommerceConnections($db,$cipher);$c=configurations()['paytr'];$r=$connections->save(2,'paytr',[...$c,'version'=>0],$admin);check($r['version']===1&&!$r['liveEnabled']);
 $raw=$db->one('SELECT payload FROM commerce_connections')['payload'];check(!str_contains($raw,$c['merchantKey']));check(!str_contains(json_encode($r),$c['merchantKey']));check(!str_contains(json_encode($db->all('SELECT * FROM audit')),$c['merchantSalt']));
 reject(fn()=>$connections->save(2,'paytr',[...$c,'version'=>1],['id'=>2,'role'=>'client']),403);reject(fn()=>$connections->save(2,'paytr',[...$c,'version'=>0],$admin),409);reject(fn()=>$connections->save(2,'paytr',[...$c,'version'=>1,'mode'=>'live'],$admin),409);
 $connections->save(2,'paytr',['version'=>1,'merchantId'=>'12345'],$admin);check($connections->read(2,'paytr')['configuration']['merchantKey']===$c['merchantKey']);check($connections->read(3,'paytr')===null);
};
$tests['Kuyruk tekilleştirme, şirket sınırı, süreli kilit ve geri bekleme']=function(){
 [$db,$cipher]=fixture();(new CommerceConnections($db,$cipher))->write(2,'paytr',configurations()['paytr'],1);$now=1000;$q=new CommerceQueue($db,$cipher,function()use(&$now){return $now;});$key=str_repeat('d',64);$j=$q->enqueue(2,'paytr','checkout',$key,order());check($q->enqueue(2,'paytr','checkout',$key,order())['key']===$j['key']);reject(fn()=>$q->enqueue(2,'paytr','checkout',$key,[...order(),'amountCents'=>1]),409);reject(fn()=>$q->read(3,$j['key']),404);
 $one=$q->claim();check($one['attempts']===1&&$q->claim()===null);$q->fail($one,new CommerceFailure('İstek sınırı.',true,90));check($q->read(2,$j['key'])['nextRun']===1090&&$q->claim()===null);$now=1090;$two=$q->claim();check($two['attempts']===2);check(!$q->complete($one,[]));$now+=121;$three=$q->claim();check(!$q->complete($two,[])&&$q->complete($three,['ok'=>true]));check($q->read(2,$j['key'])['state']==='completed');
};
$tests['Bağlantı kartı yalnız seçilen mağazanın güncel sürümdeki test sonucunu gösterir']=function(){
 [$db,$cipher]=fixture();$connections=new CommerceConnections($db,$cipher);
 $health=new Omnigo\CommerceConnectionHealth($db,$connections);
 $read=fn(int $company,bool $enabled=true)=>array_column($health->read($company,$enabled),null,'provider');
 check($read(2,false)['paytr']['state']==='disabled');
 check($read(2)['paytr']['state']==='unconfigured');
 $connections->write(2,'paytr',configurations()['paytr'],1);
 check($read(2)['paytr']['state']==='configured');
 $queue=new CommerceQueue($db,$cipher);
 $queue->enqueue(2,'paytr','checkout',str_repeat('d',64),order());
 check($queue->complete($queue->claim(),['ok'=>true]));
 $result=$read(2)['paytr'];
 check($result['state']==='verified'&&$result['operation']==='checkout'&&!$result['liveEnabled']);
 check($read(3)['paytr']['state']==='unconfigured');
 $connections->write(2,'paytr',configurations()['paytr'],2);
 check($read(2)['paytr']['state']==='configured');
};
$tests['OAuth PKCE, şirket/oturum bağlama ve tek kullanım']=function(){
 [$db,$cipher,$admin]=fixture();(new CommerceConnections($db,$cipher))->write(2,'parasut',configurations()['parasut'],1);$q=new CommerceQueue($db,$cipher);$oauth=new CommerceOAuth($db,$cipher,$q,'https://portal.example.test/commerce-setup.html?company=2');$start=$oauth->start(2,$admin);parse_str(parse_url($start['url'],PHP_URL_QUERY),$params);check($params['code_challenge_method']==='S256'&&str_contains($params['scope'],'offline_access'));$r=$db->one('SELECT * FROM commerce_oauth');$p=$cipher->open(2,'commerce-oauth:'.$r['state_hash'],$r['payload']);check($params['code_challenge']===rtrim(strtr(base64_encode(hash('sha256',$p['verifier'],true)),'+/','-_'),'='));
 $input=['state'=>$params['state'],'code'=>'synthetic-code'];reject(fn()=>$oauth->finish(3,$admin,$input),403);reject(fn()=>$oauth->finish(2,[...$admin,'token'=>str_repeat('b',64)],$input),403);check($oauth->finish(2,$admin,$input)['state']==='pending');reject(fn()=>$oauth->finish(2,$admin,$input),403);check(!str_contains($db->one('SELECT payload FROM commerce_jobs')['payload'],'synthetic-code'));
};
$tests['Paraşüt OAuth süreleri ve firma yetkisi']=function(){
 $c=configurations()['parasut'];$g=new ParasutGateway(new CommerceTransport(fn()=>response(['access_token'=>'synthetic-new-access','refresh_token'=>'synthetic-new-refresh','token_type'=>'Bearer','expires_in'=>271,'refresh_expires_in'=>917])));$tokens=$g->token($c,['grant_type'=>'authorization_code','code'=>'x','code_verifier'=>'y','redirect_uri'=>'https://portal.example.test/callback']);check(abs($tokens['expiresAt']-time()-271)<2&&abs($tokens['refreshExpiresAt']-time()-917)<2);
 reject(fn()=>(new ParasutGateway(new CommerceTransport(fn()=>response(['data'=>['relationships'=>['companies'=>['data'=>[['id'=>'99']]]]]]))))->scope($c));
};
$tests['Yedi pazaryeri, zorunlu KDV/eşleme ve aynı sipariş kimliği']=function(){
 [$db,$cipher]=fixture();$order=['externalId'=>'ORDER-1','createdAt'=>'2026-12-02T09:00:00Z','grossCents'=>12000,'products'=>[['sku'=>'P1','title'=>'Ürün','quantity'=>2,'grossCents'=>12000]]];$input=['contactId'=>'7','issueDate'=>'2026-12-02','products'=>['P1'=>['id'=>'8','vatRate'=>20]]];
 foreach(array_keys(Omnigo\OrderList::PROVIDERS) as $provider){$db->run('INSERT INTO records(company_id,kind,payload,updated) VALUES(?,?,?,?)',[2,'order_'.$provider,json_encode($order),gmdate('c')]);$input['orderId']=(int)$db->pdo->lastInsertId();$v=CommerceInvoice::marketplace($db,2,$input);check($v['document']['data']['relationships']['details']['data'][0]['attributes']['unit_price']==='50.0000');reject(fn()=>CommerceInvoice::marketplace($db,3,$input),404);}
 $a=CommerceInvoice::marketplace($db,2,$input);$b=[...$a,'orderId'=>-999];check(CommerceInvoice::requestKey($a)===CommerceInvoice::requestKey($b));reject(fn()=>CommerceInvoice::marketplace($db,2,[...$input,'products'=>[]]),409);$order['grossCents']=12001;reject(fn()=>CommerceInvoice::document($order,$input),409);
};
$tests['Paraşüt kesilen POST sonrası aynı UUID ile güvenli tekrar']=function(){
 $calls=[];$created=false;$uuid=CommerceInvoice::uuid(str_repeat('e',32));$http=new CommerceTransport(function($m,$u,$h,$b)use(&$calls,&$created,$uuid){$calls[]=[$m,$u];if(str_contains($u,'/me?'))return response(['data'=>['relationships'=>['companies'=>['data'=>[['id'=>'42']]]]]]);if($m==='GET')return $created?response(['data'=>['type'=>'sales_invoices','id'=>'99']]):response([],404);check(json_decode($b,true)['data']['relationships']['external_reference_key']['data']['attributes']['key']===$uuid);$created=true;throw new CommerceFailure('Bağlantı kesildi.',true,30);});$g=new ParasutGateway($http);reject(fn()=>$g->invoice(configurations()['parasut'],['data'=>['type'=>'sales_invoices']],$uuid));check($g->invoice(configurations()['parasut'],['data'=>['type'=>'sales_invoices']],$uuid)['remoteId']==='99');check(count(array_filter($calls,fn($v)=>$v[0]==='POST'))===1);
};
$tests['Ödeme işçisi, tekrar bildirim ve site faturası']=function(){
 [$db,$cipher]=fixture();$q=new CommerceQueue($db,$cipher);$c=configurations()['paytr'];(new CommerceConnections($db,$cipher))->write(2,'paytr',$c,1);$j=$q->enqueue(2,'paytr','checkout',str_repeat('f',64),order());$http=new CommerceTransport(fn()=>response(['status'=>'success','token'=>str_repeat('t',32)]));check((new CommerceWorker($db,$cipher,$http,'https://portal.example.test'))->run());$post=['merchant_oid'=>'OG'.$j['key'],'status'=>'success','total_amount'=>'2598','test_mode'=>'1'];$post['hash']=base64_encode(hash_hmac('sha256',$post['merchant_oid'].$c['merchantSalt'].'success2598',$c['merchantKey'],true));$payments=new CommercePayments($db,$cipher);$payments->paytr($post);$payments->paytr($post);check($q->read(2,$j['key'])['result']['paymentStatus']==='test_paid');
 $v=CommerceInvoice::website($db,$cipher,2,['paymentJob'=>$j['key'],'contactId'=>'7','issueDate'=>'2026-12-02','products'=>[str_repeat('b',64)=>['id'=>'8','vatRate'=>20]]]);check($v['source']==='website');reject(fn()=>$payments->settle($j['key'],'failed'),409);check((int)$db->one('SELECT COUNT(*) n FROM inventory_products')['n']===0);
};
$tests['Bağlantı değişince eski iş gönderilmez, yedekten işler otomatik başlamaz']=function(){
 [$db,$cipher]=fixture();$c=new CommerceConnections($db,$cipher);$c->write(2,'paytr',configurations()['paytr'],1);$q=new CommerceQueue($db,$cipher);$j=$q->enqueue(2,'paytr','checkout',str_repeat('1',64),order());$c->write(2,'paytr',configurations()['paytr'],2);$calls=0;$http=new CommerceTransport(function()use(&$calls){$calls++;return response([]);});(new CommerceWorker($db,$cipher,$http,'https://portal.example.test'))->run();check($calls===0&&$q->read(2,$j['key'])['state']==='failed');foreach(['pending','retry','running'] as $state){$r=BackupArchive::restoredRow('commerce_jobs',['state'=>$state,'lease_token'=>'old','lease_until'=>999]);check($r['state']==='held'&&$r['lease_token']===null);}check(BackupArchive::restoredRow('commerce_oauth',['used'=>0,'expires'=>999])['used']===1);
};
$tests['Yayımlanan fiyat esastır; taslak fiyatı ve tarayıcı toplamı alınmaz']=function(){
 [$db,$cipher,$admin]=fixture();$projects=new WebsiteProjects($db);$draft=$projects->create(2,$admin);$site=$draft['site'];$site['brand']='Deneme';$site['heroTitle']='Deneme başlığı';$site['catalog']=[['key'=>str_repeat('a',64),'title'=>'Ürün','sku'=>'WEB1','priceCents'=>1299,'imageKey'=>null,'description'=>'','categoryId'=>'']];$projects->save(2,$draft['key'],['version'=>1,'site'=>$site],$admin);$projects->publish(2,$draft['key'],['version'=>2],$admin);$input=['site'=>$draft['key'],'items'=>[['key'=>str_repeat('a',64),'quantity'=>2,'priceCents'=>1]],'buyer'=>order()['buyer'],'amountCents'=>1];check(CommerceCheckout::website($db,2,$input)['amountCents']===2598);foreach([1,3,4] as $company)reject(fn()=>CommerceCheckout::website($db,$company,$input),404);
};
$tests['Paraşüt 401 durumunda yalnız bir yenileme ve kaynak değişikliği koruması']=function(){
 [$db,$cipher]=fixture();$connections=new CommerceConnections($db,$cipher);$connections->write(2,'parasut',configurations()['parasut'],1);$q=new CommerceQueue($db,$cipher);$order=['externalId'=>'ORDER-REFRESH','createdAt'=>'2026-12-02T09:00:00Z','grossCents'=>12000,'products'=>[['sku'=>'P1','title'=>'Ürün','quantity'=>2,'grossCents'=>12000]]];$db->run('INSERT INTO records(company_id,kind,payload,updated) VALUES(?,?,?,?)',[2,'order_n11',json_encode($order),gmdate('c')]);$id=(int)$db->pdo->lastInsertId();$input=['orderId'=>$id,'contactId'=>'7','issueDate'=>'2026-12-02','products'=>['P1'=>['id'=>'8','vatRate'=>20]]];$invoice=CommerceInvoice::marketplace($db,2,$input);$j=$q->enqueue(2,'parasut','invoice',CommerceInvoice::requestKey($invoice),$invoice);$refresh=0;$scope=0;
 $http=new CommerceTransport(function($m,$u,$h,$b)use(&$refresh,&$scope){if(str_contains($u,'/token')){$refresh++;return response(['access_token'=>'rotated-access','refresh_token'=>'rotated-refresh','token_type'=>'Bearer','expires_in'=>300,'refresh_expires_in'=>600]);}if(str_contains($u,'/me?')){if(++$scope===1)return response([],401);return response(['data'=>['relationships'=>['companies'=>['data'=>[['id'=>'42']]]]]]);}if($m==='GET')return response([],404);return response(['data'=>['type'=>'sales_invoices','id'=>'88']],201);});
 (new CommerceWorker($db,$cipher,$http,'https://portal.example.test'))->run();check($refresh===1&&$scope===2&&$q->read(2,$j['key'])['state']==='completed');check($connections->read(2,'parasut')['configuration']['refreshToken']==='rotated-refresh');
 $order['externalId']='ORDER-CHANGED';$db->run('UPDATE records SET payload=? WHERE id=?',[json_encode($order),$id]);$v=CommerceInvoice::marketplace($db,2,$input);$job=$q->enqueue(2,'parasut','invoice',CommerceInvoice::requestKey($v),$v);$order['grossCents']=12100;$db->run('UPDATE records SET payload=? WHERE id=?',[json_encode($order),$id]);$calls=0;$none=new CommerceTransport(function()use(&$calls){$calls++;return response([]);});(new CommerceWorker($db,$cipher,$none,'https://portal.example.test'))->run();check($calls===0&&$q->read(2,$job['key'])['state']==='failed');
};
$tests['iyzico dönüşü doğrudan ödeme sayılmaz; imzalı sonuç sorgusu gerekir']=function(){
 [$db,$cipher]=fixture();$c=configurations()['iyzico'];(new CommerceConnections($db,$cipher))->write(2,'iyzico',$c,1);$q=new CommerceQueue($db,$cipher);$job=$q->enqueue(2,'iyzico','checkout',str_repeat('2',64),order());$oid='OG'.$job['key'];$calls=0;$http=new CommerceTransport(function($m,$u,$h,$b)use($c,$oid,&$calls){$calls++;if(str_contains($u,'initialize'))return response(['status'=>'success','token'=>'synthetic-token','paymentPageUrl'=>'https://sandbox-cpp.iyzipay.com?token=synthetic-token','signature'=>IyzicoGateway::signature([$oid,'synthetic-token'],$c['secretKey'])]);$data=['paymentStatus'=>'SUCCESS','paymentId'=>'108','currency'=>'TRY','basketId'=>$oid,'conversationId'=>$oid,'paidPrice'=>'25.98','price'=>'25.98','token'=>'synthetic-token'];return response([...$data,'signature'=>IyzicoGateway::signature(array_values($data),$c['secretKey'])]);});$worker=new CommerceWorker($db,$cipher,$http,'https://portal.example.test');$worker->run();$payments=new CommercePayments($db,$cipher);reject(fn()=>$payments->iyzico($job['key'],['token'=>'forged']),403);$retrieve=$payments->iyzico($job['key'],['token'=>'synthetic-token']);check($q->read(2,$job['key'])['result']['paymentStatus']==='awaiting');$worker->run();check($calls===2&&$q->read(2,$job['key'])['result']['paymentStatus']==='test_paid');check($payments->iyzico($job['key'],['token'=>'synthetic-token'])['key']===$retrieve['key']);
};
$tests['Şifreli bağlantı yedekten döner, eski onay ve bekleyen iş başlamaz']=function(){
 $source=new Database(['dsn'=>'sqlite::memory:']);$source->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));CommerceSchema::install($source);CommerceSchema::install($source);$source->run("INSERT INTO companies VALUES(2,'Pilot')");$source->run("INSERT INTO users VALUES(1,'admin@example.test','Yönetici','x','admin',NULL)");$key=random_bytes(32);$cipher=DeliveryCipher::withKey($key);(new CommerceConnections($source,$cipher))->write(2,'paytr',configurations()['paytr'],1);$q=new CommerceQueue($source,$cipher);$job=$q->enqueue(2,'paytr','checkout',str_repeat('3',64),order());$source->run('INSERT INTO commerce_oauth(state_hash,company_id,user_id,session_hash,payload,expires) VALUES(?,?,?,?,?,?)',[str_repeat('a',64),2,1,str_repeat('b',64),'{}',time()+600]);$archive=BackupArchive::create($source,$key);$target=new Database(['dsn'=>'sqlite::memory:']);$target->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));CommerceSchema::install($target);BackupArchive::restore($target,$archive,$key);check((new CommerceConnections($target,$cipher))->read(2,'paytr')['configuration']['merchantKey']===configurations()['paytr']['merchantKey']);check((new CommerceQueue($target,$cipher))->read(2,$job['key'])['state']==='held');check((int)$target->one('SELECT used FROM commerce_oauth')['used']===1);
};
$tests['PayTR ilk yanıt kaybolsa da doğrulanmış bildirim kaybolmaz']=function(){
 [$db,$cipher]=fixture();$c=configurations()['paytr'];(new CommerceConnections($db,$cipher))->write(2,'paytr',$c,1);$q=new CommerceQueue($db,$cipher);$job=$q->enqueue(2,'paytr','checkout',str_repeat('4',64),order());$http=new CommerceTransport(fn()=>throw new CommerceFailure('Yanıt alınamadı.',true,30));(new CommerceWorker($db,$cipher,$http,'https://portal.example.test'))->run();check($q->read(2,$job['key'])['state']==='retry');$oid='OG'.$job['key'];$post=['merchant_oid'=>$oid,'status'=>'success','total_amount'=>'2598','test_mode'=>'1','hash'=>base64_encode(hash_hmac('sha256',$oid.$c['merchantSalt'].'success2598',$c['merchantKey'],true))];(new CommercePayments($db,$cipher))->paytr($post);check($q->read(2,$job['key'])['state']==='completed'&&$q->read(2,$job['key'])['result']['paymentStatus']==='test_paid'&&$q->claim()===null);
};
$tests['Yoğun mağaza kuyruğu diğer mağazayı bekletmez ve dört deneme sınırı aşılmaz']=function(){
 [$db,$cipher]=fixture();$c=new CommerceConnections($db,$cipher);foreach([2,3] as $company)$c->write($company,'paytr',configurations()['paytr'],1);$q=new CommerceQueue($db,$cipher);$q->enqueue(2,'paytr','checkout',hash('sha256','active'),order());$active=$q->claim();for($i=0;$i<35;$i++)$q->enqueue(2,'paytr','checkout',hash('sha256','queued:'.$i),order());$q->enqueue(3,'paytr','checkout',hash('sha256','other'),order());$other=$q->claim();check((int)$other['company_id']===3,'Yoğun mağaza diğer mağazayı engelledi.');$q->complete($other,[]);$db->run('UPDATE commerce_jobs SET attempts=4,lease_until=0,created=0 WHERE job_key=?',[$active['job_key']]);$q->claim();check($q->read(2,$active['job_key'])['state']==='held','Süresi dolan dördüncü deneme tekrar gönderildi.');
};
$tests['Paraşüt stok işi yalnız seçilen depoyu okur ve eksik kaydı sıfır saymaz']=function(){
 [$db,$cipher]=fixture();
 (new CommerceConnections($db,$cipher))->write(2,'parasut',configurations()['parasut'],1);
 $queue=new CommerceQueue($db,$cipher);
 $row=static fn(string $warehouse,string $stock)=>['attributes'=>['stock_count'=>$stock],'relationships'=>[
     'product'=>['data'=>['id'=>'8']],'warehouse'=>['data'=>['id'=>$warehouse]],
 ]];
 $http=new CommerceTransport(function($method,$url,$headers,$body)use($row){
     check($method==='GET'&&$body===null);
     if(str_contains($url,'/me?'))return response(['data'=>['relationships'=>['companies'=>['data'=>[['id'=>'42']]]]]]);
     check(str_starts_with($url,'https://api-staging.parasut.com/v4/42/products/8/inventory_levels?'));
     parse_str(parse_url($url,PHP_URL_QUERY),$query);
     $rows=$query['page']['number']==='1'?[$row('11','53.0')]:[$row('12','0.0')];
     return response(['data'=>$rows,'meta'=>['total_pages'=>2]]);
 });
 $worker=new CommerceWorker($db,$cipher,$http,'https://portal.example.test');
 foreach(['12','13'] as $warehouse){
     $job=$queue->enqueue(2,'parasut','inventory_read',hash('sha256',$warehouse),['productId'=>'8','warehouseId'=>$warehouse]);
     check($worker->run());
     $saved=$queue->read(2,$job['key']);
     if($warehouse==='12')check($saved['state']==='completed'&&$saved['result']['quantity']===0);
     else check($saved['state']==='failed'&&$saved['result']===[]);
 }
 check((int)$db->one('SELECT COUNT(*) AS total FROM records')['total']===0);
};
$tests['Paraşüt ürün eşleştirmesi ve dört ana depo stok hareketi']=function(){
    [$db,$cipher]=fixture();
    $connections=new CommerceConnections($db,$cipher);
    $connections->write(2,'parasut',configurations()['parasut'],1);
    $queue=new CommerceQueue($db,$cipher);
    $first=str_repeat('a',64);$second=str_repeat('b',64);$other=str_repeat('c',64);
    foreach([[2,$first,'P1','111'],[2,$second,'P2','222'],[3,$other,'P3','333']] as [$company,$key,$sku,$barcode]){
        $db->run("INSERT INTO inventory_products(company_id,product_key,title,sku,barcode,image_url,quantity,updated) VALUES(?,?,'Deneme ürünü',?,?,'',99,?)",[$company,$key,$sku,$barcode,gmdate('c')]);
    }
    $quantities=['8'=>5,'9'=>2];
    $remoteBarcode='222';
    $http=new CommerceTransport(function($method,$url,$headers,$body)use(&$quantities,&$remoteBarcode){
        check($method==='GET'&&$body===null,'Stok kontrolü sağlayıcıya yazamaz.');
        check(parse_url($url,PHP_URL_HOST)==='api-staging.parasut.com');
        $path=parse_url($url,PHP_URL_PATH);
        if($path==='/v4/me')return response(['data'=>['relationships'=>['companies'=>['data'=>[['id'=>'42']]]]]]);
        check(preg_match('~^/v4/42/products/(8|9)(/inventory_levels)?$~D',$path,$match)===1);
        $id=$match[1];
        if(!isset($match[2]))return response(['data'=>['type'=>'products','id'=>$id,'attributes'=>[
            'code'=>$id==='8'?'P1':'PRST-P2','barcode'=>$id==='8'?'111':$remoteBarcode,'inventory_tracking'=>true,
        ]]]);
        $level=static fn(string $warehouse,int $quantity)=>['attributes'=>['stock_count'=>$quantity],'relationships'=>[
            'warehouse'=>['data'=>['id'=>$warehouse]],'product'=>['data'=>['id'=>$id]],
        ]];
        return response(['data'=>[$level('11',77),$level('12',$quantities[$id])],'meta'=>['total_pages'=>1]]);
    });
    $worker=new CommerceWorker($db,$cipher,$http,'https://portal.example.test');
    $pairs=[['productKey'=>$first,'productId'=>'8'],['productKey'=>$second,'productId'=>'9'],['productKey'=>$other,'productId'=>'10']];
    $preview=function(string $name)use($queue,$worker,$pairs){
        $job=$queue->enqueue(2,'parasut','stock_preview',hash('sha256',$name),['warehouseId'=>'12','products'=>$pairs]);
        check($worker->run());
        $saved=$queue->read(2,$job['key']);
        check($saved['state']==='completed','Depo kontrolü tamamlanamadı: '.($saved['error']??''));
        check($saved['result']['warehouseId']==='12'&&$saved['result']['testMode']===true);
        return $saved['result']['items'];
    };
    foreach(['başlangıç'=>[5,2],'alış'=>[8,2],'satış'=>[7,1],'iade'=>[8,1],'manuel'=>[8,0]] as $event=>$expected){
        [$quantities['8'],$quantities['9']]=$expected;
        $items=$preview($event);
        check(array_column($items,'state')===['matched','matched','card_missing']);
        check(array_column($items,'quantity')===$expected,'Ana depo adedi eşleşmiyor: '.$event);
    }
    $remoteBarcode='999';
    check($preview('çelişen barkod')[1]['state']==='identity_mismatch');
    reject(fn()=>Omnigo\ParasutStockPreview::selection([$pairs[0],$pairs[0]]),400);
    reject(fn()=>(new Omnigo\ParasutStockPreview($db,$http))->run(2,[...configurations()['parasut'],'mode'=>'live'],'12',$pairs));
    check(array_map('intval',array_column($db->all('SELECT quantity FROM inventory_products'),'quantity'))===[99,99,99]);
    check((int)$db->one('SELECT COUNT(*) n FROM records')['n']===0);
};
$tests['Paraşüt bağlantı denemesi iki ortamda firma ve oturumla sınırlı']=function(){
    [$db,$cipher,$admin]=fixture();
    $calls=[];
    $http=new CommerceTransport(function($method,$url,$headers,$body)use(&$calls){
        $calls[]=[$method,$url];
        if($method==='POST'){
            parse_str($body,$grant);
            check($grant['client_secret']==='synthetic-client-secret'&&$grant['grant_type']==='authorization_code');
            check(preg_match('/^[a-f0-9]{64}$/D',$grant['code_verifier'])===1);
            return response(['token_type'=>'Bearer','access_token'=>'synthetic-access','refresh_token'=>'synthetic-refresh',
                'expires_in'=>300,'refresh_expires_in'=>86400]);
        }
        check(in_array('Authorization: Bearer synthetic-access',$headers,true)&&$body===null);
        return response(['data'=>[['type'=>'purchase_bills','id'=>'99']]]);
    });
    $service=new Omnigo\ParasutConnectionCheck($db,$cipher,$http);
    $input=['clientId'=>'synthetic-client','clientSecret'=>'synthetic-client-secret','companyId'=>'42'];
    reject(fn()=>$service->start(2,['role'=>'client'],'live','https://portal.example.test',$input),403);
    foreach(['live'=>'','test'=>'-staging'] as $mode=>$suffix){
        $response=$service->start(2,$admin,$mode,'https://portal.example.test',$input);
        $url=parse_url($response['url']);
        parse_str($url['query'],$params);
        check($url['host']==='id'.$suffix.'.parasut.com'&&$params['code_challenge_method']==='S256');
        check($params['redirect_uri']==='https://portal.example.test/parasut-oauth-'.$mode.'.html');
        check(!str_contains(json_encode($response),'synthetic-client-secret'));
        $pending=$db->one('SELECT preference_value FROM application_preferences WHERE preference_key=?',['parasut_check:2:'.$mode]);
        check($pending&&!str_contains($pending['preference_value'],'synthetic-client-secret'));
        $callback=['code'=>'synthetic-code','state'=>$params['state']];
        $before=count($calls);
        reject(fn()=>$service->complete(3,$admin,$mode,$callback),403);
        reject(fn()=>$service->complete(2,[...$admin,'token'=>str_repeat('b',64)],$mode,$callback),403);
        check(count($calls)===$before);
        check($service->complete(2,$admin,$mode,$callback)['verified']);
        check(array_slice($calls,$before)===[
            ['POST','https://id'.$suffix.'.parasut.com/realms/parasut/protocol/openid-connect/token'],
            ['GET','https://api'.$suffix.'.parasut.com/v4/42/purchase_bills?page%5Bsize%5D=1'],
        ]);
        reject(fn()=>$service->complete(2,$admin,$mode,$callback),403);
        check(!$db->one('SELECT preference_key FROM application_preferences WHERE preference_key=?',['parasut_check:2:'.$mode]));
    }
    check(!$db->one('SELECT provider FROM commerce_connections')&&!$db->one('SELECT provider FROM commerce_jobs'));
    $persistent=$input+['saveConnection'=>true];
    reject(fn()=>$service->start(1,$admin,'live','https://portal.example.test',$persistent),403);
    reject(fn()=>$service->start(4,$admin,'live','https://portal.example.test',$persistent),403);
    $db->run("UPDATE companies SET name='FIESTA ANKASTRE' WHERE id=4");
    reject(fn()=>$service->start(4,$admin,'test','https://portal.example.test',$persistent),403);
    $url=$service->start(4,$admin,'live','https://portal.example.test',$persistent)['url'];
    parse_str(parse_url($url,PHP_URL_QUERY),$params);
    check($service->complete(4,$admin,'live',['code'=>'synthetic-code','state'=>$params['state']])['verified']);
    $row=$db->one("SELECT preference_value FROM application_preferences WHERE preference_key='parasut_live:4'");
    check($row&&!str_contains($row['preference_value'],'synthetic-secret'));
    check($cipher->open(4,'parasut_live:4',$row['preference_value'])['refreshToken']==='synthetic-refresh');
    reject(fn()=>$http->send('POST','https://api.parasut.com/v4/42/purchase_bills'));
};
$tests['Paraşüt satış erişimi, çevrimdışı yenileme ve sipariş doğrulaması']=function(){
    [$db,$cipher,$admin]=fixture();
    $db->run("UPDATE companies SET name='FIESTA ANKASTRE' WHERE id=4");
    $project=Omnigo\FiestaWebOrders::PROJECT;
    $order=str_repeat('a',24);
    $attrs=['item_type'=>'invoice','order_no'=>'OG-'.strtoupper($order),'net_total'=>'25.9800','currency'=>'TRL',
        'issue_date'=>gmdate('Y-m-d'),'invoice_no'=>'TEST-2026-01','archived'=>false];
    $codes=[];$reads=0;$grants=0;
    $http=new CommerceTransport(function($method,$url,$headers,$body)use(&$attrs,&$reads,&$grants,&$codes){
        if($method==='POST'){
            check($url==='https://id.parasut.com/realms/parasut/protocol/openid-connect/token');
            parse_str($body,$input);
            if($input['grant_type']==='refresh_token')check($input['refresh_token']==='synthetic-refresh-'.$grants);
            ++$grants;
            return response(['token_type'=>'Bearer','access_token'=>'synthetic-access-'.$grants,'refresh_token'=>'synthetic-refresh-'.$grants,
                'scope'=>'openid offline_access','expires_in'=>300,'refresh_expires_in'=>0]);
        }
        ++$reads;
        check($method==='GET'&&$body===null&&in_array('Authorization: Bearer synthetic-access-'.$grants,$headers,true));
        check(str_starts_with($url,'https://api.parasut.com/v4/42/sales_invoices'));
        if($codes)return response([],array_shift($codes));
        if(str_ends_with($url,'?page%5Bsize%5D=1'))return response(['data'=>[]]);
        check(str_ends_with($url,'/123'));
        return response(['data'=>['id'=>'123','type'=>'sales_invoices','attributes'=>$attrs]]);
    });
    $check=new Omnigo\ParasutConnectionCheck($db,$cipher,$http);
    $input=['clientId'=>'synthetic-client','clientSecret'=>'synthetic-secret','companyId'=>'42','salesAccess'=>true,'saveConnection'=>true];
    $connect=function()use($check,$input,$admin){
        $url=$check->start(4,$admin,'live','https://portal.example.test',$input)['url'];
        parse_str(parse_url($url,PHP_URL_QUERY),$query);
        return $check->complete(4,$admin,'live',['code'=>'synthetic-code','state'=>$query['state']]);
    };
    reject(fn()=>$check->verifySales(4),409);
    reject(fn()=>$check->start(2,$admin,'live','https://portal.example.test',$input),403);
    $codes=[403];reject($connect,403);
    reject(fn()=>$check->verifySales(4),409);
    check($connect()['verified']&&$reads===2);
    $saved=fn()=>$cipher->open(4,'parasut_live:4',$db->one("SELECT preference_value FROM application_preferences WHERE preference_key='parasut_live:4'")['preference_value']);
    check(abs($saved()['refreshExpiresAt']-time()-2592000)<3);
    $codes=[401];check($check->verifySales(4)['verified']&&$reads===4&&$grants===3);
    check($saved()['refreshToken']==='synthetic-refresh-3');
    $codes=[403];reject(fn()=>$check->verifySales(4),403);check($reads===5&&$grants===3);
    $codes=[401,401];reject(fn()=>$check->verifySales(4),409);check($reads===7&&$grants===4);
    $codes=[429];reject(fn()=>$check->verifySales(4),429);check($reads===8);
    reject(fn()=>$check->webInvoice(2,$project,$order,'123',2598),403);
    reject(fn()=>$check->webInvoice(4,str_repeat('d',32),$order,'123',2598),403);
    reject(fn()=>$check->webInvoice(4,$project,$order,'123/cancel',2598),400);check($reads===8);
    $invoice=fn()=>$check->webInvoice(4,$project,$order,'123',2598);
    foreach(['order_no'=>'OG-OTHER','item_type'=>'estimate','archived'=>true,'cancelled'=>true,'currency'=>'USD','net_total'=>'25.99'] as $key=>$bad){
        $good=$attrs;$attrs[$key]=$bad;reject($invoice,409);$attrs=$good;
    }
    check($invoice()['reference']==='TEST-2026-01');
    reject(fn()=>$http->send('POST','https://api.parasut.com/v4/42/sales_invoices'));
    reject(fn()=>$http->send('GET','https://api.parasut.com/v4/42/sales_invoices/123/cancel'));
    reject(fn()=>$http->send('GET','https://api.parasut.com/v4/42/contacts'));
    $badGateway=new ParasutGateway(new CommerceTransport(fn()=>response(['token_type'=>'Bearer','access_token'=>'synthetic-a',
        'refresh_token'=>'synthetic-r','scope'=>'openid','expires_in'=>300,'refresh_expires_in'=>0])));
    reject(fn()=>$badGateway->token($input,['grant_type'=>'authorization_code']));
    check(!$db->one('SELECT 1 FROM commerce_jobs'));
};
foreach($tests as $name=>$test){$test();echo "Geçti: $name\n";}echo count($tests)." ödeme/muhasebe senaryosu geçti; dış servise bağlantı kurulmadı.\n";

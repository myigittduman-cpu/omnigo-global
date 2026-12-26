<?php
declare(strict_types=1);

$bootstrap=$argv[1]??dirname(__DIR__).'/bootstrap.php';
require $bootstrap;
require_once dirname(__DIR__).'/src/UpcomingManualPayout.php';
require_once dirname(__DIR__).'/src/MarketplaceServiceHealth.php';

use Omnigo\{CustomerMarketplaces, Database, DeliverySchema, FinanceSchema, FinanceStore, HttpError, MarketplaceServiceHealth, PaymentDeletion, UpcomingPayoutAdjustment,
    OrderNotificationSchema, PaymentCalendar, PushSchema, Repository, UpcomingManualPayout, UpcomingPayoutAdapter, UpcomingPayoutReviewStore,
    UpcomingPayoutReviewService, UpcomingPayoutSource, UpcomingPayoutStore};

function check(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

function deny(callable $action, int $status): void
{
    try { $action(); }
    catch (HttpError $error) { check($error->getCode() === $status, 'Yanlış HTTP hata kodu.'); return; }
    throw new RuntimeException('Yetkisiz hakediş kaydı engellenmedi.');
}

$db = new Database(['dsn'=>'sqlite::memory:']);
$db->pdo->exec(file_get_contents(dirname($bootstrap).'/tests/schema.sqlite.sql'));
FinanceSchema::install($db);
DeliverySchema::install($db);
UpcomingPayoutReviewStore::install($db);
OrderNotificationSchema::install($db);
PushSchema::install($db);
$repo = new Repository($db);
$admin = ['id'=>1, 'role'=>'admin', 'name'=>'Test yöneticisi'];
$db->run("INSERT INTO users VALUES(1,'admin@example.test','Test yöneticisi','hash','admin',NULL)");
$connected = $repo->createCompany('Trendyol mağazası', ['Trendyol','Hepsiburada']);
$pending = $repo->createCompany('API bilgisi tamamlanmamış', ['Trendyol']);
$unselected = $repo->createCompany('Seçimsiz eski mağaza');
$existing = $repo->createCompany('Mevcut manuel kaynaklar', ['PTT AVM','idefix','Koçtaş','Pazarama']);
$disabled = $repo->createCompany('Manuel kapalı', ['Trendyol']);
$readyButInactive = $repo->createCompany('Pazaryeri pasif', ['Trendyol']);

function connection(Database $db, int $company, string $provider): void
{
    // The production eligibility check only needs the presence of the scoped integration record.
    $db->run('INSERT INTO records(company_id,kind,payload,updated) VALUES(?,?,?,?)', [$company,'integration_'.$provider,'{}',gmdate('c')]);
}
foreach ([$connected,$unselected,$disabled,$readyButInactive] as $company) connection($db, $company, 'trendyol');
connection($db, $connected, 'hepsiburada');
$db->run('INSERT INTO company_profiles(company_id,payload,version) VALUES(?,?,1)', [$disabled,'{"setupOptions":{"live":["payments"],"manual":[]}}']);
$inactiveRow = $repo->records($readyButInactive, 'channels', $admin)[0];
$db->run('UPDATE records SET payload=? WHERE company_id=? AND id=?', [json_encode([...$inactiveRow,'status'=>'inactive'], JSON_THROW_ON_ERROR),$readyButInactive,$inactiveRow['id']]);

check(UpcomingManualPayout::channels($db,$connected)===['Hepsiburada','Trendyol'],'Only selected channels in store order.');
check(UpcomingManualPayout::channels($db,$pending)===['Trendyol'],'Selected channel remains available before API setup.');
check(!in_array('Trendyol',UpcomingManualPayout::channels($db,$unselected),true),'Legacy placeholder must remain hidden.');
check(UpcomingManualPayout::channels($db,$readyButInactive)===[],'Inactive channel must remain hidden.');
check(UpcomingManualPayout::channels($db,$disabled)===['Trendyol'],'Selection is independent of estimate settings.');
check(!isset(UpcomingPayoutSource::PANEL_CHANNELS['trendyol']) && !isset(UpcomingPayoutAdapter::JOBS['trendyol']), 'Trendyol otomatik kaynak olarak açılmamalı.');

$today = new DateTimeImmutable('today', new DateTimeZone('Europe/Istanbul'));
$from = $today->format('Y-m-d');
$to = $today->modify('+14 days')->format('Y-m-d');
$date = $today->modify('+2 days')->format('Y-m-d');
$payout = ['channel'=>'Trendyol','expectedDate'=>$date,'expectedCents'=>129900,'status'=>'pending','source'=>UpcomingManualPayout::SOURCE,'verification'=>'estimated'];
foreach ([$unselected,$readyButInactive] as $company){
    foreach([UpcomingManualPayout::SOURCE,'Omnigo girişi'] as $source)deny(fn()=>$repo->save($admin,$company,'payments',[...$payout,'source'=>$source],null),403);
}
foreach ([$pending,$disabled] as $company) $repo->save($admin,$company,'payments',$payout,null);
deny(fn()=>$repo->save($admin,$connected,'payments',[...$payout,'expectedCents'=>0],null),400);
deny(fn()=>$repo->save($admin,$connected,'payments',[...$payout,'expectedDate'=>'2026-02-30'],null),400);
$client = ['id'=>7,'role'=>'client','company_id'=>$connected];
deny(fn()=>$repo->save($client,$connected,'payments',$payout,null),403);

$finance = new FinanceStore($db);
$finance->writeState($connected, UpcomingPayoutAdapter::stateKey('hepsiburada'), ['published'=>[
    'checkedAt'=>time(), 'connection'=>(new UpcomingPayoutStore($db))->connection($connected,'hepsiburada'), 'days'=>[$date=>242500],
]],null);
$calendar = new PaymentCalendar($db);
foreach([$admin,$client] as $actor){
    $view=$calendar->report($actor,$connected,$from,$to,'all',false);
    check($view['marketplaces']===['Hepsiburada','Trendyol'],'Calendar filters must follow the store.');
}
$before = $calendar->report($admin,$connected,$from,$to,'all',true,true)['upcoming'];
check($before['estimatedCents'] === 242500 && in_array('Trendyol',$before['manualChannels'],true), 'Trendyol girişinden önce mevcut otomatik kaynak aynı olmalı.');
check(in_array('Hepsiburada',$before['recordChannels'],true)&&!in_array('Hepsiburada',$before['manualChannels'],true),'Otomatik kanalda yalnız gerçekleşen ödemeler girilebilir.');
deny(fn()=>$repo->save($admin,$connected,'payments',[...$payout,'channel'=>'Hepsiburada'],null),409);
deny(fn()=>$repo->save($admin,$connected,'payments',[...$payout,'channel'=>'Hepsiburada','source'=>'Omnigo girişi'],null),409);
check($before['manualForecastChannels']===['Trendyol'], 'Etiket yalnız bağlı ve manuel çalışan pazaryerine aittir.');
foreach([$pending,$unselected,$disabled,$readyButInactive] as $company){
    check($calendar->report($admin,$company,$from,$to,'all',true)['upcoming']['manualForecastChannels']===[],
        'Bağlantısız, seçilmemiş veya pasif pazaryeri ve manuel ayarı kapalı mağaza etiketlenmez.');
}
foreach(['pttavm','idefix','koctas','pazarama'] as $provider)connection($db,$existing,$provider);
check($calendar->report($admin,$existing,$from,$to,'all',true)['upcoming']['manualForecastChannels']===['PTT AVM','idefix','Koçtaş'],
    'Panel üzerinden işlenen kanallar etiketlenir, otomatik Pazarama etiketlenmez.');
$db->run("INSERT INTO jobs(company_id,provider,state,next_run) VALUES(?,?,'failed',?)",[$existing,'Yaklaşan: Koçtaş',time()]);
check($calendar->report($admin,$existing,$from,$to,'all',true)['upcoming']['manualForecastChannels']===['PTT AVM','idefix','Koçtaş'],
    'Eski Koçtaş işi manuel panel kaynağını otomatik kaynağa dönüştürmez.');
$store = new UpcomingPayoutStore($db);
foreach (['VİZYONA','FIESTA ANKASTRE','TERZİOĞLU SHOP'] as $shop) {
    $shopId = $repo->createCompany($shop,['Trendyol','idefix','PTT AVM','Koçtaş']);
    foreach (['trendyol','idefix','pttavm','koctas'] as $provider) connection($db,$shopId,$provider);
    $forecastForShop = static fn() => $calendar->report($admin,$shopId,$from,$to,'all',true)['upcoming'];
    $finance->writeState($shopId,'trendyol_paid_orders',['published'=>['connection'=>$store->connection($shopId,'trendyol'),
        'checkedAt'=>gmdate('c'),'items'=>[['state'=>'sent','expectedDate'=>$from,'netCents'=>13000]]]],null);
    foreach (['koctas','idefix'] as $provider) {
        $finance->writeState($shopId,$provider,['publishedConnection'=>$store->connection($shopId,$provider),
            'lastSuccessAt'=>gmdate('c'),'publishedFrom'=>$from,'publishedThrough'=>$to],null);
    }
    $beforePanel=$forecastForShop();
    check($beforePanel['manualForecastChannels']===['PTT AVM','idefix','Trendyol'],
        'Kazanç ve ödeme emri, otomatik tahmin sayılmamalı. Koçtaş otomatik kapsamı korunmalı.');
    $pttConnection=$store->connection($shopId,'pttavm');
    $pttState=['connection'=>$pttConnection,'days'=>[],'carryForward'=>[],'checkedAt'=>time()];
    $finance->writeState($shopId,'upcoming_pttavm',['published'=>$pttState],null);
    $policy=['stores'=>[match($shop){'VİZYONA'=>'vizyona','FIESTA ANKASTRE'=>'fiesta',default=>'terzioglu'}=>[
        'companyId'=>$shopId,'connection'=>$pttConnection,'address'=>'192.0.2.1','digest'=>str_repeat('a',64)]]];
    check((new MarketplaceServiceHealth($db,$policy))->hasPublishedPanelForecast($shopId,'pttavm'),
        'Planlı okuyucunun doğruladığı boş takvim otomatik kaynaktır.');
    $pttState['carryForward']=[$date=>-12500];
    $finance->writeState($shopId,'upcoming_pttavm',['published'=>$pttState],$finance->state($shopId,'upcoming_pttavm'));
    $finance->writeState($shopId,'upcoming_idefix',['published'=>['connection'=>$store->connection($shopId,'idefix'),
        'days'=>[$date=>12500],'checkedAt'=>time()-5400]],null);
    $automatic=$forecastForShop();
    check($automatic['manualForecastChannels']===['Trendyol'] && $automatic['recordChannels']===$beforePanel['recordChannels']
        && !array_intersect(['PTT AVM','idefix','Koçtaş'],$automatic['manualChannels'])&&in_array('Trendyol',$automatic['manualChannels'],true),
        'Otomatik tahminler elle girilmez, ödeme ve Trendyol tahmini korunur.');
    check($automatic['remainingCents']===0,'Süresi geçen tahmin ve devreden borç toplama girmemeli.');
    $db->run("UPDATE records SET version=version+1 WHERE company_id=? AND kind='integration_idefix'",[$shopId]);
    check($forecastForShop()['manualForecastChannels']===['idefix','Trendyol'],'Eski bağlantı etiketi değiştirmemeli.');
}
$saved = $repo->save($admin,$connected,'payments',$payout,null);
check($repo->save($admin,$connected,'payments',$payout,null)['id'] === $saved['id'], 'Tekrarlanan istek ikinci tahmini oluşturmamalı.');
$amount = 139900;
$updated = $repo->save($admin,$connected,'payments',[...$payout,'expectedCents'=>$amount],null);
check($updated['id'] === $saved['id'] && $updated['version'] === $saved['version']+1, 'Aynı gün ve pazaryeri tahmini tek kayıtta değişmeli.');

$calendarReport = $calendar->report($admin,$connected,$from,$to,'all',true,true);
$forecast = $calendarReport['upcoming'];
$market = array_column($forecast['periodItems'], null, 'channel');
check($calendarReport['summary']['estimatedCents'] === $amount, 'Takvim toplamı Trendyol tahminini içermeli.');
check($market['Trendyol']['source'] === 'manual' && $market['Trendyol']['amountCents'] === $amount, 'Ortak hakediş ve dışa aktarma satırı manuel olmalı.');
check($market['Hepsiburada']['source'] === 'marketplace' && $market['Hepsiburada']['amountCents'] === 242500, 'Otomatik kaynak aynı kalmalı.');
$overview = $repo->dashboard($admin,$connected,$today->format('Y-m'))['upcoming'];
check($overview['periodItems'] === array_map(fn($item)=>array_diff_key($item,['adjustmentRevision'=>true,'receiptRevision'=>true]),$forecast['periodItems'])
    && $overview['remainingCents'] === $amount+242500, 'Genel Bakış aynı dönem kayıtlarını toplamalı.');
check(!isset($overview['manualRecords']), 'Düzenleme kayıtları yalnız yönetim ekranına gönderilmeli.');
foreach($overview['periodItems'] as $item)check(!isset($item['adjustmentRevision'])&&!isset($item['receiptRevision']),
    'Genel Bakış satırları düzeltme veya ödeme onay anahtarı içermemeli.');
check(isset($market['Hepsiburada']['adjustmentRevision'],$market['Hepsiburada']['receiptRevision']),
    'Yönetici hakediş ekranında düzeltme ve ödeme onay anahtarları bulunmalı.');
$automatic=$market['Hepsiburada'];
$adjustments=new UpcomingPayoutAdjustment($db);
$edit=['id'=>$automatic['id'],'revision'=>$automatic['adjustmentRevision'],'action'=>'edit','date'=>$date,'amountCents'=>310000];
deny(fn()=>$adjustments->save($client,$connected,$edit),403);
deny(fn()=>$adjustments->save($admin,$pending,$edit),409);
$adjustments->save($admin,$connected,$edit);
deny(fn()=>$adjustments->save($admin,$connected,$edit),409);
$edited=array_column($calendar->report($admin,$connected,$from,$to,'all',true)['upcoming']['periodItems'],null,'channel')['Hepsiburada'];
check($edited['amountCents']===310000 && $edited['adjusted'], 'Düzeltme sonraki okumada görünmeli.');
$sourceKey=UpcomingPayoutAdapter::stateKey('hepsiburada');
$sourceConnection=(new UpcomingPayoutStore($db))->connection($connected,'hepsiburada');
$newDate=$today->modify('+18 days')->format('Y-m-d');
$refreshSource=function(int $amount)use($finance,$connected,$sourceKey,$sourceConnection,$date,$newDate):void{
    $finance->writeState($connected,$sourceKey,['published'=>[
        'checkedAt'=>time(),'connection'=>$sourceConnection,'days'=>[$date=>$amount,$newDate=>175000],
    ]],$finance->state($connected,$sourceKey));
};
$refreshSource(270000);
$pendingReport=$calendar->report($admin,$connected,$from,$to,'all',true,true)['upcoming'];
$proposal=$pendingReport['pendingChanges'][0];
$automaticRows=array_column(array_filter($pendingReport['periodItems'],fn($item)=>$item['channel']==='Hepsiburada'),null,'date');
check($automaticRows[$date]['amountCents']===310000&&$proposal['beforeCents']===242500&&$proposal['proposedCents']===270000,
    'Aynı tarihin yeni tutarı onaydan önce yönetici düzeltmesinin yerine geçmemeli.');
check($automaticRows[$newDate]['amountCents']===175000,'Yeni tarihli otomatik kayıt doğrudan görünmeli.');
$review=new UpcomingPayoutReviewService($db);
$review->approve($admin,$connected,$proposal['key'],$proposal['revision']);
$acceptedReport=$calendar->report($admin,$connected,$from,$to,'all',true)['upcoming'];
$accepted=array_column($acceptedReport['periodItems'],null,'id')[$edited['id']];
check($accepted['amountCents']===270000&&empty($accepted['adjusted'])&&!$acceptedReport['pendingChanges'],
    'Onaylanan tutar önceki yönetici düzeltmesinin yerine geçmeli.');
$adjustments->save($admin,$connected,['id'=>$accepted['id'],'revision'=>$accepted['adjustmentRevision'],'action'=>'remove']);
$refreshSource(280000);
$afterRemoval=$calendar->report($admin,$connected,$from,$to,'all',true,true)['upcoming'];
$removalProposal=$afterRemoval['pendingChanges'][0];
$review->approve($admin,$connected,$removalProposal['key'],$removalProposal['revision']);
check(!in_array($accepted['id'],array_column($calendar->report($admin,$connected,$from,$to,'all',true,true)['upcoming']['periodItems'],'id'),true),
    'Kaldırılan satır kaynak yenilendiğinde ve yeni tutar onaylandığında geri gelmemeli.');
check((new UpcomingPayoutStore($db))->rows($connected,['Hepsiburada'],$from)[0]['amountCents']===280000,'Otomatik aktarım kaynağı güncellenmeye devam etmeli.');
// Simulate a record created before the first successful publication.
$finance->writeState($connected,$sourceKey,[],$finance->state($connected,$sourceKey));
$replacement=$repo->save($admin,$connected,'payments',[...$payout,'channel'=>'Hepsiburada','expectedCents'=>274000],null);
$refreshSource(280000);
$replacement=$repo->save($admin,$connected,'payments',[...$payout,'channel'=>'Hepsiburada','expectedCents'=>275000,'version'=>$replacement['version']],$replacement['id']);
$manualReport=$calendar->report($admin,$connected,$from,$to,'all',true,true);
$hepsiburadaRows=array_column(array_filter($manualReport['upcoming']['periodItems'],fn($row)=>$row['channel']==='Hepsiburada'),null,'date');
check(($hepsiburadaRows[$date]['id']??null)===$replacement['id']&&$hepsiburadaRows[$date]['amountCents']===275000
    &&$hepsiburadaRows[$date]['source']==='manual', 'Otomatik satır kaldırılmış olsa da aynı güne kaydedilen manuel hakediş görünmeli.');
check($hepsiburadaRows[$newDate]['source']==='marketplace'&&$hepsiburadaRows[$newDate]['amountCents']===175000,
    'Diğer ödeme günü otomatik kaynaktan gelmeye devam etmeli.');
check(in_array($replacement['id'],array_column($manualReport['items'],'id'),true)
    &&in_array($replacement['id'],array_column($manualReport['upcoming']['manualRecords'],'id'),true),
    'Elle girilen tutar takvimde ve düzenleme verisinde aynı kayıtla kullanılmalı.');
check($manualReport['upcoming']['remainingCents']===$amount+275000+175000,
    'Kaldırılan otomatik satırın yerine girilen manuel tutar yaklaşan toplamda bir kez sayılmalı.');
$manualOverview=$repo->dashboard($admin,$connected,$today->format('Y-m'))['upcoming'];
check($manualOverview['remainingCents']===$manualReport['upcoming']['remainingCents']
    &&in_array($replacement['id'],array_column($manualOverview['periodItems'],'id'),true),
    'Genel Bakış da aynı manuel kaydı ve yaklaşan toplamı kullanmalı.');
(new PaymentDeletion($db))->delete($admin,$connected,$replacement['id'],['version'=>$replacement['version']]);
check(!in_array($date,array_column(array_filter($calendar->report($admin,$connected,$from,$to,'all',true,true)['upcoming']['periodItems'],
    fn($row)=>$row['channel']==='Hepsiburada'),'date'),true), 'Manuel kayıt silinince gizlenen otomatik satır geri dönmemeli.');
check(array_column($calendar->report($admin,$pending,$from,$to,'all',true,true)['upcoming']['periodItems'],'amountCents')===[$payout['expectedCents']], 'Bir mağazanın düzenlemesi diğer mağazayı etkilememeli.');
$health = new MarketplaceServiceHealth($db);
check($health->channel($connected,'trendyol',[],[],true,true)['payouts']['status'] === 'missing_queue', 'Ödeme emri kuyruğu kurulmadan API okuması doğrulanmış görünmemeli.');
check($health->channel($connected,'trendyol',[],[],true,true)['payouts']['coverage'] === 'paid_orders_only', 'Gerçekleşen ödeme kapsamı korunmalı.');
check($health->channel($disabled,'trendyol',[],[],true,true)['payouts']['status'] === 'missing_queue', 'Manuel ödeme tercihi ödeme emri kuyruğunun sonucunu değiştirmemeli.');

$marketplaces = new CustomerMarketplaces($db);
$marketRow = array_column($marketplaces->listing($connected),null,'provider')['trendyol'];
$marketplaces->change($admin,$connected,'trendyol',['action'=>'disconnect','version'=>$marketRow['version']]);
check(in_array('Trendyol',UpcomingManualPayout::channels($db,$connected),true), 'Bağlantı kaldırılınca manuel giriş açık kalmalı.');
check(count($repo->records($connected,'payments',$admin)) === 1, 'Bağlantı kaldırma eski belge ve ödeme kayıtlarını silmemeli.');
foreach ([$today->modify('-7 months'),$today->modify('+7 months')] as $otherPeriod) {
    $enteredDate = $otherPeriod->format('Y-m-d');
    $input = [...$payout,'expectedDate'=>$enteredDate];
    $entry = $repo->save($admin,$connected,'payments',$input,null);
    check($repo->save($admin,$connected,'payments',$input,null)['id'] === $entry['id'],
        'Dönem dışı manuel giriş tekrar gönderildiğinde aynı kaydı kullanmalı.');
    $period = $calendar->report($admin,$connected,$from,$to,'all',true,periodStart:$enteredDate);
    check($period['from'] <= $enteredDate && $period['to'] >= $enteredDate
        && in_array($entry['id'],array_column($period['items'],'id'),true)
        && in_array($entry['id'],array_column($period['upcoming']['periodItems'],'id'),true),
        'Geçmiş ve gelecek tarihli manuel hakediş kendi takvim döneminde görünmeli.');
}
echo "Trendyol manuel hakediş, kapsam ve yetki, takvim, genel bakış, dışa aktarım satırı ve otomatik kaynak ayrımı geçti.\n";

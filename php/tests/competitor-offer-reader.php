<?php
declare(strict_types=1);

require_once dirname(__DIR__).'/bootstrap.php';

use Omnigo\{CompetitorOfferReader, Database, MarketplaceCatalog, StockGatewayHttp, SyncFailure};

$checks = 0;
$check = static function (bool $ok, string $reason) use (&$checks): void {
    if (!$ok) throw new RuntimeException('Failed: '.$reason);
    ++$checks;
};
$reject = static function (callable $run, int $expected) use ($check): void {
    try {
        $run();
        throw new RuntimeException('Expected a rejected read');
    } catch (SyncFailure $error) {
        $check($error->httpStatus === $expected, 'Expected '.$expected.', received '.$error->httpStatus);
    }
};

$db = new Database(['dsn' => 'sqlite::memory:']);
$db->run('CREATE TABLE inventory_listings(company_id INTEGER,provider TEXT,listing_key TEXT,sku TEXT,
    evidence TEXT,remote_id TEXT,source_quantity INTEGER)');
$db->run('CREATE TABLE records(company_id INTEGER,kind TEXT,payload TEXT)');
$key = hash('sha256','item');
$second = hash('sha256','second');
$closed = hash('sha256','closed');
foreach (['trendyol','hepsiburada','amazontr','koctas','mediamarkt','teknosa'] as $provider) {
    $label = MarketplaceCatalog::LABELS[$provider];
    $db->run("INSERT INTO records VALUES (17,'channels',?)", [
        json_encode(['name' => $label, 'status' => 'active', 'selected' => true], JSON_THROW_ON_ERROR),
    ]);
    foreach ([$key => '001', $second => '002', $closed => '003'] as $listing => $code) {
        $evidence = ['saleActive' => (int)($listing !== $closed), 'barcode' => $code,
            'sourceCatalogId' => 'H'.$code, 'displayIdentifiers' => ['catalogId' => 'P'.$code]];
        $db->run("INSERT INTO inventory_listings VALUES (17,?,?,?,?,?,2)", [
            $label,$listing,'A / '.$code,json_encode($evidence,JSON_THROW_ON_ERROR),$code,
        ]);
    }
}
$db->run('CREATE TABLE companies(id INTEGER, name TEXT)');
$db->run("INSERT INTO companies VALUES (17,'Örnek Mağaza')");
$vendorId = 'SKU-007';
$vendorKey = hash('sha256',$vendorId);
$verified = ['identityVerified'=>true,'saleActive'=>true,'barcode'=>'','sourceBarcode'=>$vendorId];
$db->run("INSERT INTO inventory_listings VALUES (17,'Trendyol',?,?,?,?,2)", [
    $vendorKey,'stock',json_encode($verified,JSON_THROW_ON_ERROR),$vendorId,
]);
$identity = ['remote_id'=>$vendorId,'listing_key'=>$vendorKey];
foreach ([['identityVerified'=>false],['sourceBarcode'=>'wrong'],['deleted'=>true],['catalogRemoved'=>true]] as $invalid) {
    $check(CompetitorOfferReader::trendyolBarcode($identity,$invalid+$verified)===null,'Reject conflicting variant');
}
$check(CompetitorOfferReader::trendyolBarcode(['listing_key'=>$key]+$identity,$verified)===null,'Reject wrong key');
$db->run('PRAGMA query_only=ON');
$load = static function (int $company, string $provider): array {
    if ($company !== 17) throw new RuntimeException('Credentials requested for wrong tenant.');
    $sample = 'fixture';
    return ['enabled' => true, 'storeName' => 'Example', 'apiKey' => $sample, 'apiSecret' => $sample] + match ($provider) {
        'trendyol' => ['supplierId' => '765'],
        'hepsiburada' => ['merchantId' => '00000000-0000-0000-0000-000000000017',
            'username' => $sample, 'userAgent' => $sample, 'serviceKey' => $sample],
        'amazontr' => ['clientId' => $sample, 'clientSecret' => $sample, 'refreshToken' => $sample, 'sellerId' => 'SHOP17'],
        default => ['shopId' => '17', 'apiHost' => 'https://mediamarkt-example.mirakl.net'],
    };
};
$calls = [];
$writes = [];
$queue = [];
$http = new StockGatewayHttp(
    static function (string $method, string $url, array $headers, ?string $body, int $deadline) use (&$calls, &$queue): array {
        $calls[] = [$method, $url, $deadline, str_contains($url, 'buybox-information') || str_ends_with($url,'/listingOffers') ? $body : null];
        return array_shift($queue);
    },
    static function (int $deadline, bool $write, Closure $send) use (&$writes): array {
        $writes[] = $write;
        return $send();
    }
);
$mock = static fn(array $data): array => ['status' => 200,'body' => json_encode($data, JSON_THROW_ON_ERROR)];
$reader = new CompetitorOfferReader($db,17,$http,$load);
$deadline = time()+600;
$reject(fn() => (new CompetitorOfferReader($db,18,$http,$load))->read('trendyol',[$key],$deadline),404);
$reject(fn() => $reader->read('trendyol',[$closed],$deadline),409);
$reject(fn() => $reader->read('trendyol',[$key],time()),408);
$reject(fn() => $reader->read('amazontr',[$key,$second],$deadline),422);
$reject(fn() => $reader->read('trendyol',array_fill(0,11,$key),$deadline),422);
$reject(fn() => $reader->read('trendyol',['any-code'],$deadline),422);
$reject(fn() => $reader->read('other',[$key],$deadline),422);
$reject(fn() => (new CompetitorOfferReader($db,17,$http,fn()=>['removed'=>true]))->read('amazontr',[$key],$deadline),403);
$reject(fn() => (new CompetitorOfferReader($db,17,$http,fn()=>['hidden'=>true]))->read('teknosa',[$key],$deadline),403);
$reject(fn() => (new CompetitorOfferReader($db,17,$http,fn()=>['apiHost'=>'https://example.invalid',
    'shopId'=>'17','apiKey'=>'fixture']))->read('mediamarkt',[$key],$deadline),422);
$check(!$calls, 'Invalid reads blocked before transport');

$queue[] = $mock(['buyboxInfo'=>[
    ['barcode'=>'002','buyboxOrder'=>1,'buyboxPrice'=>2,'secondBuyboxPrice'=>3],
    ['barcode'=>'001','buyboxOrder'=>2,'buyboxPrice'=>1.5,'secondBuyboxPrice'=>5],
]]);
$rows = $reader->read('trendyol',[$key,$second],$deadline);
$check($rows[$key]['lowestCompetitorCents'] === 150 && $rows[$second]['lowestCompetitorCents'] === 300, 'Product mapping');
$check($calls[0][0]==='POST' && str_ends_with($calls[0][1],'/765/products/buybox-information'), 'Trendyol route');
$check(json_decode($calls[0][3],true)['barcodes'] === ['001','002'], 'Leading zeroes');
$check($calls[0][2] <= time()+20, 'Deadline capped');

$queue[] = $mock(['variants'=>[['sku'=>'H001','buyboxOrders'=>[
    ['merchantName'=>'Example','price'=>1],['merchantName'=>'Other','price'=>2],
]]]]);
$rows = $reader->read('hepsiburada',[$key],$deadline);
$check(count($rows[$key]['offers'])===1 && $rows[$key]['lowestCompetitorCents']===null, 'HB merchant ambiguity');
$check($calls[1][0]==='GET' && str_ends_with($calls[1][1],'?skuList=H001'), 'HB SKU');

$queue[] = $mock(['access_token'=>'fixture']);
$queue[] = $mock(['payload'=>['Offers'=>[
    ['SellerId'=>'SHOP17','ListingPrice'=>['Amount'=>1,'CurrencyCode'=>'TRY']],
    ['SellerId'=>'OTHER','ListingPrice'=>['Amount'=>10,'CurrencyCode'=>'TRY']],
]]]);
$rows = $reader->read('amazontr',[$key],$deadline);
$check($calls[2][0]==='POST' && $calls[2][1]==='https://api.amazon.com/auth/o2/token', 'Amazon auth');
$check($calls[3][0]==='GET' && str_contains($calls[3][1],'/A%20%2F%20001/offers?MarketplaceId=A33AVAJ2PDY3EV'), 'Seller SKU');
$check($rows[$key]['lowestCompetitorCents']===1000, 'Amazon own seller omitted');
$reject(fn()=>(new CompetitorOfferReader($db,18,$http,$load))->read('amazontr',[$key,$second],$deadline,true),404);
$reject(fn()=>$reader->read('amazontr',array_fill(0,11,$key),$deadline,true),422);
$amazonRow = static fn(string $sku,int $amount):array=>['status'=>['statusCode'=>200],'body'=>['payload'=>[
    'Identifier'=>['MarketplaceId'=>'A33AVAJ2PDY3EV','SellerSKU'=>$sku],'status'=>'Success',
    'Offers'=>[['SellerId'=>'SHOP17','ListingPrice'=>['Amount'=>1,'CurrencyCode'=>'TRY']],
        ['SellerId'=>'OTHER','ListingPrice'=>['Amount'=>$amount,'CurrencyCode'=>'TRY']]],
]]];
$one=$amazonRow('A / 001',10);
$two=$amazonRow('A / 002',12);
$two['body']['payload']['SKU']='A / 002';
unset($two['body']['payload']['Identifier']['SellerSKU']);
$batch = static function(array $entries) use (&$queue,$mock,$reader,$key,$second,$deadline):array {
    $queue[]=$mock(['access_token'=>'fixture']);
    $queue[]=$mock(['responses'=>$entries]);
    return $reader->read('amazontr',[$key,$second],$deadline,true);
};
$before=count($calls);
$rows=$batch([$two,$one]);
$request=json_decode(end($calls)[3],true)['requests'];
$check(count($calls)===$before+2 && end($calls)[0]==='POST'
    && end($calls)[1]==='https://sellingpartnerapi-eu.amazon.com/batches/products/pricing/v0/listingOffers'
    && count($request)===2 && $request[0]===['uri'=>'/products/pricing/v0/listings/A%20%2F%20001/offers',
        'method'=>'GET','MarketplaceId'=>'A33AVAJ2PDY3EV','ItemCondition'=>'New'],'One read-only Amazon batch with encoded SKUs');
$check($rows[$key]['lowestCompetitorCents']===1000 && $rows[$second]['lowestCompetitorCents']===1200
    && $rows[$key]['listingChecked'] && !$rows[$key]['autoPricingAllowed'],'Out-of-order SKU matching excludes own offers');
foreach ([['status'=>['statusCode'=>429]],['body'=>['payload'=>['Identifier'=>['MarketplaceId'=>'foreign']]]],
    ['body'=>['payload'=>['SKU'=>'foreign']]],['body'=>['payload'=>['Offers'=>[null]]]]] as $invalid) {
    $check(array_keys($batch([array_replace_recursive($one,$invalid),$two]))===[$second],'Ignore invalid batch entry');
}
$reject(fn()=>$batch([$one,$one]),502);
$reject(fn()=>$batch([]),502);

foreach (['koctas'=>'koctas','mediamarkt'=>'mediamarkt-example','teknosa'=>'teknosatr-prod'] as $provider=>$host) {
    $queue[] = $mock(['products'=>[['product_sku'=>'P001','offers'=>[
        ['active'=>true,'currency_iso_code'=>'TRY','price'=>7,'shop_id'=>'17'],
        ['active'=>true,'currency_iso_code'=>'TRY','price'=>12,'shop_id'=>null],
    ]]]]);
    $rows = $reader->read($provider,[$key],$deadline);
    $last = end($calls);
    $check($last[0]==='GET' && $last[1]==="https://$host.mirakl.net/api/products/offers?product_ids=P001&all_offers=true&shop_id=17", 'Scoped Mirakl');
    $check(count($rows[$key]['offers'])===1 && $rows[$key]['offers'][0]['relationship']==='uncertain', 'Masked shop');
}
$hbOffers = [['merchantName'=>'OrnekMagaza','price'=>2,'rank'=>1],['merchantName'=>'Other','price'=>3,'rank'=>2]];
$queue[] = $mock(['variants'=>[['sku'=>'H001','buyboxOrders'=>$hbOffers],['sku'=>'H002','buyboxOrders'=>$hbOffers]]]);
$check($reader->read('hepsiburada',[$key,$second],$deadline)[$key]['lowestCompetitorCents']===300, 'Tenant and multiple merchant SKUs');
$queue[] = $mock(['variants'=>[['sku'=>'H001','buyboxOrders'=>$hbOffers],['sku'=>'H002','buyboxOrders'=>[]]]]);
$check($reader->read('hepsiburada',[$key,$second],$deadline)[$key]['lowestCompetitorCents']===null, 'Insufficient merchant evidence');
$masked = $mock(['products'=>[['product_sku'=>'P001','offers'=>[
    ['active'=>true,'currency_iso_code'=>'TRY','price'=>4,'shop_name'=>'Own'],
    ['active'=>true,'currency_iso_code'=>'TRY','price'=>7,'shop_name'=>'Other'],
    ['active'=>true,'currency_iso_code'=>'TRY','price'=>2,'shop_name'=>null],
]]]]);
$queue[] = $masked;
$queue[] = $mock(['shop_id'=>17,'shop_name'=>'Own']);
$check($reader->read('koctas',[$key],$deadline)[$key]['lowestCompetitorCents']===700, 'Confirmed account, anonymous offer excluded');
$queue[] = $masked;
$queue[] = $mock(['shop_id'=>18,'shop_name'=>'Own']);
$reject(fn()=>$reader->read('koctas',[$key],$deadline),403);
$queue[] = $mock(['buyboxInfo'=>[['barcode'=>'002','buyboxPrice'=>12]]]);
$reject(fn()=>$reader->read('trendyol',[$key],$deadline),502);
$queue[] = $mock(['buyboxInfo'=>[['barcode'=>'001']]]);
$reject(fn()=>$reader->read('trendyol',[$key],$deadline),502);
$queue[] = $mock(['products'=>[['product_sku'=>'P001']]]);
$reject(fn()=>$reader->read('teknosa',[$key],$deadline),502);
$queue[] = $mock(['variants'=>[['sku'=>'H001','buyboxOrders'=>[]]]]);
$check($reader->read('hepsiburada',[$key],$deadline)[$key]['offers']===[], 'Explicit empty list');
$queue[] = $mock(['variants'=>[]]);
$reject(fn()=>$reader->read('hepsiburada',[$key],$deadline),502);
$onlySecond = $mock(['variants'=>[['sku'=>'H002','buyboxOrders'=>[]]]]);
$queue[] = $onlySecond;
$reject(fn()=>$reader->read('hepsiburada',[$key,$second],$deadline),502);
$queue[] = $onlySecond;
$found = $reader->read('hepsiburada',[$key,$second],$deadline,true);
$check(array_keys($found)===[$second] && $found[$second]['listingChecked']===true
    && $found[$second]['lowestCompetitorCents']===null, 'Only returned SKU receives a check timestamp');
$queue[] = $mock(['variants'=>[['sku'=>'H001','buyboxOrders'=>null],['sku'=>'H002','buyboxOrders'=>[]]]]);
$check(array_keys($reader->read('hepsiburada',[$key,$second],$deadline,true))===[$second],
    'Malformed listing cannot mask a valid sibling or receive a timestamp');
foreach ([[],[['sku'=>'H002','buyboxOrders'=>[null]]],[['sku'=>'H777','buyboxOrders'=>[]]],
    [['sku'=>'H002','buyboxOrders'=>[]],['sku'=>'H002','buyboxOrders'=>[]]]] as $bad) {
    $queue[] = $mock(['variants'=>$bad]);
    $reject(fn()=>$reader->read('hepsiburada',[$key,$second],$deadline,true),502);
}
$queue[] = ['status'=>429, 'retryAfter'=>90];
$reject(fn()=>$reader->read('koctas',[$key],$deadline),429);
$queue[] = ['status'=>200, 'body'=>'invalid'];
$reject(fn()=>$reader->read('koctas',[$key],$deadline),502);
$queue[] = $mock(['buyboxInfo'=>[['barcode'=>$vendorId,'buyboxOrder'=>2,'buyboxPrice'=>3]]]);
$rows = $reader->read('trendyol',[$vendorKey],$deadline);
$check(json_decode(end($calls)[3],true)['barcodes']===[$vendorId] && $rows[$vendorKey]['lowestCompetitorCents']===300,'Verified variant barcode');
$check(!$queue && count($writes)===count($calls) && !in_array(true,$writes,true), 'No write requests');
echo "Competitor reader: $checks checks passed.\n";

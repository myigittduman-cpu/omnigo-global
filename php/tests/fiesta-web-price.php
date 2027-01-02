<?php
declare(strict_types=1);

use Omnigo\{AccountSettingsSchema, CommerceFailure, Database, DeliveryCipher, FiestaDepotCatalog,
    FiestaParasutInventory as Inventory, FiestaWebOrders, FiestaWebPrice as Price, HttpError,
    WebsiteCheckout, WebsiteModel, WebsiteProjects, WebsiteSchema};

// CLI only. Stage a private copy so local() cannot use a real backup key or lock file.
if (PHP_SAPI !== 'cli' || !is_dir(dirname(__DIR__).'/src')) {
    throw new InvalidArgumentException('Usage: php fiesta-web-price.php');
}
set_error_handler(static function (int $level, string $message, string $file, int $line): bool {
    if (!(error_reporting() & $level)) return false;
    throw new ErrorException($message, 0, $level, $file, $line);
});
foreach (['OMNIGO_STORAGE_PROVIDER', 'OMNIGO_STORAGE_KEY_SHA256'] as $variable) {
    if (!putenv($variable)) throw new RuntimeException('Could not isolate storage environment.');
}
const PROJECT = '911adc486e89d8de30d32593c3d41066';
const PREF = 'fiesta:4:web-prices:v1';
const ACTOR = ['id'=>8, 'role'=>'admin'];

function check(bool $pass, string $message): void
{
    if (!$pass) throw new RuntimeException($message);
    ++$GLOBALS['checks'];
}

function encode(array $payload): string
{
    return json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
}

function decode(string $payload): array
{
    return json_decode($payload, true, 32, JSON_THROW_ON_ERROR);
}

function writeLocal(string $path, string $bytes): void
{
    if (file_put_contents($path, $bytes, LOCK_EX) !== strlen($bytes)) throw new RuntimeException('Local write failed.');
}

function fixture(): array
{
    $page = static fn(array $rows): array => [['page'=>1, 'pages'=>1, 'total'=>count($rows), 'rows'=>$rows]];
    $products = $levels = [];
    foreach (['101'=>'SAMPLE-A', '102'=>'SAMPLE-B'] as $id=>$sku) {
        $products[] = ['id'=>(string)$id, 'name'=>'Sample '.$sku, 'code'=>$sku,
            'archived'=>false, 'tracked'=>true, 'barcode'=>'', 'vat'=>20, 'unit'=>'adet'];
        $levels[] = ['id'=>(string)($id + 10), 'warehouse'=>'7', 'product'=>(string)$id, 'quantity'=>9];
    }
    $snapshot = Inventory::build($page($products), $page($levels),
        $page([['id'=>'7','name'=>'Ana Depo','primary'=>true,'archived'=>false]]), time());
    $snapshot['multi'] = true;
    $snapshot['warehouses'] = ['7'=>'Ana Depo'];
    foreach ($snapshot['rows'] as $native=>$row) {
        $first = $row['parasutId'] === '101';
        $snapshot['rows'][$native] += [
            'webKey'=>hash('sha256', 'offline:'.$row['parasutId']),
            'master'=>['sale'=>$first ? '101.23' : '250.00', 'saleUnit'=>$first ? 'TRY' : 'TRL'],
            'levels'=>['7'=>9], 'depotTotal'=>9
        ];
    }
    return $snapshot;
}

function createDatabase(array $snapshot): Database
{
    $db = new Database(['dsn'=>'sqlite::memory:']);
    $db->run('CREATE TABLE companies(id INTEGER PRIMARY KEY)');
    $db->run('INSERT INTO companies VALUES (4),(900)');
    $db->run('CREATE TABLE audit(user_id INTEGER,company_id INTEGER,action TEXT,after_value TEXT,created TEXT)');
    WebsiteSchema::install($db);
    AccountSettingsSchema::install($db);
    $site = WebsiteModel::blank();
    $site['brand'] = 'Test';
    $site['heroTitle'] = 'Sample title';
    $site['checkout'] = ['enabled'=>false];
    foreach ($snapshot['rows'] as $row) {
        $site['catalog'][] = ['key'=>$row['webKey'], 'sku'=>$row['sku'], 'title'=>$row['title'],
            'priceCents'=>$row['parasutId'] === '101' ? 10123 : 25000,
            'description'=>'Keep '.$row['sku'], 'specifications'=>'Keep details'];
    }
    $payload = encode(WebsiteModel::validate($site, true));
    foreach ([PROJECT=>4, str_repeat('f', 32)=>4, str_repeat('e', 32)=>900] as $key=>$company) {
        $db->run('INSERT INTO website_projects
            (project_key,company_id,payload,published_payload,version,published_version,domain_token,created,updated)
            VALUES(?,?,?,?,10,10,?,?,?)', [$key,$company,$payload,$payload,str_repeat('0',48),'created','updated']);
    }
    $db->run('INSERT INTO website_orders VALUES(?,?,?,?,?,?,?,?,?,?)',
        [PROJECT,'sample-order','sample-request','sample-hash','manual','held',10123,'{}','created','updated']);
    $db->run('INSERT INTO application_preferences VALUES(?,?,1,1)',
        ['fiesta:900:web-prices:v1', encode([array_values($snapshot['rows'])[0]['webKey']=>111])]);
    return $db;
}

function project(Database $db): array
{
    return $db->one('SELECT * FROM website_projects WHERE project_key=? AND company_id=4',[PROJECT])
        ?? throw new RuntimeException('Missing project.');
}

function protectedData(Database $db): array
{
    return [
        $db->all('SELECT * FROM website_projects WHERE project_key<>? ORDER BY project_key',[PROJECT]),
        $db->all('SELECT * FROM application_preferences WHERE preference_key<>? ORDER BY preference_key',[PREF]),
        $db->all('SELECT * FROM website_orders')
    ];
}

function state(Database $db): array
{
    return [protectedData($db), project($db), $db->one('SELECT * FROM application_preferences WHERE preference_key=?',[PREF])];
}

function deny(Database $db, string $name, array $input, ?array $actor = null): void
{
    $before = state($db);
    try {
        Price::save($db, $actor ?? ACTOR, $input);
        throw new RuntimeException('Accepted unsafe request: '.$name);
    } catch (HttpError $e) {
        check($actor !== null && $e->getCode() === 403, 'Incorrect permission error: '.$name);
    } catch (CommerceFailure $e) {
        check($actor === null, 'Expected 403 for '.$name);
    }
    check(!$db->pdo->inTransaction() && state($db) === $before, 'Partial write: '.$name);
}

function saveChecked(Database $db, array $snapshot, string $productKey, ?int $priceCents, int $expected): void
{
    $before = project($db);
    $version = (int)$before['version'];
    $target = $snapshot['rows'][$productKey]['webKey'];
    $protected = protectedData($db);
    $values = Price::overrides($db);
    if ($priceCents === null) unset($values[$target]);
    else $values[$target] = $priceCents;
    $result = Price::save($db, ACTOR, ['company'=>4] + compact('productKey','priceCents','version'));
    $after = project($db);
    check($result['verified'] === true && $result['productKey'] === $productKey
        && $result['version'] === $version + 1 && (int)$after['version'] === $version + 1
        && $result['priceCents'] === $expected && $result['override'] === ($priceCents !== null),
        'Write result or version mismatch.');
    check(Price::overrides($db) === $values, 'Changed unrelated overrides.');
    check(protectedData($db) === $protected, 'Touched another store, project, preference or order.');
    check(Inventory::local()->snapshot() === $snapshot, 'Warehouse changed during price update.');
    foreach (['payload','published_payload'] as $column) {
        if ($before[$column] === null) {
            check($after[$column] === null && $after['published_version'] === null, 'Published a draft.');
            continue;
        }
        $site = decode($before[$column]);
        foreach (['catalog','products'] as $collection) {
            foreach ($site[$collection] as $i=>$product) {
                if ($product['key'] === $target) $site[$collection][$i]['priceCents'] = $expected;
            }
        }
        $current = decode($after[$column]);
        check($current === $site, 'Changed unrelated fields in '.$column);
        check(!$current['checkout']['enabled'] && WebsiteCheckout::methods($current) === [], 'Checkout changed.');
    }
    if ($before['published_payload'] === $before['payload']) {
        check($after['published_version'] === $after['version'], 'Published and draft versions diverged.');
    }
    $listed = Price::listing($db, $snapshot);
    check($listed[$productKey] === array_intersect_key($result,$listed[$productKey]), 'Read-back mismatch.');
}

function runTests(string $storage): void
{
    check(FiestaWebOrders::PROJECT === PROJECT, 'Incorrect target project.');
    $path = $storage.'/fiesta-parasut-inventory-v2.enc';
    $keyPath = $storage.'/backup.key';
    writeLocal($keyPath,random_bytes(32));
    $cipher = new DeliveryCipher($keyPath);
    $store = static function (array $snapshot) use ($path,$cipher): void {
        writeLocal($path,$cipher->seal(4,Inventory::SCOPE,$snapshot));
    };
    $stock=fixture();
    [$x,$y]=array_keys($stock['rows']);
    $row=&$stock['rows'][$x];
    $row['master']['purchaseUnit']='TRL';
    foreach([['1000',20,300000],['0.67',20,201],['15475.41',0,3868853],['33.333333333333',20,10000],
        ['1.002',20,301],['0.005',20,2],['1.004999999999999999',20,301],['0',20,null],
        ['-500',20,null],['1.1',null,null],['abc',20,null],['4000000',20,null],['1.24',10,341]] as [$buy,$vat,$out]){
        $row['master']['purchase']=$buy;
        $row['vat']=$vat;
        check(Price::calculated($row)===$out,'VAT-inclusive purchase calculation failed for '.$buy);
    }
    $row['master']['purchase']='1000';$row['vat']=20;
    $row['master']['purchaseUnit']='USD';
    check(Price::calculated($row)===null,'Foreign currency used as TL.');
    $row['master']['purchaseUnit']='TRY';
    $stock['rows'][$y]['master']['purchase']=null;
    $test=createDatabase($stock);$store($stock);
    $fixed=protectedData($test);
    $v=$test->transaction(static fn():int=>FiestaDepotCatalog::mirror($test,$stock));
    $auto=Price::listing($test,$stock);
    check($auto[$x]['priceCents']===300000&&$auto[$y]['priceCents']===25000&&!$auto[$x]['override'],'Incorrect web price.');
    check($test->transaction(static fn():int=>FiestaDepotCatalog::mirror($test,$stock))===$v,'Repeated price write.');
    saveChecked($test,$stock,$x,180000,180000);
    $row['master']['purchase']='1100';$store($stock);
    $test->transaction(static fn():int=>FiestaDepotCatalog::mirror($test,$stock));
    check(Price::listing($test,$stock)[$x]['priceCents']===180000,'Lost a special web price.');
    saveChecked($test,$stock,$x,null,330000);
    $row['master']['purchase']='1200';$store($stock);
    $test->transaction(static fn():int=>FiestaDepotCatalog::mirror($test,$stock));
    check(Price::listing($test,$stock)[$x]['priceCents']===360000,'Purchase refresh ignored.');
    $row['master']['purchase']='0';$store($stock);
    $test->transaction(static fn():int=>FiestaDepotCatalog::mirror($test,$stock));
    check(Price::listing($test,$stock)[$x]['priceCents']===360000,'Missing purchase erased a valid price.');
    check(protectedData($test)===$fixed,'Price calculation changed another company or existing order.');
    unset($row);


    $snap = fixture();
    $store($snap);
    $db = createDatabase($snap);
    [$a,$b] = array_keys($snap['rows']);
    $input = ['company'=>4,'version'=>10,'priceCents'=>12345,'productKey'=>$a];
    $start = state($db);
    $listed = Price::listing($db,$snap);
    check(count($listed) === 2 && $listed[$a]['priceCents'] === 10123 &&
        !$listed[$a]['override'] && $listed[$b]['priceCents'] === 25000 && state($db) === $start, 'Initial listing.');
    foreach ([
        'customer'=>['role'=>'client','company_id'=>4],
        'website customer'=>['role'=>'client','websiteOnly'=>true,'company_id'=>4],
        'website admin'=>['role'=>'admin','websitePanel'=>true],
        'session'=>['role'=>'admin','websiteSessionCompany'=>4],
        'other website'=>['role'=>'admin','websiteSessionCompany'=>900],
        'anonymous'=>[]
    ] as $name=>$user) deny($db,$name,$input,$user);
    deny($db,'other company',['company'=>900]+$input,ACTOR);
    deny($db,'string company',['company'=>'4']+$input,ACTOR);
    foreach ([0,-10,'123',1.5,1000000000,true] as $price) deny($db,'invalid price',['priceCents'=>$price]+$input);
    deny($db,'omitted price',array_diff_key($input,['priceCents'=>true]));
    deny($db,'string version',['version'=>'10']+$input);
    deny($db,'web key as native',['productKey'=>$snap['rows'][$a]['webKey']]+$input);
    deny($db,'stale version',['version'=>9]+$input);
    foreach ([
        'expired'=>['time'=>time()-86400], 'future'=>['time'=>time()+3600],
        'other company'=>['company'=>900], 'single warehouse'=>['multi'=>false],
        'incomplete'=>['stats'=>['total'=>3]]
    ] as $name=>$fields) {
        $invalid = $fields + $snap;
        check(Price::listing($db,$invalid) === [], 'Exposed '.$name.' data.');
        $store($invalid);
        deny($db,$name,$input);
    }
    foreach ([
        'duplicate sku'=>['sku'=>'sample-b'], 'missing sku'=>['sku'=>''],
        'archived'=>['archived'=>true], 'wrong id'=>['parasutId'=>'999'],
        'duplicate web key'=>['webKey'=>$snap['rows'][$b]['webKey']]
    ] as $name=>$fields) {
        $invalid = $snap;
        $invalid['rows'][$a] = $fields + $invalid['rows'][$a];
        check(!isset(Price::listing($db,$invalid)[$a]), 'Listed '.$name);
        $store($invalid);
        deny($db,$name,$input);
    }
    $store($snap);
    $lock = fopen($path.'.lock','c');
    if (!$lock || !flock($lock,LOCK_EX|LOCK_NB)) throw new RuntimeException('Test lock failed.');
    try { deny($db,'warehouse synchronization',$input); }
    finally { flock($lock,LOCK_UN); fclose($lock); }
    $initial = project($db);
    foreach (['sku'=>'SAMPLE-C','priceCents'=>100] as $field=>$new) {
        $draft = decode($initial['payload']);
        $draft['catalog'][0][$field] = $new;
        $db->run('UPDATE website_projects SET payload=? WHERE project_key=?',[encode($draft),PROJECT]);
        check(!isset(Price::listing($db,$snap)[$a]), 'Listed draft/live conflict: '.$field);
        deny($db,'draft/live conflict: '.$field,$input);
    }
    $db->run('UPDATE website_projects SET payload=published_payload WHERE project_key=?',[PROJECT]);
    check(state($db) === $start,'Rejected writes changed persistent state.');
    echo "Read isolation, permissions, versions, SKU conflicts and warehouse locks passed.\n";
    $db->run("CREATE TRIGGER prevent_write BEFORE UPDATE ON website_projects BEGIN SELECT RAISE(ABORT,'offline rollback'); END");
    deny($db,'transaction rollback',$input);
    $db->run('DROP TRIGGER prevent_write');
    $missing = createDatabase($snap);
    $missing->run('UPDATE website_projects SET company_id=900 WHERE project_key=?',[PROJECT]);
    check(Price::listing($missing,$snap) === [],'Missing project exposed prices.');
    try {
        Price::save($missing,ACTOR,$input);
        throw new RuntimeException('Other store accepted.');
    } catch (CommerceFailure $e) {
        check(Price::overrides($missing) === [],'Other store preference created.');
    }
    foreach ([['title'=>'Other new product title'], ['master'=>['sale'=>'442.75','saleUnit'=>'TRY']]] as $changes) {
        $drift = $snap;
        $drift['rows'][$b] = $changes + $drift['rows'][$b];
        $store($drift);
        deny($db,'unrelated drift',$input);
    }
    $store($snap);
    saveChecked($db,$snap,$a,12345,12345);
    deny($db,'replayed write',$input);
    foreach ([['sale'=>'0'], ['sale'=>'0.001'], ['sale'=>'-50'], ['sale'=>'1e1000'], ['sale'=>'10000000'],
              ['sale'=>'invalid'], ['saleUnit'=>'EUR']] as $changes) {
        $bad = $snap;
        $bad['rows'][$a]['master'] = $changes + $bad['rows'][$a]['master'];
        $store($bad);
        deny($db,'invalid reset',['priceCents'=>null,'version'=>11]+$input);
    }
    $store($snap);
    echo "Missing project, invalid resets and unrelated warehouse drift passed.\n";
    saveChecked($db,$snap,$b,22000,22000);
    saveChecked($db,$snap,$a,null,10123);
    saveChecked($db,$snap,$a,10123,10123);
    saveChecked($db,$snap,$a,null,10123);
    $snap['rows'][$a]['master']['sale'] = '103.65';
    $snap['rows'][$b]['master']['sale'] = '260.72';
    $store($snap);
    $version = $db->transaction(static fn():int => FiestaDepotCatalog::mirror($db,$snap));
    $listed = Price::listing($db,$snap);
    check($listed[$a]['priceCents'] === 10365 && $listed[$b]['priceCents'] === 22000
        && !$listed[$a]['override'] && $listed[$b]['override'], 'Warehouse refresh lost the override or master price.');
    check($db->transaction(static fn():int => FiestaDepotCatalog::mirror($db,$snap)) === $version,
        'Read-only refresh bumped the project version.');
    echo "Transactional writes, rollback, reset, ownership changes and sync passed.\n";
    $draft = decode(project($db)['payload']);
    $draft['heroTitle'] = 'Private draft';
    $db->run('UPDATE website_projects SET payload=?,version=version+1 WHERE project_key=?',
        [encode(WebsiteModel::validate($draft,true)),PROJECT]);
    saveChecked($db,$snap,$a,15000,15000);
    $row = project($db);
    check($row['published_version'] < $row['version'],'Draft became public.');
    $db->run('UPDATE website_projects SET published_payload=NULL,published_version=NULL WHERE project_key=?',[PROJECT]);
    saveChecked($db,$snap,$b,null,26072);
    echo "Separate draft, published payload and unpublished project passed.\n";
    $row = project($db);
    $draft = decode($row['payload']);
    $draft['heroTitle'] = 'Edited after override';
    $response = (new WebsiteProjects($db))->save(4, PROJECT, ['version'=>(int)$row['version'],'site'=>$draft], ACTOR);
    check($response['site']['heroTitle'] === $draft['heroTitle'] && $response['site']['catalog'][0]['priceCents'] === 15000
        && project($db)['published_payload'] === null, 'Website editor lost special price.');
    echo "Website editor round-trip passed.\n";
}

$checks = 0;
$root = __DIR__.'/run-'.bin2hex(random_bytes(8));
$source = $root.'/src';
$storage = $root.'/storage';
$locations = [dirname(__DIR__).'/src'];
if (!is_file($locations[0].'/FiestaWebPrice.php')) throw new InvalidArgumentException('Missing candidate FiestaWebPrice.php.');
if (!mkdir($root,0700)) throw new RuntimeException('Test sandbox creation failed.');
try {
    if (!mkdir($source,0700) || !mkdir($storage,0700)) throw new RuntimeException('Test directory creation failed.');
    $stage = static function (string $class) use ($source,$locations): string {
        $name = '/'.$class.'.php';
        foreach ($locations as $location) {
            if (!is_file($location.$name)) continue;
            if (!copy($location.$name,$source.$name)) throw new RuntimeException('Cannot stage '.$class);
            return $source.$name;
        }
        throw new RuntimeException('Missing dependency '.$class);
    };
    spl_autoload_register(static function (string $name) use ($stage): void {
        if (!str_starts_with($name,'Omnigo\\')) return;
        $class = substr($name,7);
        if (!preg_match('/^[A-Za-z0-9_]+$/D',$class)) throw new LogicException('Unexpected class name.');
        require_once $stage($class === 'HttpError' ? 'Http' : $class);
    });
    $stage('FiestaDepotCatalog');
    $stage('FiestaWebPrice');
    runTests($storage);
    echo "PASS: $checks checks, SQLite in memory, synthetic data only.\n";
} finally {
    foreach ([$source,$storage] as $directory) {
        if (!is_dir($directory)) continue;
        foreach (new DirectoryIterator($directory) as $entry) {
            if ($entry->isFile() && !unlink($entry->getPathname())) throw new RuntimeException('Test file cleanup failed.');
        }
        if (!rmdir($directory)) throw new RuntimeException('Test directory cleanup failed.');
    }
    if (!rmdir($root)) throw new RuntimeException('Test sandbox cleanup failed.');
}

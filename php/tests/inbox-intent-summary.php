<?php
declare(strict_types=1);

use Omnigo\{Database, InboxIntentSummary};

require dirname(__DIR__).'/bootstrap.php';

$check = static function (bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
};
$db = new Database(['dsn'=>'sqlite::memory:']);
try {
    InboxIntentSummary::collect($db);
    throw new RuntimeException('Missing schema must not report zero');
} catch (RuntimeException $error) {
    $check($error->getMessage() === 'Inbox summary unavailable', 'Safe failure');
}
$db->run('CREATE TABLE companies (id INTEGER PRIMARY KEY,name TEXT NOT NULL)');
$db->run("INSERT INTO companies VALUES (1,'One'),(2,'Two'),(3,'Three'),(4,'Four'),(5,'Omnigo DNS Test 1011aabbccdd')");
$db->run('CREATE TABLE inbox_threads (id INTEGER PRIMARY KEY,company_id INT,provider TEXT,payload TEXT)');
$db->run('CREATE TABLE inbox_messages (id INTEGER PRIMARY KEY,thread_id INT,inbound INT,payload TEXT,created TEXT)');
$db->run('CREATE INDEX thread_time ON inbox_messages(thread_id,created)');
$db->run('CREATE TABLE inbox_jobs (id TEXT PRIMARY KEY,company_id INT,thread_id INT,kind TEXT,state TEXT,created TEXT)');
$at = '2026-12-23T00:00:00+00:00';
$message = static function (int $thread, string $body, int $inbound=1) use ($db, $at): void {
    $db->run('INSERT INTO inbox_messages(thread_id,inbound,payload,created) VALUES(?,?,?,?)',
        [$thread,$inbound,json_encode(['body'=>$body], JSON_THROW_ON_ERROR),$at]);
};
$add = static function (int $id, int $company, string $body, array $meta=[], string $provider='idefix') use ($db,$message): void {
    $db->run('INSERT INTO inbox_threads VALUES(?,?,?,?)', [$id,$company,$provider,
        json_encode($meta + ['questionStatus'=>0], JSON_THROW_ON_ERROR)]);
    $message($id,$body);
};
$add(1,1,'stok var mı');
$message(1,'MERHABA, KAÇ YIL GARANTİLİ?');
$message(1,'stok var mı',0);
$add(2,2,'stokta var mı');
$add(3,1,'private-customer-99999999');
$add(4,1,'kırık geldi',['archived'=>true]);
$add(5,1,'hangi renk',['questionStatus'=>1]);
$add(6,2,'kaç litre',['partial'=>true]);
$add(7,1,'ölçüleri nedir');
$db->run("INSERT INTO inbox_jobs VALUES('id',1,7,'reply','pending',?)",[$at]);
$add(8,1,'stokta var mı',['expiresAt'=>'2020-01-01'],'hepsiburada');
$add(9,2,'kırık geldi',[],'unrelated');
$add(10,2,'teslimat yapıyor musunuz');
$db->run("UPDATE inbox_messages SET created='2020-01-01' WHERE thread_id=10");
$add(11,2,'kırık geldi');
$db->run("UPDATE inbox_messages SET payload='broken' WHERE thread_id=11");
$summary = InboxIntentSummary::collect($db);
$check($summary[1] == ['unknown'=>1,'warranty'=>1], 'Active waiting threads only, latest inbound wins');
$check($summary[2] == ['stock'=>1,'unknown'=>1] && $summary[3] === [], 'Company boundaries and malformed message');
$check(!str_contains(json_encode($summary,JSON_THROW_ON_ERROR), 'private'), 'Only aggregate counts');

$source = file_get_contents(dirname(__DIR__,2).'/public/inbox-assistant.js');
$check(is_string($source) && preg_match('/const samples=\{([^}]+)\};/', $source, $corpus) === 1, 'Client model');
preg_match_all("/([a-z]+):\[(.*?)\]/", $corpus[1], $groups, PREG_SET_ORDER);
$expected = [];
$id = 20;
foreach ($groups as [, $intent, $list]) {
    preg_match_all("/'([^']+)'/", $list, $phrases);
    $expected[$intent] = count($phrases[1]);
    foreach ($phrases[1] as $phrase) $add(++$id,3,$phrase);
}
$check(count($expected) === 11, 'Model coverage');
$add(++$id,4,'garanti süresi nedir');
for ($i = 0; $i < InboxIntentSummary::MAX_THREADS; ++$i) $add(++$id,4,'kaç kg');
$db->run('PRAGMA query_only=ON');
$summary = InboxIntentSummary::collect($db);
$check(!isset($summary[5]), 'No temporary setup companies');
$check($summary[3] == $expected, 'All local corpus examples classify into their source categories');
$check($summary[4] === ['capacity'=>InboxIntentSummary::MAX_THREADS], 'Most recent sample per company is bounded');
$check($summary[2] == ['stock'=>1,'unknown'=>1], 'Busy company cannot crowd out other stores');
echo "Inbox intent summary OK\n";

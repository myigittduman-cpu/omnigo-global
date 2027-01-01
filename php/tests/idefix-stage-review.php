<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
require dirname(__DIR__).'/bin/idefix-stage-review.php';

function ensureReview(bool $value): void
{
    if (!$value) throw new LogicException('Invalid review transition');
}

$pool = ['barcode'=>'2095427010105','vendorStockCode'=>'OG954-QA-270101','vendorId'=>954,'status'=>'not_matched'];
$item = ['barcode'=>$pool['barcode'],'stockCode'=>$pool['vendorStockCode']];
$fixture = static function(array $products, array $items, bool $expire = false): Closure {
    return static function(string $path) use ($products,$items,$expire): array {
        return match ($path) {
            'pool/954/list?barcode=2095427010105&page=1&limit=100'=>['products'=>$products],
            'catalog/954/inventory/list?barcode=2095427010105&page=1&limit=100'=>['items'=>$items,'totalCount'=>count($items)],
            'pool/954/batch-result/954b-6b37a5a9ebd96'=>$expire ? throw new RuntimeException() :
                ['batchRequestId'=>'954b-6b37a5a9ebd96','status'=>'COMPLETED','products'=>$products],
            default=>throw new LogicException(),
        };
    };
};
$read = IdefixStageReview::read($fixture([$pool], []));
$advance = static fn(array $s,?array $o)=>IdefixStageReview::advance($s,$o,1798811700);
$base = IdefixStageReview::initial();
ensureReview($base['observed'] === $read);
$quiet = $advance($base,$read);
ensureReview(!$quiet['done'] && !$quiet['notice']);
ensureReview(!$advance($quiet,IdefixStageReview::read($fixture([$pool],[],true)))['notice']);
foreach ([[[],[]],[[$pool,$pool],[]],[[['vendorId'=>3168]+$pool],[]],[[['barcode'=>'other']+$pool],[]],
    [[$pool],[['stockCode'=>'other']+$item]]] as [$rows,$items]) {
    try { IdefixStageReview::read($fixture($rows,$items)); throw new LogicException(); }
    catch (UnexpectedValueException) {}
}
foreach (['waiting_vendor_approve','missing_info','under_review','ready_for_sale'] as $code) {
    $change = $advance($quiet, ['code'=>$code]+$read);
    ensureReview(!$change['done'] && $change['notice'] !== null);
}
$failed = $advance($quiet,null);
ensureReview(!$failed['notice']);
$failed = $advance($failed,null);
ensureReview($failed['notice'] !== null && !$failed['done']);
$failed['notice'] = null;
ensureReview(!$advance($failed,null)['notice']);
ensureReview($advance($failed,$read)['notice'] !== null);
foreach (['vendor_declined','platform_declined','decline'] as $code) {
    ensureReview($advance($quiet,['code'=>$code]+$read)['done']);
}
$approved = IdefixStageReview::read($fixture([['status'=>'ready_for_sale']+$pool],[$item]));
$last = $advance($quiet,$approved);
ensureReview($last['done'] && $last['notice'] !== null);
$writes = 0;
$api = static function(string $method,string $path,?array $data=null) use (&$writes): array {
    if ($method==='GET' && str_starts_with($path,'messages?')) {
        return $writes ? ['messages'=>[['id'=>'abc']]] : ['resultSizeEstimate'=>0];
    }
    ensureReview($method==='POST' && $path==='messages?internalDateSource=receivedTime');
    ensureReview($data['labelIds']===['INBOX','UNREAD']);
    $raw = base64_decode(strtr($data['raw'],'-_','+/'),true);
    ensureReview(str_contains($raw,"To: admin@omnigoglobal.com\r\n") && !str_contains($raw,'@idefix.com'));
    ensureReview(str_contains($raw,'Subject: Omnigo Idefix 954 | OG954-QA-270101'));
    $writes++;
    return ['id'=>'abc'];
};
$sent = IdefixStageReview::deliver($api,$last);
ensureReview($sent['notice'] === null && $advance($sent,null)===$sent);
ensureReview(IdefixStageReview::deliver($api,$last)===$sent && $writes===1);
ensureReview(IdefixStageReview::deliver($api,$quiet)===$quiet && $writes===1);
try {
    IdefixStageReview::client(static fn()=>['id'=>'0123456789abcdef','payload'=>['headers'=>[]]],'0123456789abcdef');
    throw new LogicException();
} catch (UnexpectedValueException) {}
echo "OK\n";

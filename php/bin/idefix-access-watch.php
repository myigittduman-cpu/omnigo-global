<?php
declare(strict_types=1);
use Omnigo\{Database,DeliveryCipher,GmailWorkspace};

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

// Read identifiers only. A match is never authorization to change stock.
function idefixWatchStatus(Closure $api, int $since): array
{
    if ($since <= 0 || $since > time()) throw new InvalidArgumentException();
    $query = 'after:'.$since.' from:idefix.com -in:trash {954 omnigo_dev "Omnigo Global" stage "API" "stok" "entegrasyon"}';
    $page = $api('GET', 'messages?'.http_build_query([
        'q'=>$query, 'maxResults'=>50, 'fields'=>'messages(id),nextPageToken,resultSizeEstimate',
    ]));
    $items = $page['messages'] ?? [];
    if (!is_array($items) || (!$items && ($page['resultSizeEstimate'] ?? null) !== 0)) throw new UnexpectedValueException();
    foreach ($items as $item) {
        if (!preg_match('/^[a-f0-9]{1,32}$/D', $item['id'] ?? '')) throw new UnexpectedValueException();
    }
    return ['state'=>$items ? 'review' : 'waiting', 'matches'=>count($items), 'more'=>isset($page['nextPageToken'])];
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') !== __FILE__) return;
umask(0077);
ini_set('display_errors','0');
$root = dirname(__DIR__);
$path = $root.'/storage/idefix-access-watch.json';
try {
    $lock = fopen(__FILE__, 'r');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) exit(2);
    if (is_file($path) && filemtime($path) > time()-3570) exit(0);
    require $root.'/bootstrap.php';
    $config = require $root.'/config.php';
    if (!empty($config['store_review'])) throw new RuntimeException();
    $options = $config['gmail'] ?? [];
    $file = $root.'/storage/gmail.config.php';
    if (is_file($file)) $options = array_replace($options, require $file);
    $workspace = new GmailWorkspace(new Database($config['database']), $options, $config['origin'],
        new DeliveryCipher($root.'/storage/backup.key'));
    if (($workspace->status(0,0)['email'] ?? '') !== ($argv[1] ?? null)) throw new RuntimeException();
    $status = idefixWatchStatus($workspace->gmail(0,0), (int)($argv[2] ?? 0));
} catch (Throwable $error) {
    $status = ['state'=>'error'];
    error_log('Idefix access watch: '.get_class($error));
}
try {
    $json = json_encode(['checkedAt'=>gmdate('c')] + $status, JSON_THROW_ON_ERROR);
    if (file_put_contents($path.'.tmp', $json, LOCK_EX) !== strlen($json) || !rename($path.'.tmp', $path)) exit(2);
} catch (Throwable) { exit(2); }
exit($status['state'] === 'error' ? 1 : 0);

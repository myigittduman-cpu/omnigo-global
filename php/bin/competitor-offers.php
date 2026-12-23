<?php
declare(strict_types=1);

use Omnigo\{CompetitorOfferJob, Database};

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

umask(0077);
ini_set('display_errors', '0');
$end = time() + 20;
$root = dirname(__DIR__);
$base = $root.'/storage/competitor-offers-job';
$exit = 0;
try {
    $lock = fopen($base.'.lock', 'c');
    if (!$lock) throw new RuntimeException();
    if (!flock($lock, LOCK_EX | LOCK_NB, $busy)) {
        if (!$busy) throw new RuntimeException();
        echo '{"state":"busy"}'.PHP_EOL;
        exit;
    }
    if (function_exists('pcntl_alarm') && function_exists('pcntl_async_signals') && function_exists('pcntl_signal')) {
        pcntl_async_signals(true);
        pcntl_signal(SIGALRM, static function (): void {
            echo '{"state":"deadline"}'.PHP_EOL;
            exit(124);
        });
        pcntl_alarm(20);
    }
    require $root.'/bootstrap.php';
    $config = require (getenv('OMNIGO_CONFIG') ?: $root.'/config.php');
    $db = new Database($config['database']);
    $state = [];
    if (is_file($base.'.json')) {
        $state = json_decode(file_get_contents($base.'.json'), true, 12, JSON_THROW_ON_ERROR);
        if (!is_array($state)) throw new RuntimeException();
    }
    $report = CompetitorOfferJob::create($db)->run($state, $end);
    $state['status'] = ['checkedAt'=>time()] + $report;
    $json = json_encode($state, JSON_THROW_ON_ERROR);
    if (file_put_contents($base.'.tmp', $json) !== strlen($json)
        || !rename($base.'.tmp', $base.'.json')) throw new RuntimeException();
    echo json_encode($report, JSON_THROW_ON_ERROR).PHP_EOL;
    if (in_array($report['state'], ['backoff','deadline'], true) || !empty($report['unavailable'])) $exit = 1;
} catch (Throwable) {
    echo '{"state":"error"}'.PHP_EOL;
    $exit = 1;
} finally {
    if (isset($lock) && is_resource($lock)) fclose($lock);
}
exit($exit);

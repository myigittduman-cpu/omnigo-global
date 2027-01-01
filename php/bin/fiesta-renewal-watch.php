<?php
declare(strict_types=1);
use Omnigo\FiestaRenewalWatch;

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

umask(0077);
ini_set('display_errors', '0');
ini_set('zend.exception_ignore_args', '1');
try {
    $root = dirname(__DIR__);
    $lock = fopen(__FILE__, 'r');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) exit(2);
    require $root.'/bootstrap.php';
    require __DIR__.'/idefix-stage-review.php';
    $watch = new FiestaRenewalWatch($root.'/storage');
    $result = $watch->tick(time(), static fn(): Closure => IdefixStageReview::mailbox($root));
    if ($result['done']) {
        $flag = $root.'/storage/fiesta-renewal-watch.done';
        if (is_link($flag) || !touch($flag)) throw new RuntimeException();
    }
} catch (Throwable) {
    error_log('Renewal signal unavailable');
    exit(1);
}

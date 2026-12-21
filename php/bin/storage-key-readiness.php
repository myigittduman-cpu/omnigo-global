<?php
declare(strict_types=1);

use Omnigo\StorageKey;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

// Run under the same OS identity and environment as the PHP worker.
// A matching file cannot attest to the external provider or the origin of its key.
ini_set('display_errors', '0');
$status = 'check_failed';
try {
    require dirname(__DIR__).'/bootstrap.php';
    $path = dirname(__DIR__).'/storage/backup.key';
    if (StorageKey::remote()) {
        StorageKey::read($path);
        $status='kms_decrypt_verified';
    } elseif (!StorageKey::managed()) {
        $status = 'pin_missing';
    } elseif (!preg_match('/^[0-9a-f]{64}$/D', (string)getenv('OMNIGO_STORAGE_KEY_SHA256', true))) {
        $status = 'pin_invalid';
    } elseif (!is_file($path) || !is_readable($path)) {
        $status = 'key_unavailable';
    } else {
        try {
            StorageKey::read($path);
            $status = is_writable($path) ? 'key_writable' : 'pin_matched_read_only';
        } catch (RuntimeException) {
            $status = 'key_unverified';
        }
    }
} catch (Throwable) {
    $status = 'check_failed';
}
echo json_encode(['status'=>$status,'externalProviderVerified'=>$status==='kms_decrypt_verified'], JSON_THROW_ON_ERROR), PHP_EOL;
exit(in_array($status,['pin_matched_read_only','kms_decrypt_verified'],true) ? 0 : 1);

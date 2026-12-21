<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
use Omnigo\{DeliveryCipher,StorageKey,SystemBackupJob};

function expectStorageFailure(callable $action): void
{
    try {
        $action();
    } catch (RuntimeException $error) {
        if (str_starts_with($error->getMessage(), 'Depolama anahtarı')) return;
        throw $error;
    }
    throw new RuntimeException('Anahtar doğrulaması başarısız olmalıydı.');
}

$variable = 'OMNIGO_STORAGE_KEY_SHA256';
$prior = getenv($variable, true);
$dir = sys_get_temp_dir().'/omnigo-storage-'.bin2hex(random_bytes(10));
if (!mkdir($dir, 0700)) throw new RuntimeException('Geçici dizin oluşturulamadı.');
$path = $dir.'/backup.key';
try {
    putenv($variable);
    $key = random_bytes(32);
    $record = ['item'=>'test'];
    $legacy = DeliveryCipher::withKey($key);
    $previous = $legacy->seal(1, 'test', $record);
    if (file_put_contents($path, $key) !== 32) throw new RuntimeException('Test dosyası kaydedilemedi.');
    $cipher = new DeliveryCipher($path);
    if ($cipher->open(1, 'test', $previous) !== $record) throw new RuntimeException('Eski kayıt okunamadı.');
    putenv($variable.'='.hash('sha256', $key));
    if (!StorageKey::managed() || $cipher->open(1, 'test', $previous) !== $record
        || $legacy->open(1, 'test', $cipher->seal(1, 'test', $record)) !== $record) {
        throw new RuntimeException('Arşiv uyumu korunamadı.');
    }
    putenv($variable.'=invalid');
    expectStorageFailure(fn()=>$cipher->open(1, 'test', $previous));
    putenv($variable.'='.hash('sha256', $key));
    foreach ([random_bytes(32), $key."\n", 'short'] as $replacement) {
        if (file_put_contents($path, $replacement) !== strlen($replacement)) throw new RuntimeException('Test yazma hatası.');
        expectStorageFailure(fn()=>$cipher->seal(1, 'test', $record));
    }
    unlink($path);
    expectStorageFailure(fn()=>SystemBackupJob::run($dir, fn()=>throw new LogicException('Veritabanı açılmamalı.')));
    if (is_file($path)) throw new RuntimeException('Yedek işçisi anahtarı değiştirmemeli.');
    echo "storage-key OK\n";
} finally {
    putenv($prior === false ? $variable : $variable.'='.$prior);
    foreach ([$path, $dir.'/backup-status.json', $dir.'/backup.lock'] as $file) {
        if (is_file($file)) unlink($file);
    }
    if (is_dir($dir.'/backups')) rmdir($dir.'/backups');
    rmdir($dir);
}

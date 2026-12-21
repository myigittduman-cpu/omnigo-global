<?php
declare(strict_types=1);

// Only synthetic files are visible at the CLI's fixed storage location.
$base = dirname(__DIR__);
$dir = sys_get_temp_dir().'/omnigo-key-check-'.bin2hex(random_bytes(10));
if (!mkdir($dir,0700)) throw new RuntimeException('Test klasörü oluşturulamadı.');
$key = bin2hex(random_bytes(16));
$pin = hash('sha256',$key);
$path = $dir.'/storage/backup.key';
$files = ['bootstrap.php','src/Http.php','src/StorageKey.php','bin/storage-key-readiness.php'];
$check = static function(?string $value,string $status) use ($dir,$pin,$key): void {
    $env = PHP_OS_FAMILY === 'Windows' ? ['SystemRoot'=>getenv('SystemRoot')] : [];
    if ($value !== null) $env['OMNIGO_STORAGE_KEY_SHA256'] = $value;
    $proc = proc_open([PHP_BINARY,$dir.'/bin/storage-key-readiness.php'],[1=>['pipe','w'],2=>['pipe','w']],$pipes,$dir,$env);
    if (!is_resource($proc)) throw new RuntimeException('Test çalıştırılamadı.');
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exit = proc_close($proc);
    if ($err !== '' || !is_string($out) || str_contains($out,$pin) || str_contains($out,$key)
        || $exit !== ($status === 'pin_matched_read_only' ? 0 : 1)
        || json_decode($out,true,8,JSON_THROW_ON_ERROR)!==['status'=>$status,'externalProviderVerified'=>false]) {
        throw new RuntimeException('Beklenen durum doğrulanamadı. '.$status);
    }
};
try {
    foreach (['bin','src','storage'] as $sub) {
        if (!mkdir($dir.'/'.$sub,0700)) throw new RuntimeException('Alt dizin oluşturulamadı.');
    }
    foreach ($files as $file) {
        if (!copy($base.'/'.$file,$dir.'/'.$file)) throw new RuntimeException('Kod kopyalanamadı.');
    }
    $check(null,'pin_missing');
    $check('invalid','pin_invalid');
    $check($pin,'key_unavailable');
    if (file_exists($path)) throw new RuntimeException('Komut anahtar oluşturdu.');
    if (file_put_contents($path,$key)!==32) throw new RuntimeException('Örnek yazılamadı.');
    $check(hash('sha256',random_bytes(32)),'key_unverified');
    $check($pin,'key_writable');
    if (!chmod($path,0400)) throw new RuntimeException('Salt okunur izin ayarlanamadı.');
    clearstatcache();
    $check($pin,is_writable($path)?'key_writable':'pin_matched_read_only');
    if (file_get_contents($path)!==$key) throw new RuntimeException('Komut dosyayı değiştirdi.');
    echo "Depolama anahtarı hazırlık denetimleri geçti.\n";
} finally {
    if (is_file($path)) { chmod($path,0600); unlink($path); }
    foreach ($files as $file) if (is_file($dir.'/'.$file)) unlink($dir.'/'.$file);
    foreach (['bin','src','storage'] as $sub) if (is_dir($dir.'/'.$sub)) rmdir($dir.'/'.$sub);
    rmdir($dir);
}

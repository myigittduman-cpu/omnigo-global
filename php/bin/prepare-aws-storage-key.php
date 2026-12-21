<?php
declare(strict_types=1);
use Omnigo\{AwsStorageKey,StorageKey};

if (PHP_SAPI!=='cli') { http_response_code(404); exit; }
ini_set('display_errors','0');
umask(0077);
require dirname(__DIR__).'/bootstrap.php';
if ($argc!==2 || !in_array($argv[1],['--prepare','--verify'],true)) {
    fwrite(STDERR,"--prepare veya --verify seçin.\n");
    exit(2);
}
try {
    $path=dirname(__DIR__).'/storage/backup.key';
    $pin=(string)getenv('OMNIGO_STORAGE_KEY_SHA256',true);
    $kms=AwsStorageKey::configured();
    if ($argv[1]==='--prepare') $kms->prepare($path,$pin);
    $key=$kms->read($path.'.kms',$pin);
    if (!StorageKey::remote() && !hash_equals(StorageKey::read($path),$key)) throw new RuntimeException();
    echo "KMS anahtarı doğrulandı. Canlı sağlayıcı ayarı değiştirilmedi.\n";
} catch (Throwable) {
    fwrite(STDERR,"KMS işlemi doğrulanamadı. Sağlayıcı geçişini durdurun.\n");
    exit(1);
}

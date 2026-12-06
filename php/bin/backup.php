<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') { http_response_code(404); exit; }
require dirname(__DIR__).'/bootstrap.php';
use Omnigo\{Database,SystemBackupJob};

umask(0077);
$root=dirname(__DIR__);
try {
    $written=SystemBackupJob::run($root.'/storage',static function()use($root):Database{
        $config=require (getenv('OMNIGO_CONFIG')?:$root.'/config.php');
        return new Database($config['database']);
    });
    echo $written?"Şifreli yedek oluşturuldu ve bütünlüğü doğrulandı.\n":"Yedekleme zaten çalışıyor.\n";
} catch (Throwable $error) {
    // No SQL, customer records, credentials or key material in cron output.
    fwrite(STDERR,"Yedekleme tamamlanamadı (".get_class($error)."). Sistem yöneticisi kontrol etmeli.\n"); exit(1);
}

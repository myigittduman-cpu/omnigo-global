<?php
declare(strict_types=1);
namespace Omnigo;

final class N11Diagnostics
{
    public static function recordQueueFailure(int $company, \Throwable $error, int $retrySeconds): void
    {
        $data = [
            'at' => gmdate('c'),
            'httpStatus' => $error instanceof N11HttpFailure ? $error->httpStatus : null,
            'failureCode' => $error instanceof SyncFailure ? $error->httpStatus : null,
            'databaseCode' => $error instanceof \PDOException ? (int)($error->errorInfo[1] ?? 0) : null,
            'source' => basename($error->getFile()).':'.$error->getLine(),
            'retrySeconds' => $retrySeconds,
        ];
        $path = dirname(__DIR__).'/storage/n11-order-failure-'.$company.'.json';
        if (file_put_contents($path, json_encode($data, JSON_THROW_ON_ERROR), LOCK_EX) === false) {
            throw new \RuntimeException('Could not write n11 diagnostic.');
        }
    }

    public static function failure(\Throwable $error): array
    {
        $status=$error instanceof SyncFailure?$error->httpStatus:0;
        return ['code'=>'N11-READ-'.$status,'checkedAt'=>gmdate('c'),'message'=>match($status){
            401,403=>'n11 API anahtarını veya API şifresini kabul etmedi. Mevcut bağlantı bilgilerini kontrol edin.',
            429=>'n11 istek sınırı bildirdi. Kuyruk, belirtilen bekleme süresinden sonra tekrar deneyecek.',
            422=>'n11 yanıtı veri kontrolünü geçemedi. Tutarlar doğrulanana kadar müşteri satışlarına eklenmeyecek.',
            502=>'n11 yanıtı okunamadı; yeniden denenecek.',
            default=>'n11 okuma isteği tamamlanamadı. Kuyruk yeniden deneyecek.'}];
    }
}

<?php
declare(strict_types=1);
namespace Omnigo;

final class DeliveryTrackingRoutes
{
    public function __construct(private Database $db,private Security $security) {}

    public function publicHandle(string $path,string $method,?int $storeId=null): void
    {
        if($path!=='/api/delivery-tracking')return;
        if($method!=='POST')Http::fail(405,'Teslimat kodunu sorgulama alanından gönderin.');
        try{
            $this->security->consumeAttempt(hash('sha256','delivery-tracking:'.($_SERVER['REMOTE_ADDR']??'unknown')));
        }catch(HttpError $error){
            if($error->getCode()!==429)throw $error;
            header('Retry-After: 900');
            Http::fail(429,'Çok fazla sorgulama yapıldı. 15 dakika sonra tekrar deneyin.');
        }
        $input=Http::body(1024);
        $cipher=new DeliveryCipher(dirname(__DIR__).'/storage/backup.key');
        Http::json((new DeliveryTracking($this->db,$cipher))->lookup($input['code']??null,$storeId));
    }
}

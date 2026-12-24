<?php
declare(strict_types=1);
namespace Omnigo;
final class OrderRoutes
{
    public function __construct(private Database $db,private Security $security,private ?DeliveryCipher $cipher=null,private bool $allowCargo=false){}
    public function handle(string $path,string $method,array $user): void
    {
        if(in_array($path,['/api/admin/orders/trendyol-cargo','/api/trendyol-cargo/print-check'],true)){
            if(!$this->allowCargo)Http::fail(403,'Bu ortamda kargo değişikliği kapalı.');
            $print=$path==='/api/trendyol-cargo/print-check';
            if(!$print)Security::admin($user);
            if(!in_array($method,$print?['GET']:['GET','POST'],true))Http::fail(405,'Yöntem desteklenmiyor.');
            $company=$this->security->company($user,$_GET['company']??null);
            $key=dirname(__DIR__).'/storage/backup.key';
            $cargo=new TrendyolCargo($this->db,$this->cipher??new DeliveryCipher($key),new IntegrationVault($this->db,$key),new TrendyolCargoClient());
            Http::json($cargo->run($user,$company,$method==='GET'?$_GET:Http::body(2048),$method==='POST',$print));
        }
        if(!preg_match('#^/api/(?:admin/)?orders(?:/(-?[1-9][0-9]*|web-[a-f0-9]{32}-[a-f0-9]{24}))?$#D',$path,$match))return;
        if(str_starts_with($path,'/api/admin/'))Security::admin($user);
        $company=$this->security->company($user,$_GET['company']??null);
        if($method!=='GET')Http::fail(405,'Sipariş listesi yalnızca görüntülenebilir.');
        if(!isset($match[1])&&($_GET['view']??'')==='daily')Http::json((new OrderList($this->db))->dailyMarketplaceOrders($user,$company));
        $details=new OrderDetails($this->db,$this->cipher??new DeliveryCipher(dirname(__DIR__).'/storage/backup.key'));
        if(isset($match[1]))Http::json($details->detail($user,$company,is_numeric($match[1])?(int)$match[1]:$match[1]));
        $management=($_GET['view']??'')==='management';
        if($management&&!str_starts_with($path,'/api/admin/'))Http::fail(403,'Yönetici sipariş görünümü için yetkiniz yok.');
        Http::json((new OrderList($this->db,$details))->listing($user,$company,$_GET,$management));
    }
}

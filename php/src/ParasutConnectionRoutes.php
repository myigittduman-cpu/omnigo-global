<?php
declare(strict_types=1);
namespace Omnigo;

final class ParasutConnectionRoutes
{
    public function __construct(private Database $db,private Security $security,private array $config){}

    public function handle(string $method,array $user): never
    {
        Security::admin($user);
        PortalAccess::assertRole($this->config,'admin');
        if(!empty($this->config['store_review']))Http::fail(404,'Paraşüt bağlantı denemesi bu ortamda açık değil.');
        if($method!=='POST')Http::fail(405,'Paraşüt bağlantı denemesi işlemi desteklenmiyor.');
        $company=$this->security->company($user,$_GET['company']??null);
        $input=Http::body(24576,true);
        $mode=Validation::choice($input['mode']??null,['live','test']);
        $action=Validation::choice($input['action']??null,['start','complete','bills','verifySales','trial','orderQueue']);
        if($action==='orderQueue'){
            if($company!==4||$mode!=='live'||!FiestaParasutCards::trial($company)||!FiestaPaytrPayouts::matches($this->db,$company))
                Http::fail(403,'Bu işlem yalnız Fiesta yönetimi için açık.');
            try{
                $result=FiestaParasutOrders::local($this->db)->handle((int)$user['id'],$input);
            }catch(CommerceFailure $error){Http::fail(409,$error->getMessage());}
            catch(\Throwable){Http::fail(503,'Paraşüt işlem listesine ulaşılamadı. Lütfen yeniden deneyin.');}
            Http::json($result);
        }
        if($action==='trial'){
            if($mode!=='test'||!FiestaParasutCards::trial($company)||!FiestaPaytrPayouts::matches($this->db,$company))
                Http::fail(403,'Bu işlem yalnız Fiesta denemesi için açık.');
            try{
                $stock=FiestaParasutInventory::local()->snapshot();
                $trial=new FiestaParasutTrial($this->db,new DeliveryCipher(dirname(__DIR__).'/storage/backup.key'),$stock);
                Http::json($trial->handle((int)$user['id'],$input));
            }catch(CommerceFailure $error){Http::fail(409,$error->getMessage());}
        }


        if(FiestaParasutBridge::installed($company)&&$action!=='verifySales')
            Http::fail(409,'Fiesta için yalnızca mağazanın kendi Paraşüt bağlantı sayfasını kullanın.');
        $this->security->consumeAttempt(hash('sha256','parasut-check:'.$user['id'].':'.$company.':'.$action));
        $check=new ParasutConnectionCheck($this->db,new DeliveryCipher($this->config['commerce']['key_path']??dirname(__DIR__).'/storage/backup.key'),new CommerceTransport());
        if($action==='verifySales'){
            if($mode!=='live')Http::fail(400,'Canlı ortamı seçin.');
            Http::json($check->verifySales($company));
        }
        if($action==='bills'){
            $page=$input['page']??1;
            if($mode!=='live'||!is_int($page)||$page<1||$page>10000)Http::fail(400,'Fatura sayfasını kontrol edin.');
            Http::json($check->bills($company,$page));
        }
        Http::json($action==='start'?$check->start($company,$user,$mode,$this->config['origin'],$input):$check->complete($company,$user,$mode,$input));
    }
}

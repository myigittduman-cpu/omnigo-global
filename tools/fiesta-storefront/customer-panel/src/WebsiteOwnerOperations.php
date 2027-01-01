<?php
declare(strict_types=1);
namespace Omnigo;

final class WebsiteOwnerOperations
{
    public function __construct(private Database $db,private string $storage){}
    public static function audit(Database $db,int $company,array $actor,string $operation,string $project):void
    {
        $db->run('INSERT INTO audit(user_id,company_id,action,after_value,created) VALUES(?,?,?,?,?)',
            [$actor['id'],$company,$operation,json_encode(['site'=>$project],JSON_THROW_ON_ERROR),gmdate('c')]);
    }
    public function handle(array $actor,int $company,string $method,mixed $section):never
    {
        WebsiteOwnerAccess::requireOwner($this->db,$actor);
        if(!$this->db->one('SELECT id FROM companies WHERE id=?',[$company]))Http::fail(404,'Mağaza bulunamadı.');
        if(!in_array($section,['backups','domain'],true))Http::fail(400,'İşlem alanı seçin.');
        $isBackup=$section==='backups';
        $service=$isBackup?new WebsiteRecovery($this->db,$this->storage):new WebsiteOwnerDomain($this->db,$this->storage);
        if($method==='GET')Http::json($service->overview($actor,$company));
        if($method!=='POST')Http::fail(405,'Desteklenmeyen işlem.');
        $input=Http::body(4096);
        if(($input['company']??null)!==$company)Http::fail(409,'Mağaza değişti.');
        $action=$input['action']??null;
        if($isBackup){
            if(in_array($action,['backup','restore'],true))Http::json($service->queue($actor,$action,$input['name']??null),202);
            if($action==='close'){$service->close($actor,$input['snapshot']??null);Http::json(['closed'=>true]);}
            if(in_array($action,['preview','apply'],true))Http::json($service->site($actor,$company,$input,$action==='apply'));
        }else{
            if($action==='webStart'){
                header('Cache-Control: private, no-store');
                Http::json($service->quickStart($actor,$company,$input),202);
            }
            if(in_array($action,['pagesConnect','pagesDisconnect','dnsConnect','dnsDisconnect','spaceshipConnect','spaceshipDisconnect'],true)){
                $service->configure($actor,$company,$input);
                Http::json(['saved'=>true]);
            }
            if($action==='pagesStart'){
                $service->prepare($actor,$company,$input,true);
                Http::json(['queued'=>true],202);
            }
            if(in_array($action,['pagesStep','pagesStop','pagesRetry'],true)){
                $service->advance($actor,$company,$input);
                Http::json(['changed'=>$action==='pagesStop']+$service->overview($actor,$company));
            }
            if($action==='prepare'){$service->prepare($actor,$company,$input);Http::json(['saved'=>true]);}
            if($action==='verify')Http::json($service->verify($actor,$company,$input));
            if($action==='package')Http::json($service->package($actor,$company,$input));
        }
        Http::fail(400,'İşlem seçin.');
    }
}

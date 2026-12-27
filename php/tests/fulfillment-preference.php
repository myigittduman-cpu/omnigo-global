<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
use Omnigo\{CustomerBranding,Database,DeliveryMapper,DeliveryShippingLabels};

function assertFulfillment(bool $valid,string $message):void
{
    if(!$valid)throw new RuntimeException($message);
}

$db=new Database(['dsn'=>'sqlite::memory:']);
$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));
foreach([
    [1,'VİZYONA',null,false],
    [2,'TERZİOĞLU SHOP',null,true],
    [4,'FIESTA ANKASTRE',null,true],
    [5,'NEW CARRIER','carrier',true],
    [6,'NEW FLEET','own',false],
    [7,'UNCONFIGURED',null,false],
    [8,'OTHER','unknown',false],
    [9,'FIESTA ANKASTRE','own',false],
] as [$id,$name,$mode,$carrier]){
    $db->run('INSERT INTO companies(id,name) VALUES (?,?)',[$id,$name]);
    if($mode!==null){
        $profile=['servicePreferences'=>['fulfillment'=>$mode,'price'=>'external'],'phone'=>'private','notes'=>'private'];
        $db->run('INSERT INTO company_profiles(company_id,payload) VALUES (?,?)',[$id,json_encode($profile,JSON_THROW_ON_ERROR)]);
    }
    foreach(['admin','client'] as $role){
        $identity=CustomerBranding::read($db,$id,['id'=>11,'role'=>$role,'companyId'=>$id]);
        assertFulfillment(($identity['fulfillment']??null)===(in_array($mode,['carrier','own'],true)?$mode:null),'Unexpected fulfillment mode');
        assertFulfillment(!array_diff(array_keys($identity),['id','name','hasLogo','brandingVersion','menuLabels','fulfillment']),'Private fields leaked');
    }
    assertFulfillment(DeliveryShippingLabels::usesCarrierLabels($db,$id)===$carrier,'Incorrect document mode');
    $result=DeliveryMapper::applyContactRequirements($db,$id,['issues'=>['Teslimat telefonu eksik','Teslimat adresi eksik']]);
    assertFulfillment(($result['deliveryPhoneOptional']??false)===$carrier,'Unexpected phone requirement');
    assertFulfillment($result['issues']===($carrier?['Teslimat adresi eksik']:['Teslimat telefonu eksik','Teslimat adresi eksik']),'Unexpected validation change');
}

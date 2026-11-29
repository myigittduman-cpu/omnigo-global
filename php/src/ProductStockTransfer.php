<?php
declare(strict_types=1);
namespace Omnigo;

/** Ortak sayımın gönderimi mevcut, kimlik denetimli pazaryeri kuyruğuna yazılır. */
final class ProductStockTransfer
{
    public function __construct(private Database $db,private ?IntegrationVault $vault=null){}
    public function submit(int $company,array $input,array $user):array
    {
        Security::admin($user);
        $id=substr(hash('sha256','product-stock:'.$input['requestId']),0,36);
        $transfers=new MarketplaceListingTransfers($this->db,$this->vault);
        $previous=$transfers->latest($company,$input['productKey'],$id);
        if($previous['requestId']!==null)return $previous;
        $editor=$transfers->editor($company,$input['productKey']);$changes=[];
        foreach($editor['lines'] as $line)if($line['state']==='waiting')$changes[]=['provider'=>$line['provider'],'quantity'=>$input['amount']];
        if(!$changes)throw new \DomainException('Ortak stok kaydedildi; gönderime uygun güncel pazaryeri ilanı bulunamadı.');
        return $transfers->submit($company,['cardKey'=>$input['productKey'],'requestId'=>$id,'confirmed'=>true,'changes'=>$changes],$user,(new InventorySettings($this->db))->preferences($company)['mode']==='horoz'?$input:null);
    }
}

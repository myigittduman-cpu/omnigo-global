<?php
declare(strict_types=1);
namespace Omnigo;

/** Ortak sayımın gönderimi mevcut, kimlik denetimli pazaryeri kuyruğuna yazılır. */
final class ProductStockTransfer
{
    public function __construct(private Database $db,private ?IntegrationVault $vault=null){}
    public static function transferId(string $request): string
    {
        return substr(hash('sha256','product-stock:'.$request),0,36);
    }
    public function submit(int $company,array $input,array $user):array
    {
        if(($user['role']??'')!=='admin'&&!CustomerPermissions::storeOperator($this->db,$user,$company))Http::fail(403,'Bu mağazada ürün yönetimi yetkiniz yok.');
        $id=self::transferId($input['requestId']);
        $transfers=new MarketplaceListingTransfers($this->db,$this->vault);
        $common=(new InventoryCommonStock($this->db))->enabled($company);
        $previous=$transfers->latest($company,$input['productKey'],$id);
        if($previous['requestId']!==null){
            if($common&&array_values(array_unique(array_column($previous['changes'],'quantity')))!==[$input['amount']])
                throw new \DomainException('İşlem kimliği farklı bir stok adedi için kullanılmış.');
            return $previous;
        }
        $editor=$transfers->editor($company,$input['productKey'],manual:true);$changes=[];
        $activeOnly=$common&&($input['activeOnly']??false)===true;
        foreach($editor['lines'] as $line)if(
            (!$activeOnly||(!$line['closed']&&$line['quantity']!==$input['amount']))
            &&$line['state']==='waiting'&&empty($line['manualBlocks']['quantity']))
            $changes[]=['provider'=>$line['provider'],'quantity'=>$input['amount']];
        if(!$changes)throw new \DomainException($common?'Gönderime uygun güncel pazaryeri ilanı bulunamadı.':'Ortak stok kaydedildi; gönderime uygun güncel pazaryeri ilanı bulunamadı.');
        $sharedStock=!$common&&(new InventorySettings($this->db))->preferences($company)['mode']==='horoz'?$input:null;
        return $transfers->submit($company,['cardKey'=>$input['productKey'],'requestId'=>$id,'confirmed'=>true,'changes'=>$changes],
            $user,$sharedStock,commonEdit:$common);
    }
}

<?php
declare(strict_types=1);
namespace Omnigo;

/** Ürün kartının sayım girişi mevcut kalıcı stok komutunu kullanır. */
final class InventoryProductStock
{
    public function __construct(private Database $db){}
    private function authorize(int $company,array $user):void
    {
        Security::admin($user);
        (new CustomerPermissions($this->db,$company))->require($user,'inventory','editStock');
    }
    public static function requireSaleCommand(array $input,array $user):void
    {
        if(InventoryPermissionPolicy::commandAction($input)==='editStock'){
            Security::admin($user);
            Http::fail(409,'Stok adedini ürün kartının Fiyat / Stok bölümünden düzenleyin.');
        }
    }
    public function save(int $company,array $input,array $user):array
    {
        $this->authorize($company,$user);
        if(!in_array($input['mode']??null,['set','initialize'],true))throw new \InvalidArgumentException('Ürün kartından yalnız güncel stok adedi kaydedilebilir.');
        if((new InventoryCommonStock($this->db))->enabled($company)){
            if(!is_int($input['amount']??null)||$input['amount']<0||$input['amount']>100000000
                ||!is_string($input['productKey']??null)||!preg_match('/^[a-f0-9]{64}$/D',$input['productKey'])
                ||!is_string($input['requestId']??null)||!preg_match('/^[a-zA-Z0-9-]{16,80}$/D',$input['requestId']))
                throw new \InvalidArgumentException('Ürünü ve gönderilecek stok adedini kontrol edin.');
            $transfer=(new ProductStockTransfer($this->db))->submit($company,$input,$user);
            $item=(new InventoryRead($this->db))->productDetail($company,$input['productKey'])['items'][0];
            return ['requestId'=>$input['requestId'],'state'=>'done','result'=>null,
                'stock'=>self::fields($item),'marketplaceTransfer'=>$transfer];
        }
        if(MarketplaceStockJob::allowed($this->db,MarketplaceStockPilot::load(),$company)){
            if(!is_int($input['amount']??null)||$input['amount']<0)throw new \InvalidArgumentException('Pazaryerine gönderilecek stok negatif olamaz.');
            if(is_string($input['productKey']??null)&&is_string($input['requestId']??null))(new ProductStockRebase($this->db))->requireReady($company,$input['productKey'],$input['requestId']);
        }
        $command=(new InventoryCommands($this->db))->submit($company,$input,(int)$user['id']);
        if($command['state']==='pending')$command=(new InventoryCommandCompletion($this->db))->finish($company,$command['requestId']);
        $response=$this->status($company,$command['requestId'],$user);
        if($response['state']==='done'&&MarketplaceStockJob::allowed($this->db,MarketplaceStockPilot::load(),$company)){
            try{$response['marketplaceTransfer']=(new ProductStockTransfer($this->db))->submit($company,$input,$user);}
            catch(\DomainException|\InvalidArgumentException|\OutOfBoundsException $error){$response['marketplaceTransferError']=$error->getMessage();}
        }
        return $response;
    }
    public function status(int $company,mixed $request,array $user):array
    {
        $this->authorize($company,$user);
        if(!is_string($request)||!preg_match('/^[a-zA-Z0-9-]{16,80}$/D',$request))throw new \InvalidArgumentException('Stok işlem kimliğini kontrol edin.');
        $row=$this->db->one('SELECT product_key,mode,state,result FROM inventory_commands WHERE company_id=? AND request_id=?',[$company,$request]);
        if(!$row||!in_array($row['mode'],['set','initialize'],true))throw new \OutOfBoundsException('Ürün kartı stok kaydı bulunamadı.');
        $response=['requestId'=>$request,'state'=>$row['state'],'result'=>$row['result']?json_decode($row['result'],true,32,JSON_THROW_ON_ERROR):null];
        if($row['state']==='done'){
            $item=(new InventoryRead($this->db))->productDetail($company,$row['product_key'],null,true)['items'][0];
            $response['stock']=self::fields($item);
        }
        return $response;
    }

    private static function fields(array $item): array
    {
        return array_intersect_key($item,array_flip(['quantity','storeQuantity','totalQuantity','version','sourceVersion','updated','pending','marketplaceStockDifferent']));
    }
}

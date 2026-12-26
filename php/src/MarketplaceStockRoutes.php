<?php
declare(strict_types=1);
namespace Omnigo;

final class MarketplaceStockRoutes
{
    public function __construct(private Database $db,private Security $security){}
    public function handle(string $path,string $method,array $user):void
    {
        if($path==='/api/inventory/listing-sale'){
            $company=$this->security->company($user,$_GET['company']??null);
            MarketplaceStockPolicy::requireOperator($this->db,$company,$user);
            (new CustomerPermissions($this->db,$company))->require($user,'inventory');
            $sale=new MarketplaceListingSale($this->db,MarketplaceStockPilot::load());
            try{
                if($method==='GET'&&isset($_GET['cards'])){
                    $cards=$_GET['cards'];$requests=$_GET['requests']??'';
                    if(!is_string($cards)||!is_string($requests))Http::fail(400,'Stok kartı veya işlem numarası geçersiz.');
                    Http::json($sale->page($company,explode(',',$cards),$requests===''?[]:explode(',',$requests)));
                }
                $card=$_GET['card']??null;
                if(!is_string($card))Http::fail(400,'Stok kartı geçersiz.');
                if($method==='GET')Http::json($sale->offers($company,$card,is_string($_GET['requestId']??null)?$_GET['requestId']:null));
                if($method==='POST'){
                    $input=Http::body(associative:true);
                    Http::json(array_key_exists('changes',$input)?$sale->enqueueBatch($company,$card,$input,$user):$sale->enqueue($company,$card,$input,$user),202);
                }
                Http::fail(405,'Bu işlem desteklenmiyor.');
            }catch(\InvalidArgumentException $error){Http::fail(400,$error->getMessage());}
            catch(\OutOfBoundsException $error){Http::fail(404,$error->getMessage());}
            catch(\DomainException $error){Http::fail(409,$error->getMessage());}
        }
        if($path==='/api/inventory/transfer-status'){
            if(!in_array($method,['GET','POST'],true))Http::fail(405,'Bu işlem desteklenmiyor.');
            $company=$this->security->company($user,$_GET['company']??null);
            MarketplaceStockPolicy::requireOperator($this->db,$company,$user);
            $card=$_GET['card']??null;
            if($card!==null&&!is_string($card))Http::fail(400,'Stok kartı geçersiz.');
            (new CustomerPermissions($this->db,$company))->require($user,$card===null?'fileCenter':'inventory');
            try{
                $transfers=new MarketplaceListingTransfers($this->db);
                if($method==='POST')Http::json($transfers->retry($company,Http::body(),$user),202);
                $group=$_GET['group']??null;
                if($group!==null&&!is_string($group))Http::fail(400,'Aktarım grubu geçersiz.');
                Http::json($transfers->status($company,$card,
                    array_key_exists('page',$_GET)?(int)$_GET['page']:null,$group,(int)($_GET['pageSize']??20)));
            }catch(\InvalidArgumentException $error){Http::fail(400,$error->getMessage());}
            catch(\DomainException $error){Http::fail(409,$error->getMessage());}
            catch(\OutOfBoundsException $error){Http::fail(404,$error->getMessage());}
        }
        if(!in_array($path,['/api/inventory/marketplace-stock','/api/inventory/active-marketplace-stock'],true))return;
        $company=$this->security->company($user,$_GET['company']??null);
        MarketplaceStockPolicy::requireOperator($this->db,$company,$user);
        $pilot=$path==='/api/inventory/active-marketplace-stock'?MarketplaceStockPilot::load():null;
        if($pilot&&!MarketplaceStockJob::allowed($this->db,$pilot,$company))Http::fail(403,'Bu mağaza için pazaryeri stok yönetimi etkin değil.');
        $queue=new MarketplaceStockQueue($this->db,new MarketplaceStockPolicy($this->db),$pilot);
        try{
            if($method==='GET'&&$pilot&&isset($_GET['editor'])){
                $editor=(new MarketplaceListingTransfers($this->db))->editor($company,(string)$_GET['editor'],manual:true);
                // Scope the interactive rows only. Preserve historical jobs and the automatic stock plan.
                $enabled=array_fill_keys(CustomerMarketplaces::activeNames($this->db,$company),true);
                $editor['lines']=array_values(array_filter($editor['lines'],static fn(array $line):bool=>isset($enabled[$line['provider']])));
                Http::json($editor);
            }
            if($method==='GET'&&$pilot&&isset($_GET['transfer'])){
                Http::json((new MarketplaceListingTransfers($this->db))->latest($company,(string)$_GET['transfer'],isset($_GET['requestId'])?(string)$_GET['requestId']:null));
            }
            if($method==='GET'&&$pilot&&isset($_GET['priceRequest'])){
                Http::json(['results'=>(new MarketplacePriceQueue($this->db))->results($company,(string)$_GET['priceRequest'])]);
            }
            if($method==='GET')Http::json($queue->get($company,(string)($_GET['requestId']??''),$user));
            if($method==='POST'){
                $input=Http::body();
                if($pilot&&($input['action']??null)==='transfer')Http::json((new MarketplaceListingTransfers($this->db))->submit($company,$input,$user),202);
                if($pilot&&($input['action']??null)==='price')Http::json(['results'=>(new MarketplacePriceQueue($this->db))->add($company,$input,$user)],202);
                if((new InventoryCommonStock($this->db))->enabled($company))
                    throw new \DomainException(InventoryCommonStock::COMMON_EDITOR);
                if($pilot&&($input['action']??null)==='group'){
                    $targets=$input['targets']??null;$product=$input['productKey']??null;
                    if(($input['confirmed']??false)!==true||!is_array($targets)||!array_is_list($targets)||!$targets||count($targets)>100||!is_string($product))
                        throw new \InvalidArgumentException('Gönderilecek ürün ve ilanlar doğrulanamadı.');
                    $results=[];
                    foreach($targets as $target){
                        if($target instanceof \stdClass)$target=get_object_vars($target);
                        if(!is_array($target))throw new \InvalidArgumentException('İlan bilgisi geçersiz.');
                        try{
                            $job=$queue->submit($company,array_merge($target,['productKey'=>$product,'quantity'=>$input['quantity']??null,'confirmed'=>true]),$user);
                            $results[]=['state'=>$job['state'],'requestId'=>$job['requestId']];
                        }catch(\InvalidArgumentException|\DomainException|\OutOfBoundsException $error){$results[]=['error'=>$error->getMessage()];}
                    }
                    Http::json(['results'=>$results],202);
                }
                if(($input['action']??'')==='retry'){
                    if(($input['confirmed']??false)!==true)throw new \InvalidArgumentException($pilot?'Önceki stok işleminin sonucunu kontrol etmek için onay verin.':'Aynı stok adedini yeniden göndermek için onay verin.');
                    Http::json($queue->retry($company,(string)($input['requestId']??''),$user),202);
                }
                Http::json($queue->submit($company,$input,$user),202);
            }
            Http::fail(405,'Bu pazaryeri stok işlemi desteklenmiyor.');
        }catch(\InvalidArgumentException $error){Http::fail(400,$error->getMessage());}
        catch(\OutOfBoundsException $error){Http::fail(404,$error->getMessage());}
        catch(\DomainException $error){Http::fail(409,$error->getMessage());}
    }
}

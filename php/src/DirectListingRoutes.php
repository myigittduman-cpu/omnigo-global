<?php
declare(strict_types=1);
namespace Omnigo;

/** Direct listing routes share the stock card's identity, authorization and saved draft. */
final class DirectListingRoutes
{
    public function __construct(private Database $db){}

    public static function connection(Database $db,int $company,string $provider):array
    {
        if(!in_array($provider,DirectListingPublication::PROVIDERS,true)||!InventoryWorkflow::enabled($db,$company))
            throw new \OutOfBoundsException('Pazaryeri bulunamadı.');
        $connection=(new DirectMarketplaceStore($db))->read($company,$provider);
        $fields=$connection['fields']??[];
        if(!$connection||!empty($fields['removed'])||!empty($fields['hidden']))
            throw new \DomainException('Bu mağazanın pazaryeri bağlantısı etkin değil.');
        $validated=DirectMarketplaceConnections::validate($provider,$fields);
        if($provider==='amazontr'&&empty($validated['sellerId']))throw new \DomainException('Amazon satıcı kimliği gerekiyor.');
        return [$validated,$connection['version']];
    }

    public static function approved(Database $db,int $company,string $provider,int $version):bool
    {
        $data=MarketplacePublicationAccess::read($db,$company,$provider);
        return ($data['approved']??null)===true&&($data['connectionVersion']??null)===$version&&
            ($data['integrator']??null)==='omnigo_dev'&&($data['stageVerified']??null)===true;
    }

    public function handle(int $company,array $card,string $provider,string $method,array $input,int $actor):never
    {
        $key=$card['product_key'];
        (new InventoryVisibility($this->db))->requireVisible($company,$key);
        [$config,$version]=self::connection($this->db,$company,$provider);
        $queue=new MarketplacePublicationQueue($this->db);
        $action=$input['action']??'';
        if($method==='GET'&&$action===''){
            Http::json(['connected'=>true,'ready'=>$queue->ready()&&self::approved($this->db,$company,$provider,$version),
                'job'=>$queue->status($company,$key,$provider)]);
        }
        try{
            if($method==='GET'){
                $gateway=new DirectListingPublication($provider,$config,time()+20);
                if($action==='categories'){
                    $keyword=InventoryProductConfiguration::text($input['keyword']??'',140);
                    $itemName=$provider==='amazontr'?InventoryProductConfiguration::text($input['itemName']??'',500):'';
                    Http::json(['items'=>$gateway->categories($keyword,$itemName)]);
                }
                if($action==='category-fields')
                    Http::json(['fields'=>$gateway->fields(InventoryProductConfiguration::text($input['category']??'',120))]);
                if($action==='values')
                    Http::json(['items'=>$gateway->values(InventoryProductConfiguration::text($input['code']??'',120))]);
            }
            if($method==='POST'&&in_array($action,['preview','submit'],true)){
                $content=(new InventoryProductContent($this->db,new InventoryImageFile(dirname(__DIR__).'/storage/inventory-images')))->configuration($company,$key);
                if(($input['version']??null)!==$content['version'])
                    throw new \DomainException('İlan taslağı değişti. Kartı yeniden açın.');
                if($content['variants'])throw new \DomainException('Bu ürün gönderimi tek barkodlu stok kartı gerektiriyor.');
                $draft=array_column($content['listingDrafts'],null,'provider')[$provider]??null;
                if(!$draft)throw new \DomainException('Önce bu pazaryerinin ilan taslağını kaydedin.');
                if($action==='submit')Http::json($queue->enqueueDirect($company,$card,$actor,$provider,$draft,$input),202);
                $gateway=new DirectListingPublication($provider,$config,time()+24);
                $fields=MarketplacePublicationImages::fields($this->db,$company,$card,$provider,$draft['publicationDraft']??[]);
                Http::json($gateway->preview($gateway->prepare($card,$draft,$fields)));
            }
        }catch(MarketplaceStockFailure $error){
            $status=$error->httpStatus;
            Http::fail(502,'Pazaryeri ürün servisi yanıtı doğrulanamadı'.($status&&$status>=400?' (HTTP '.$status.')':'').'.');
        }
        Http::fail(405,'İşlem desteklenmiyor.');
    }
}

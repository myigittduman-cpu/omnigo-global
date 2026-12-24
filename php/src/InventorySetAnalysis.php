<?php
declare(strict_types=1);
namespace Omnigo;

/** Read-only comparison. The verified catalogue is the only source of marketplace prices. */
final class InventorySetAnalysis
{
    public function __construct(private Database $db){}

    public function handle(Security $security,string $method,array $user):void
    {
        if(!in_array($method,['GET','POST'],true))Http::fail(405,'Desteklenmeyen analiz işlemi.');
        if($method==='POST')Security::admin($user);
        $company=$security->company($user,$_GET['company']??null);
        $policy=new CustomerPermissions($this->db,$company);
        $policy->require($user,'inventory');
        $policy->require($user,'inventory','viewMarketplaceStocks');
        if($policy->protectsLifecycle($user)||!CustomerPermissions::storeOverview($this->db,$user,$company))Security::admin($user);
        $prices=$policy->allows($user,'inventory','viewSales');
        $costs=$prices&&$policy->allows($user,'inventory','viewPurchasePrice');
        if($method==='POST'){
            Http::json((new InventorySetDefinitions($this->db))->save($company,$user,Http::body(16384,true)));
        }
        Http::json($this->read($company,$prices,$costs)+['canSave'=>($user['role']??'')==='admin']);
    }

    public function read(int $company,bool $prices,bool $costs=false):array
    {
        $page=(new InventoryMarketplaceStatus($this->db))->listing($company,['presence'=>'all','export'=>'xlsx']);
        $cards=array_column($page['items'],null,'key');
        $costs=$prices&&$costs;
        if($costs){
            $purchase=new InventoryPurchasePrices($this->db);
            foreach(array_chunk(array_keys($cards),500) as $keys){
                foreach($purchase->forKeys($company,$keys) as $key=>$price){
                    $cards[$key]['costCents']=$price['purchasePriceCents'];
                }
            }
        }
        $byCode=[];$issues=[];$sets=[];
        foreach($cards as $key=>$card){
            foreach(['sku','barcode'] as $field){
                $code=trim((string)$card[$field]);
                if($code!=='')$byCode[$field][$code][]=$key;
            }
        }
        foreach($cards as $key=>&$card){
            $ambiguous=false;
            foreach(['sku'=>'Stok kodu','barcode'=>'Barkod'] as $field=>$label){
                $code=trim((string)$card[$field]);
                if($code==='')$issues[]=[$card['sku'],'Stok Kartları',$label.' eksik'];
                elseif(count($byCode[$field][$code])>1){
                    $issues[]=[$card['sku'],'Stok Kartları',$label.' birden çok karta bağlı'];
                    $ambiguous=true;
                }
            }
            $quantities=[];$amounts=[];$offers=[];
            foreach($card['markets'] as $provider=>$market){
                if($market['presence']==='review'||$market['offerCount']>1||$market['status']==='conflict'){
                    $issues[]=[$card['sku'],$provider,'İlan eşleşmesini inceleyin'];
                    continue;
                }
                if($market['presence']!=='present'||!in_array($market['status'],['active','out_of_stock'],true)){
                    if($market['offerCount']&&$market['status']==='unknown')$issues[]=[$card['sku'],$provider,'Güncel ilan doğrulanamadı'];
                    continue;
                }
                if($ambiguous)continue;
                $qty=$market['quantity'];
                $price=$market['priceCents'];
                if(is_int($qty))$quantities[$qty]=true;
                if($prices){
                    if(is_int($price))$amounts[$price]=true;
                    else $issues[]=[$card['sku'],$provider,'Güncel satış fiyatı eksik'];
                }
                $offers[$provider]=['quantity'=>$qty]+($prices?['priceCents'=>$price]:[]);
            }
            $card['markets']=$offers;
            if(count($quantities)>1)$issues[]=[$card['sku'],'Pazaryerleri','Stok adetleri farklı'];
            if(count($amounts)>1)$issues[]=[$card['sku'],'Pazaryerleri','Kanal fiyatları farklı'];
        }
        unset($card);
        if(WebsiteAccess::available($this->db,$company)){
            $raw=WebsiteDeploymentSettings::value('OMNIGO_WEBSITE_STOCK_BUNDLES','stockBundles');
            $definitions=$raw!==''?json_decode($raw,true,16,JSON_THROW_ON_ERROR):[];
            foreach($this->db->all('SELECT project_key,published_payload FROM website_projects WHERE company_id=? AND published_payload IS NOT NULL',[$company]) as $project){
                $id=$project['project_key'];
                $site=json_decode($project['published_payload'],true,32,JSON_THROW_ON_ERROR);
                $bundles=WebsiteOrderStock::enabled($id)?($definitions[$id]??[]):[];
                foreach($site['catalog']??[] as $product){
                    $sku=trim((string)($product['sku']??''));
                    $parts=$bundles[$sku]??[$sku];
                    if(!is_array($parts)||!array_is_list($parts)||count($parts)>20||count($parts)<(isset($bundles[$sku])?2:1)){
                        $issues[]=[$sku,'Web sitesi','Set tanımı geçersiz'];
                        continue;
                    }
                    $keys=[];
                    foreach($parts as $part){
                        $matches=is_string($part)?($byCode['sku'][$part]??[]):[];
                        if(count($matches)!==1||isset($bundles[$part])||isset($keys[$matches[0]])){
                            $issues[]=[$sku,'Web sitesi','Bağlı ilanlarda tekil kart eşleşmesi doğrulanamadı'];
                            continue 2;
                        }
                        $keys[$matches[0]]=true;
                    }
                    if(count($keys)>1)$sets[]=['sku'=>$sku,'keys'=>array_keys($keys)];
                    if($prices&&($product['priceCents']??0)>0){
                        $offers=array_column(array_intersect_key($cards,$keys),'markets');
                        foreach($offers[0] as $provider=>$_){
                            $sum=0;
                            foreach($offers as $row){
                                if(!isset($row[$provider]['priceCents']))continue 2;
                                $sum+=$row[$provider]['priceCents'];
                            }
                            if($sum!==$product['priceCents'])$issues[]=[$sku,'Web sitesi · '.$provider,'Fiyat farkı var'];
                        }
                    }
                }
            }
        }
        $providers=array_column($page['providers'],'name');
        $saved=(new InventorySetDefinitions($this->db))->listing($company,$costs,$providers);
        foreach($saved as $definition){
            if(array_diff_key(array_flip($definition['keys']),$cards))$issues[]=[$definition['sku'],'Set reçetesi','Bileşen bulunamadı'];
        }
        return ['cards'=>array_values($cards)]+compact('company','prices','costs','issues','sets','providers','saved');
    }
}

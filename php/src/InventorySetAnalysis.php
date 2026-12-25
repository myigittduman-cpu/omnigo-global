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

    private static function identity(string $field,string $value):string
    {
        $value=trim($value);
        return $field==='barcode'?(InventoryProductMatch::barcode($value)?:$value):InventoryLiveSkuIdentity::normalize($value);
    }

    /** A contradictory identifier vetoes even an exact SKU match. */
    private static function proof(array $source,array $card,array $byCode):?array
    {
        $facts=[];$codes=[];
        foreach(['sku','gtin','ean','barcode'] as $type){
            $field=$type==='sku'?'sku':'barcode';
            $code=self::identity($field,(string)($source[$type]??''));
            if($code==='')continue;
            if(isset($codes[$field])&&$codes[$field]!==$code)return null;
            $codes[$field]=$code;
            $expected=self::identity($field,(string)$card[$field]);
            $keys=$byCode[$field][$code]??[];
            if(($expected!==''&&$expected!==$code)||($keys&&$keys!==[$card['key']]))return null;
            if($keys&&($field==='sku'||InventoryProductMatch::barcode($code)!=='')){
                $facts[$field]=($field==='sku'?'SKU ':'Barkod ').$card[$field];
            }
        }
        return array_values($facts);
    }

    public function read(int $company,bool $prices,bool $costs=false):array
    {
        $page=(new InventoryMarketplaceStatus($this->db))->analysisSnapshot($company);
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
        $byCode=[];$issues=[];$sets=[];$matches=[];
        foreach($page['identityCards'] as $key=>$card){
            foreach(['sku','barcode'] as $field){
                $code=self::identity($field,(string)$card[$field]);
                if($code!=='')$byCode[$field][$code][]=$key;
            }
        }
        foreach($cards as $key=>&$card){
            $ambiguous=false;
            foreach(['sku'=>'Stok kodu','barcode'=>'Barkod'] as $field=>$label){
                $code=self::identity($field,(string)$card[$field]);
                if($code==='')$issues[]=[$card['sku'],'Stok Kartları',$label.' eksik'];
                elseif(count($byCode[$field][$code])>1){
                    $issues[]=[$card['sku'],'Stok Kartları',$label.' birden çok karta bağlı'];
                    $ambiguous=true;
                }
            }
            $quantities=[];$amounts=[];$offers=[];$proof=[];$missing=[];$conflict=$ambiguous;
            foreach($card['markets'] as $provider=>$market){
                if($market['presence']==='review'||$market['offerCount']>1||$market['status']==='conflict'){
                    $conflict=true;
                    $issues[]=[$card['sku'],$provider,'İlan eşleşmesini inceleyin'];
                    continue;
                }
                if($market['presence']!=='present'||!in_array($market['status'],['active','out_of_stock'],true)){
                    if($market['presence']==='missing')$missing[]=$provider;
                    if($market['offerCount']&&$market['status']==='unknown')$issues[]=[$card['sku'],$provider,'Güncel ilan doğrulanamadı'];
                    continue;
                }
                if($ambiguous)continue;
                if(isset($market['source'])){
                    $facts=self::proof($market['source'],$card,$byCode);
                    if($facts===null){
                        $conflict=true;
                        $issues[]=[$card['sku'],$provider,'İlan kodu veya barkodu stok kartıyla çelişiyor'];
                        continue;
                    }
                    if($facts&&$market['status']==='active')$proof[]=$provider.' · '.implode(' + ',$facts);
                }
                $qty=$market['quantity'];
                $price=$market['priceCents'];
                if(is_int($qty))$quantities[$qty]=true;
                if($prices){
                    if(is_int($price))$amounts[$price]=true;
                    else $issues[]=[$card['sku'],$provider,'Güncel satış fiyatı eksik'];
                }
                $offers[$provider]=['quantity'=>$qty]+($prices?['priceCents'=>$price]:[]);
            }
            if(!$conflict&&$proof)$matches[]=['key'=>$key,'sku'=>$card['sku'],'evidence'=>$proof,'missing'=>$missing];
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
                        $components=is_string($part)?($byCode['sku'][self::identity('sku',$part)]??[]):[];
                        if(count($components)!==1||!isset($cards[$components[0]])||trim($cards[$components[0]]['sku'])!==$part
                            ||isset($bundles[$part])||isset($keys[$components[0]])){
                            $issues[]=[$sku,'Web sitesi','Bağlı ilanlarda tekil kart eşleşmesi doğrulanamadı'];
                            continue 2;
                        }
                        $keys[$components[0]]=true;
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
        return ['cards'=>array_values($cards)]+compact('company','prices','costs','issues','sets','providers','saved','matches');
    }
}

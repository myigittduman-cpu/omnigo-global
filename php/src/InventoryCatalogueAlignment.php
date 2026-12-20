<?php
declare(strict_types=1);
namespace Omnigo;

/** Store-scoped catalogue maintenance. Original card keys and historical movements remain available. */
final class InventoryCatalogueAlignment
{
    private const INDEPENDENT=['inventory_manual_products','inventory_purchase_prices','inventory_ledger',
        'inventory_pending_lines','inventory_commands','inventory_removed_products','inventory_local_prices',
        'inventory_product_content','inventory_category_cards'];

    public function __construct(private Database $db){}

    public function run(int $company,?callable $backup=null):array
    {
        return $this->align($company,$backup,null);
    }

    /** Reviewed source key => destination key. No fuzzy matching or other catalogue actions. */
    public function channelCodes(int $company,array $permitted,?callable $backup=null,array $sellerProof=[]):array
    {
        return $this->align($company,$backup,$permitted,$sellerProof);
    }

    private function align(int $company,?callable $backup,?array $permitted,array $sellerProof=[]):array
    {
        $work=function()use($company,$backup,$permitted,$sellerProof):array{
            if($backup)$this->db->one('SELECT company_id FROM inventory_jobs WHERE company_id=?'.$this->db->lock(),[$company]);
            $lock=$backup?$this->db->lock():'';
            if(!$this->db->one('SELECT id FROM companies WHERE id=?'.$lock,[$company]))throw new \DomainException('Mağaza bulunamadı.');
            $profile=$this->db->one('SELECT payload FROM company_profiles WHERE company_id=?'.$lock,[$company]);
            $payload=json_decode($profile['payload']??'{}',true,64,JSON_THROW_ON_ERROR);
            $members=$payload[InventoryLiveSkuIdentity::POLICY]['members']??[];
            $rows=$this->db->all("SELECT p.product_key,p.sku,p.barcode,p.title,p.quantity,p.image_url,p.version FROM inventory_products p
                WHERE p.company_id=? AND ".InventoryStockCard::primaryProductSql($this->db),[$company]);
            $cards=array_column($rows,null,'product_key');
            $protected=$this->protectedCards($company,$payload,$permitted!==null);
            $offers=$this->db->all("SELECT product_key,listing_key,remote_id,provider,sku,evidence,observed_at FROM inventory_listings
                WHERE company_id=? AND remote_id NOT LIKE 'order-sku:%'",[$company]);
            $byCard=[];
            foreach($offers as $offer)$byCard[$offer['product_key']][]=$offer;
            $cuts=[];
            foreach(InventoryCatalogPage::LABELS as $code=>$label){
                if($permitted===null&&$code==='pttavm')continue;
                $cuts[$label]=InventoryMarketplaceFilter::verifiedPassStart($this->db,$company,$code);
            }
            if($permitted!==null){
                $categories=IntegrationImportSchema::tableAvailable($this->db,'inventory_category_cards','product_key')
                    ?array_column($this->db->all('SELECT product_key,category_key FROM inventory_category_cards WHERE company_id=?',[$company]),'category_key','product_key'):[];
                $aliases=InventoryChannelCodeAlignment::plans($cards,$byCard,$cuts,$protected,$categories,$permitted,$sellerProof);
                $deferred=array_diff_key($permitted,$aliases);
                $idefix=[];
            }else{
                $groups=[];
                foreach($cards as $key=>$card){
                    $gtin=InventoryProductMatch::barcode($card['barcode']);
                    if($gtin!==''&&isset($byCard[$key]))$groups[$gtin][]=$key;
                }
                $idefix=InventoryIdefixCatalogueAlignment::plans($cards,$byCard,$cuts,$protected);
                $aliases=array_map(static fn(array $plan):string=>$plan['target'],$idefix);
                $targets=array_fill_keys(array_values($aliases),true);
                $deferred=[];
                foreach($groups as $gtin=>$keys){
                    $keys=array_values(array_filter($keys,static fn($key)=>!isset($idefix[$key])));
                    if(count($keys)<2)continue;
                    foreach($keys as $key)if(isset($targets[$key]))$protected[$key]['owned']=true;
                    $group=$this->group($keys,$cards,$byCard,$cuts,(string)$gtin,$protected);
                    if(!$group){$deferred[]=$gtin;continue;}
                    $aliases+=$group;
                }
            }
            ksort($aliases);
            ksort($idefix);
            $idefixGtinMatches=count(array_filter($idefix,static fn(array $plan):bool=>!empty($plan['exactGtin'])));
            $bindings=[];
            if($permitted!==null)foreach($aliases as $source=>$target){
                if($cards[$source]['barcode']!=='')continue;
                $offer=$byCard[$source][0];
                $ev=json_decode($offer['evidence'],true,64,JSON_THROW_ON_ERROR);
                $bindings[$offer['listing_key']]=['target'=>$target,'sku'=>$offer['sku'],'ean'=>$ev['pttEan'],'stockBarcode'=>$ev['stockBarcode']];
            }
            $report=['mergedCards'=>count($aliases),'idefixModelMatches'=>count($idefix)-$idefixGtinMatches,
                'idefixGtinMatches'=>$idefixGtinMatches,'deferredGroups'=>count($deferred),
                'planHash'=>hash('sha256',json_encode([$company,$aliases,$idefix,$bindings],JSON_THROW_ON_ERROR)),'matches'=>[]];
            foreach($aliases as $source=>$target)$report['matches'][]=['from'=>$cards[$source]['sku'],'to'=>$cards[$target]['sku']];
            if(!$backup||!$aliases)return $report;
            $changed=array_fill_keys([...array_keys($aliases),...array_values($aliases)],true);
            $backup(['company'=>$company,'profile'=>$profile,'members'=>$aliases,'planHash'=>$report['planHash'],'cards'=>array_intersect_key($cards,$changed),
                'listings'=>array_map(static fn($row)=>array_intersect_key($row,array_flip(['product_key','provider','listing_key','evidence'])),
                    array_merge(...array_values(array_intersect_key($byCard,$aliases))))]);
            foreach($aliases as $source=>$target){
                $offer=$byCard[$source][0];
                $binding=$bindings[$offer['listing_key']]??null;
                if($binding&&$offer['provider']==='PTT AVM'){
                    $ev=json_decode($offer['evidence'],true,64,JSON_THROW_ON_ERROR);
                    $ev['pttSellerCard']=$binding;
                    $this->db->run('UPDATE inventory_listings SET evidence=? WHERE company_id=? AND provider=? AND listing_key=?',
                        [json_encode($ev,JSON_THROW_ON_ERROR),$company,$offer['provider'],$offer['listing_key']]);
                }
                $this->db->run("UPDATE inventory_listings SET product_key=? WHERE company_id=? AND product_key=? AND remote_id NOT LIKE 'order-sku:%'",[$target,$company,$source]);
                $this->db->run('UPDATE inventory_products SET version=version+1 WHERE company_id=? AND product_key IN (?,?)',[$company,$source,$target]);
            }
            $payload[InventoryLiveSkuIdentity::POLICY]['members']=$members+$aliases;
            if($idefix){
                $listingMembers=$payload[InventoryLiveSkuIdentity::POLICY]['idefixOffers']??[];
                foreach($idefix as $plan){
                    $listingMembers[$plan['listing']]=array_diff_key($plan,['listing'=>true,'exactGtin'=>true]);
                }
                $payload[InventoryLiveSkuIdentity::POLICY]['idefixOffers']=$listingMembers;
            }
            $json=json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
            if($profile)$this->db->run('UPDATE company_profiles SET payload=?,version=version+1 WHERE company_id=?',[$json,$company]);
            else $this->db->run('INSERT INTO company_profiles(company_id,payload) VALUES(?,?)',[$company,$json]);
            if($this->db->one('SELECT payload FROM company_profiles WHERE company_id=?',[$company])['payload']!==$json)
                throw new \RuntimeException('Stok kartı eşlemeleri eksiksiz kaydedilemedi.');
            $this->db->run('INSERT INTO audit(user_id,company_id,action,record_id,after_value,created) VALUES(NULL,?,?,NULL,?,?)',
                [$company,'Pazaryeri ilanları ortak Stok Kartlarında birleştirildi',json_encode($report,JSON_THROW_ON_ERROR),gmdate('c')]);
            return $report;
        };
        return $backup?TransactionRetry::run($this->db,$work):$work();
    }

    private function group(array $keys,array $cards,array $offers,array $cuts,string $gtin,array $protected):array
    {
        $providers=[];$sizes=[];$names=[];
        foreach($keys as $key){
            $names[]=$cards[$key]['title'];
            foreach($offers[$key] as $offer){
                $provider=$offer['provider'];$cut=$cuts[$provider]??null;
                $proof=json_decode($offer['evidence'],true,32,JSON_THROW_ON_ERROR);
                $rawBarcode=(string)(($proof['barcode']??'')?:($proof['metadataBarcode']??''));
                if($cut===null||strtotime($offer['observed_at'])<max($cut,time()-1800)||empty($proof['identityVerified'])
                    ||trim($offer['sku'])===''||InventoryProductMatch::barcode($rawBarcode)!==$gtin)return [];
                if(isset($providers[$provider])&&$providers[$provider]!==$key)return [];
                $providers[$provider]=$key;
                $sizes[$key]=($sizes[$key]??0)+1;
            }
        }
        foreach($names as $name)if(!InventoryProductMatch::sameModel($names[0],$name))return [];
        if(count(array_unique(array_map(static fn($key)=>InventoryLiveSkuIdentity::normalize($cards[$key]['sku']),$keys)))!==count($keys))return [];
        $rank=static fn($key)=>[(int)(isset($protected[$key])||$cards[$key]['quantity']!==null),
            (int)!ctype_digit($cards[$key]['sku']),$sizes[$key],(int)($cards[$key]['image_url']!=='')];
        usort($keys,static fn($a,$b)=>($rank($b)<=>$rank($a))?:strcmp($a,$b));
        $target=array_shift($keys);
        if(isset($protected[$target]['blocked']))return [];
        foreach($keys as $key)if(isset($protected[$key])||$cards[$key]['quantity']!==null)return [];
        return array_fill_keys($keys,$target);
    }

    private function protectedCards(int $company,array $profile,bool $strictCodes):array
    {
        $locked=[];
        $tables=$strictCodes?[...array_diff(self::INDEPENDENT,['inventory_category_cards']),'file_center_hidden_products','marketplace_publications','inventory_balances']:self::INDEPENDENT;
        foreach($tables as $table){
            if(!IntegrationImportSchema::tableAvailable($this->db,$table,'product_key'))continue;
            foreach($this->db->all("SELECT DISTINCT product_key FROM $table WHERE company_id=?",[$company]) as $row)
                $locked[$row['product_key']][in_array($table,['inventory_removed_products','file_center_hidden_products'],true)?'blocked':'owned']=true;
        }
        foreach($this->db->all('SELECT product_key,source_product FROM inventory_links WHERE company_id=?',[$company]) as $row){
            $locked[$row['product_key']]['blocked']=true;
            $locked[$row['source_product']]['blocked']=true;
        }
        foreach($this->db->all('SELECT product_key FROM inventory_shared_stock WHERE company_id=? AND (manual_quantity IS NOT NULL OR adjustment<>0)',[$company]) as $row)
            $locked[$row['product_key']]['owned']=true;
        foreach(['inventory_commands'=>['product_key',"state='pending'"],'marketplace_listing_transfers'=>['card_key','done=0'],
            'marketplace_stock_requests'=>['product_key',"state NOT IN ('succeeded','failed')"]] as $table=>[$column,$where]){
            if(!IntegrationImportSchema::tableAvailable($this->db,$table,$column))continue;
            foreach($this->db->all("SELECT DISTINCT $column AS product_key FROM $table WHERE company_id=? AND $where",[$company]) as $row)
                $locked[$row['product_key']]['blocked']=true;
        }
        foreach(['members','orderMembers'] as $map)foreach($profile[InventoryLiveSkuIdentity::POLICY][$map]??[] as $target)
            $locked[$target]['owned']=true;
        return $locked;
    }
}

<?php
declare(strict_types=1);
namespace Omnigo;

/** Internal stock notifications reference the exact catalogue audit, never a price or raw seller payload. */
final class MarketplaceChangeNotice
{
    public const EVENT='marketplace_product_changed';

    public function __construct(private Database $db){}

    public static function withTransition(array $change,array $item,array $entry=[]):array
    {
        if(($change['status']??null)!=='changed'||!in_array('Satış durumu',$change['fields']??[],true)
            ||($item['status']??null)!=='changed'||$item['sku']!==$change['sku'])return $change;
        foreach($item['changes'] as $pair){
            if($pair['field']!=='Satış durumu')continue;
            $transition=match([$pair['before'],$pair['after']]){
                ['Kapalı','Açık'],['Stok yok','Açık']=>true,
                ['Açık','Kapalı'],['Açık','Stok yok']=>false,
                default=>null,
            };
            if($transition===null)continue;
            $change['saleTransition']=$transition;
            $quantity=$entry['changes']['quantity']??[];
            $before=$quantity['before']??null;
            $after=$quantity['after']??null;
            $state=$entry['changes']['saleState']??[];
            $restriction=$entry['saleRestriction']??null;
            $change['saleReason']=match(true){
                ($entry['operatorSent']??false)===true=>'manual',
                !$transition&&in_array($restriction,['locked','frozen','suspended','rejected','vendor_rejected'],true)=>$restriction,
                !$transition&&($state['after']??null)==='depleted'=>'depleted',
                $transition&&($state['before']??null)==='depleted'=>'resumed',
                !$transition&&is_int($before)&&$before>0&&$after===0=>'zero',
                $transition&&$before===0&&is_int($after)&&$after>0=>'positive',
                default=>'unknown',
            };
        }
        return $change;
    }

    public static function saleLabel(array $change):?string
    {
        if(($change['status']??null)!=='changed'||!in_array('Satış durumu',$change['fields']??[],true))return null;
        return match($change['saleTransition']??null){
            true=>'Ürün satışa açıldı',
            false=>'Ürün satışa kapandı',
            default=>null,
        };
    }

    public static function saleDescription(array $change):?string
    {
        $label=self::saleLabel($change);
        if(!$label)return null;
        $reason=match($change['saleReason']??null){
            'manual'=>'Omnigo üzerinden elle değiştirildi',
            'locked'=>'Pazaryerinde ilan kilitlendi',
            'frozen'=>'Pazaryerinde ilan donduruldu',
            'suspended'=>'Pazaryerinde ilan askıya alındı',
            'rejected'=>'Pazaryeri ilanı reddetti',
            'vendor_rejected'=>'Satıcı ilanı reddetti',
            'depleted'=>'Stok tükendi',
            'resumed'=>'Stok tükenmesi nedeniyle kapalı olan ilan yeniden açıldı',
            'zero'=>'Aynı güncellemede stok sıfırlandı, kapanma nedeni doğrulanamadı',
            'positive'=>'Aynı güncellemede stok geldi, açılma nedeni doğrulanamadı',
            default=>'Değişiklik nedeni doğrulanamadı',
        };
        return $label.' · '.$reason;
    }

    // Older notifications stored the field names but not the direction.
    public function restoreTransition(int $company,array $detail):array
    {
        $change=$detail['marketplaceChange']??[];
        if(($change['companyId']??null)!==$company||($change['status']??null)!=='changed'
            ||isset($change['saleReason'])||!in_array('Satış durumu',$change['fields']??[],true)
            ||empty($change['auditId'])||empty($change['provider']))return $detail;
        try{
            $provider=$change['provider'];
            $row=$this->db->one('SELECT after_value,created FROM audit WHERE id=? AND company_id=? AND action IN (?,?)',
                [$change['auditId'],$company,'catalog_observed:'.$provider,'catalog_readback:'.$provider]);
            if($row&&($item=InventoryMarketplaceChangeView::item($row,$provider,false))){
                $detail['marketplaceChange']=self::withTransition($change,$item,json_decode($row['after_value'],true,64,JSON_THROW_ON_ERROR));
            }
        }catch(\Throwable $error){
            error_log('Listing transition unavailable: '.get_class($error));
        }
        return $detail;
    }

    public static function message(array $detail):string
    {
        $change=$detail['marketplaceChange']??[];
        $fields=$change['fields']??[];
        $summary=match($change['status']??''){
            'added'=>'Yeni ilan',
            'removed'=>'İlan katalogda görünmüyor',
            'review'=>'Eşleşme incelenmeli',
            'resolved'=>'Eşleşme doğrulandı',
            default=>'Güncellendi',
        };
        if($label=self::saleDescription($change)){
            $summary=$label;
            if(($detail['audience']??null)==='admin'&&($change['saleReason']??null)==='manual'){
                $name=ActivityNotification::clean($detail['actorName']??'');
                if($name!=='')$summary.=' · İşlemi yapan: '.$name;
            }
            $fields=array_diff($fields,['Satış durumu']);
        }
        if($fields&&!in_array($change['status'],['added','removed'],true))$summary.=' · '.implode(', ',$fields);
        return ActivityNotification::clean($change['provider']??'').' · '.ActivityNotification::clean($change['sku']??'').' · '.$summary;
    }

    public function publish(int $company,int $auditId,array $entry,?string $listingKey=null,?string $previousAt=null,?string $operatorName=null):void
    {
        try{
            $provider=$entry['provider'];
            $code=array_search($provider,InventoryCatalogPage::LABELS,true);
            if($auditId<1||$code===false||!MarketplaceVisibility::visible($code)||!DirectMarketplaceTransfers::readsCatalog($code)
                ||$entry['listing']===''||str_starts_with($entry['listing'],'order-sku:'))return;
            $status=$entry['status'];
            if($status==='added'&&!$this->hasBaseline($company,$code))return;
            if($status==='changed'){
                // First enrichment is not a correction, and a temporary unknown observation is not a change.
                $entry['changes']=array_filter($entry['changes'],static function(array $pair,string $key):bool{
                    if($key==='imageCandidates')return is_array($pair['before'])&&is_array($pair['after']);
                    if(in_array($pair['before'],[null,'',[]],true)||$pair['after']===null)return false;
                    return $key!=='title'||!str_starts_with((string)$pair['before'],'Stok kodu:');
                },ARRAY_FILTER_USE_BOTH);
                if(!$entry['changes'])return;
            }
            $item=InventoryMarketplaceChangeView::item(['after_value'=>json_encode($entry,JSON_THROW_ON_ERROR),'created'=>gmdate('c')],$provider,true);
            if(!$item||$item['sku']===''||!IntegrationImportSchema::tableAvailable($this->db,'order_notifications','id'))return;
            $saleable=false;
            $key=$this->linkedCard($company,$provider,$listingKey??hash('sha256',$entry['listing']),$entry['listing'],$saleable);
            if($key===null)return;
            $change=['companyId'=>$company,'auditId'=>$auditId,'provider'=>$provider,'productKey'=>$key,
                'sku'=>$item['sku'],'title'=>$item['title'],'status'=>$status,'fields'=>array_column($item['changes'],'field')];
            $change=self::withTransition($change,$item,$entry);
            $sale=null;
            $evidence=null;
            $quantity=$entry['changes']['quantity']??null;
            if($status==='changed'&&is_int($quantity['before']??null)&&is_int($quantity['after']??null)
                &&min($quantity['before'],$quantity['after'])>=0&&$quantity['before']!==$quantity['after']){
                $change['beforeQuantity']=$quantity['before'];
                $change['afterQuantity']=$quantity['after'];
                $active=$entry['changes']['saleActive']['after']??null;
                if(is_bool($active))$change['saleActive']=$active;
                try{
                    $evidence=$this->stockEvidence($change,$entry['listing'],$listingKey,$previousAt);
                    if(!$saleable&&isset($evidence['restockKind']))$evidence=null;
                    $change['stockEvidence']=$evidence['reason']??null;
                    if($quantity['after']<$quantity['before']&&!array_diff(array_keys($entry['changes']),['quantity','saleActive'])
                        &&(!isset($active)||($active===false&&$quantity['after']===0))){
                        $sale=$this->sale($change,$previousAt,$evidence);
                    }
                }catch(\Throwable $error){
                    error_log('Stock notice evidence unavailable: '.get_class($error));
                }
            }
            $summary=['events'=>[self::EVENT],'section'=>'inventory','audience'=>'admin','productTitle'=>$item['title'],'marketplaceChange'=>$change];
            if(($change['saleReason']??null)==='manual'&&$operatorName!==null){
                $summary['actorName']=ActivityNotification::clean($operatorName);
            }
            $publish=function()use($sale,$company,$auditId,$code,$summary,$saleable,$evidence,$previousAt,$change){
                if($saleable&&isset($evidence['restockKind'])){
                    (new InventoryChangeEvents($this->db))->confirmRestock($change,$evidence['restockKind'],strtotime($previousAt),$evidence['delayedRevision']??null);
                }
                if($change['status']==='changed'&&StockNotificationScope::muted($this->db,$company)){
                    $summary['marketplaceChange']=StockNotificationScope::withoutStock($change);
                    if(!$summary['marketplaceChange']['fields'])return;
                    $sale=null;
                }
                if($sale&&$this->group($company,$summary,$sale))return;
                (new OperationalNotifications($this->db))->publish($company,'operation',$auditId,$code,$summary);
            };
            if($this->db->pdo->inTransaction())$publish();
            else $this->db->transaction($publish);
        }catch(\Throwable){
            // The seller's confirmed update must survive an unavailable notification subsystem.
            error_log('Could not record marketplace product notification for audit '.$auditId.'.');
        }
    }

    /** Only correlate events in the interval between two readings of this offer. */
    private function stockEvidence(array $change,string $remote,?string $listingKey,?string $previousAt): ?array
    {
        $since=strtotime($previousAt??'');
        $now=time();
        if(!$listingKey||!$since||$since<$now-7200||$since>$now||($since===$now&&$change['afterQuantity']<$change['beforeQuantity']))return null;
        $company=$change['companyId'];
        $card=$change['productKey'];
        $provider=$change['provider'];
        $channel=array_search($provider,MarketplaceStockJob::CHANNELS,true);
        if($channel!==false&&IntegrationImportSchema::tableAvailable($this->db,'marketplace_stock_requests','request_id')){
            $write=$this->db->one("SELECT request_id FROM marketplace_stock_requests
                WHERE company_id=? AND listing_key=? AND state='succeeded' AND product_key=? AND remote_id=?
                AND source_quantity=? AND quantity=? AND submitted_at>? AND submitted_at<=?
                AND request_id LIKE ? ORDER BY submitted_at DESC LIMIT 1",
                [$company,$listingKey,$card,$remote,$change['beforeQuantity'],$change['afterQuantity'],$since,$now,'pilot:'.$channel.':%']);
            if($write){
                if(preg_match('/^pilot:[a-z0-9]+:sync-([a-f0-9]{24})-[a-f0-9]{16}$/D',$write['request_id'],$match))
                    return ['reason'=>'sync','revision'=>$match[1]];
                return ['reason'=>'write'];
            }
        }
        if(!IntegrationImportSchema::tableAvailable($this->db,InventoryCommonStock::TABLE,'revision'))return null;
        $common=new InventoryCommonStock($this->db);
        $pending=$common->pending($company,$card);
        if(!$pending||(int)$pending['next_run']===PHP_INT_MAX||!empty($pending['transfer_id'])
            ||!$common->enabled($company))return null;
        // Unchanged intermediate reads do not invalidate an order. Require the exact outstanding revision in that case.
        $delayed=(int)$pending['observed_after']<=$since;
        if($delayed&&($change['afterQuantity']<$change['beforeQuantity']||(int)$pending['observed_after']<$now-7200))return null;
        $move=$common->movements($pending)[$provider]??null;
        if(!$move||$move['delta']!==$change['afterQuantity']-$change['beforeQuantity'])return null;
        if($move['delta']<0&&empty($move['increases']))return ['reason'=>'order','revision'=>$pending['revision']];
        if($move['delta']>0&&($move['increases']??0)===$move['delta']){
            $proof=$delayed?['delayedRevision'=>$pending['revision']]:[];
            if(($move['cancelledDelta']??0)===$move['delta'])return [...$proof,'reason'=>'cancel','restockKind'=>'online_cancel'];
            if(($move['restockRequired']??0)===$move['delta'])return [...$proof,'reason'=>'return','restockKind'=>'online_return'];
            if(($move['restockRequired']??0)+($move['cancelledDelta']??0)===$move['delta'])return [...$proof,'reason'=>'movement','restockKind'=>'online_cancel_return'];
        }
        return ['reason'=>'movement'];
    }

    /** Never fold an ambiguous movement or a manual stock edit into a sale. */
    private function sale(array $change,?string $previousAt,?array $evidence): ?array
    {
        $since=strtotime($previousAt??'');
        $now=time();
        if(!$since||$since<$now-7200||$since>=$now||!in_array($evidence['reason']??null,[null,'order','sync'],true))return null;
        $company=$change['companyId'];
        $card=$change['productKey'];
        $count=$change['beforeQuantity']-$change['afterQuantity'];
        $lines=$this->db->all('SELECT provider,line_key,ordered,consumed,cancelled,returned,placed_at
            FROM inventory_balances WHERE company_id=? AND product_key=? AND updated>=? LIMIT 3',
            [$company,$card,gmdate('Y-m-d\TH:i:s',$since)]);
        if(count($lines)!==1)return null;
        $line=$lines[0];
        $soldAt=strtotime($line['placed_at']);
        if($soldAt<=$since||$soldAt>$now||(int)$line['consumed']!==$count||(int)$line['ordered']!==$count
            ||(int)$line['cancelled']||(int)$line['returned']||!preg_match('/^[a-f0-9]{64}$/D',$line['line_key']))return null;
        $source=array_search($line['provider'],InventoryCatalogPage::LABELS,true);
        if($source===false||!MarketplaceVisibility::visible($source))return null;
        if($line['provider']!==$change['provider']&&($evidence['reason']??null)!=='sync'){
            $store=$this->db->one('SELECT name FROM companies WHERE id=?',[$company]);
            if(!$store||!CustomerPermissions::usesEntegra($this->db,$company,$store['name']))return null;
        }
        return ['productKey'=>$card,'lineKey'=>$line['line_key'],'count'=>$count,'soldAt'=>$soldAt,
            'target'=>$change['afterQuantity'],'source'=>$line['provider'],'revision'=>$evidence['revision']??null];
    }

    private function group(int $company,array $summary,array $sale): bool
    {
        $provider=array_search($sale['source'],InventoryCatalogPage::LABELS,true);
        $key=hash('sha256','sale-stock:'.$company.':'.$sale['productKey'].':'.$sale['lineKey']);
        $row=$this->db->one("SELECT id,payload FROM order_notifications WHERE company_id=? AND provider=? AND order_key=? AND event_type='operation'".$this->db->lock(),[$company,$provider,$key]);
        $change=$summary['marketplaceChange'];
        $channel=$change['provider'];
        $audit=$change['auditId'];
        if(!$row){
            if($channel!==$sale['source'])return false;
            $summary['marketplaceChange']['stockEvidence']='sale';
            $summary['auditId']=$audit;
            $summary['saleStock']=$sale+['status'=>'pending','channels'=>[],'providers'=>[$channel],'audits'=>[$audit]];
            $this->db->run("INSERT INTO order_notifications(company_id,provider,order_key,event_type,payload,created) VALUES(?,?,?,'operation',?,?)",
                [$company,$provider,$key,json_encode($summary,JSON_THROW_ON_ERROR),gmdate('c')]);
            return true;
        }
        $payload=json_decode($row['payload'],true,16,JSON_THROW_ON_ERROR);
        $prior=$payload['saleStock']??[];
        if(in_array($audit,$prior['audits']??[],true))return true;
        if(($prior['target']??null)!==$sale['target']||($prior['count']??null)!==$sale['count']
            ||($prior['soldAt']??null)!==$sale['soldAt']||in_array($channel,$prior['providers']??[],true)
            ||$prior['revision']!==$sale['revision'])return false;
        $payload['saleStock']['providers'][]=$channel;
        $payload['saleStock']['audits'][]=$audit;
        $this->db->run('UPDATE order_notifications SET payload=? WHERE company_id=? AND id=?',
            [json_encode($payload,JSON_THROW_ON_ERROR),$company,$row['id']]);
        return true;
    }

    /** A newly seen listing is new only relative to a previous scan of the same seller connection. */
    private function hasBaseline(int $company,string $code):bool
    {
        if(isset(DirectMarketplaceTransfers::LABELS[$code])){
            return MarketplaceStockJob::directCatalogRead($this->db,$company,$code,time())['lastVerifiedStart']!==null;
        }
        $row=$this->db->one('SELECT p.started_at,p.completed_at,c.updated FROM inventory_catalog_verified_passes p
            JOIN records c ON c.company_id=p.company_id AND c.kind=?
            WHERE p.company_id=? AND p.provider=? ORDER BY c.updated DESC LIMIT 1',['integration_'.$code,$company,$code]);
        $connected=strtotime($row['updated']??'');
        return $connected!==false&&$connected<(int)$row['started_at']&&(int)$row['completed_at']>=(int)$row['started_at']
            &&(int)$row['completed_at']<=time();
    }

    private function linkedCard(int $company,string $provider,string $listingKey,string $remote,bool &$saleable):?string
    {
        $primary='COALESCE('.InventoryStockCard::productKeySql($this->db,'b').','.InventoryStockCard::productKeySql($this->db,'l').')';
        $row=$this->db->one("SELECT p.product_key,l.evidence FROM inventory_listings l
            LEFT JOIN inventory_links b ON b.company_id=l.company_id AND b.provider=l.provider
                AND b.source_product=l.product_key AND b.state='active'
            JOIN inventory_products p ON p.company_id=l.company_id AND p.product_key=$primary AND TRIM(p.sku)<>''
            WHERE l.company_id=? AND l.provider=? AND l.listing_key=? AND l.remote_id=?
                AND NOT EXISTS (SELECT 1 FROM inventory_removed_products r WHERE r.company_id=p.company_id AND r.product_key=p.product_key)",
            [$company,$provider,$listingKey,$remote]);
        if(!$row||!preg_match('/^[a-f0-9]{64}$/D',$row['product_key']))return null;
        $evidence=json_decode($row['evidence'],true,64);
        $saleable=in_array($evidence['saleActive']??null,[true,1],true);
        return ($evidence['identityVerified']??null)===true&&empty($evidence['catalogRemoved'])&&empty($evidence['deleted'])?$row['product_key']:null;
    }
}

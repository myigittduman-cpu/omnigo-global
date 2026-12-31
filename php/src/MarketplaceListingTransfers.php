<?php
declare(strict_types=1);
namespace Omnigo;

/** Durable snapshot of the offers approved together from one stock card. */
final class MarketplaceListingTransfers
{
    public const TABLE='marketplace_listing_transfers';
    public function __construct(private Database $db,private ?IntegrationVault $vault=null){}

    /** Transfer timestamps are microseconds. Never expose or replay a pre-migration transfer. */
    private function visibleTransfers(int $company):string
    {
        $cutoff=FiestaParasutCards::migrationCutoff($this->db,$company);
        if($cutoff===null)return '';
        return $cutoff===0?' AND 1=0':' AND t.created>='.($cutoff*1000000);
    }

    public function latest(int $company,string $card,?string $id=null,?array $fallbackLines=null): array
    {
        if(!preg_match('/^[a-f0-9]{64}$/D',$card))throw new \InvalidArgumentException('Stok kartı geçersiz.');
        $row=null;
        if($this->installed()){
            $key=InventoryStockCard::productKeySql($this->db,'t','card_key');
            $card=InventoryStockCard::primaryKey($this->db,$company,$card);
            $row=$this->db->one("SELECT t.* FROM marketplace_listing_transfers t WHERE t.company_id=? AND $key=?".$this->visibleTransfers($company)
                .($id===null?' ORDER BY t.created DESC LIMIT 1':' AND t.request_id=?'),$id===null?[$company,$card]:[$company,$card,$id]);
        }
        if($row)return $this->result($row);
        return ['requestId'=>null,'done'=>true,'lines'=>$fallbackLines??$this->plan($company,$card)['lines']];
    }

    public function status(int $company,?string $card,?int $page,?string $group=null,int $pageSize=20): array
    {
        // A request can contain both successful and incomplete lines. Its done flag only controls the badge and retries.
        $stateFilter=match($group){
            null=>"<>'skipped'",
            'completed'=>"='succeeded'",
            'incomplete'=>"NOT IN ('skipped','succeeded')",
            default=>throw new \InvalidArgumentException('Aktarım grubu geçersiz.'),
        };
        $empty=['pending'=>0,'page'=>0,'pages'=>1,'items'=>[]];
        if(!$this->installed())return $empty;
        $where='t.company_id=?'.$this->visibleTransfers($company);
        $params=[$company];
        if($card!==null){
            if(!preg_match('/^[a-f0-9]{64}$/D',$card))throw new \InvalidArgumentException('Stok kartı geçersiz.');
            $where.=' AND '.InventoryStockCard::productKeySql($this->db,'t','card_key').'=?';
            $params[]=InventoryStockCard::primaryKey($this->db,$company,$card);
        }
        $pending=(int)$this->db->one("SELECT COUNT(*) AS total FROM marketplace_listing_transfers t
            WHERE $where AND t.done=0",$params)['total'];
        if($page===null)return ['pending'=>$pending];
        $pageSize=TablePageSize::resolve($pageSize,20);
        $cardKey=InventoryStockCard::productKeySql($this->db,'t','card_key');
        // Page individual marketplace lines so completed rows cannot precede an issue on a later page.
        if($this->db->mysql()){
            $payload="IF(JSON_VALID(t.payload),t.payload,'{}')";
            $expand="JOIN JSON_TABLE($payload,'$.lines[*]' COLUMNS(line_number FOR ORDINALITY)) AS element ON TRUE";
            $index='element.line_number-1';
            $line="JSON_EXTRACT($payload,CONCAT('$.lines[',$index,']'))";
            $state="JSON_UNQUOTE(JSON_EXTRACT($line,'$.state'))";
            $provider="JSON_UNQUOTE(JSON_EXTRACT($line,'$.provider'))";
            $visible="(JSON_CONTAINS_PATH($payload,'one',CONCAT('$.changes.',JSON_QUOTE($provider)))
                OR JSON_UNQUOTE(JSON_EXTRACT($line,'$.hasListing')) IN ('true','1')
                OR JSON_LENGTH(JSON_EXTRACT($line,'$.details'))>0)";
        }else{
            $payload="CASE WHEN json_valid(t.payload) THEN t.payload ELSE '{}' END";
            $expand="JOIN json_each($payload,'$.lines') AS element";
            $index='CAST(element.key AS INTEGER)';
            $state="json_extract(element.value,'$.state')";
            $provider="json_extract(element.value,'$.provider')";
            $visible="(json_type($payload,'$.changes.'||json_quote($provider)) IS NOT NULL
                OR json_extract(element.value,'$.hasListing')=1 OR json_array_length(element.value,'$.details')>0)";
        }
        $filtered="FROM marketplace_listing_transfers t $expand WHERE $where AND $state $stateFilter AND $visible";
        $active="'waiting','queued','sending','accepted','checking','approval_required'";
        $rank=$group==='completed'?'2':"CASE WHEN $state IN ($active) THEN 0 WHEN $state='succeeded' THEN 2 ELSE 1 END";
        $total=(int)$this->db->one("SELECT COUNT(*) AS total $filtered",$params)['total'];
        $pages=max(1,(int)ceil($total/$pageSize));
        $page=max(0,min($pages-1,$page));
        $offset=$page*$pageSize;
        $rows=$this->db->all("SELECT paged.*,p.title,p.sku FROM (
            SELECT t.company_id,$cardKey AS product_key,t.request_id,t.payload,t.created,t.done,t.quantity,t.price,$index AS line_index,$rank AS status_rank
            $filtered ORDER BY status_rank,t.created DESC,t.request_id DESC,line_index LIMIT $pageSize OFFSET $offset
        ) paged LEFT JOIN inventory_products p ON p.company_id=paged.company_id AND p.product_key=paged.product_key
        ORDER BY paged.status_rank,paged.created DESC,paged.request_id DESC,paged.line_index",$params);
        $items=[];
        foreach($rows as $row){
            try{$plan=json_decode($row['payload'],true,64,JSON_THROW_ON_ERROR);$result=$this->result($row,$plan);}
            catch(\JsonException){continue;}
            $line=$result['lines'][(int)$row['line_index']];
            $change=$result['changes'][$line['provider']]??null;
            $retryMode=$result['done']?self::retryMode($line,isset($plan['sale'])):null;
            $display=['provider'=>$line['provider'],'state'=>$line['state'],'closed'=>$line['closed']??false,
                'quantity'=>$result['changes']?($change['quantity']??null):($row['quantity']===null?null:(int)$row['quantity']),
                'priceCents'=>$result['changes']?($change['priceCents']??null):($row['price']===null?null:(int)$row['price']),
                'message'=>$line['message']??'','retryable'=>$retryMode!==null,'retryMode'=>$retryMode,
                'details'=>array_map(static fn(array $detail):array=>
                    array_intersect_key($detail,array_flip(['kind','sku','state','message'])),$line['details']??[])];
            $items[]=['requestId'=>$result['requestId'],'created'=>(int)($row['created']/1000),
                'productKey'=>$row['product_key'],'title'=>$row['title'],'sku'=>$row['sku'],'done'=>$result['done'],'lines'=>[$display]];
        }
        return compact('pending','page','pages','items');
    }

    private static function retryMode(array $line,bool $sale):?string
    {
        $state=$line['state']??'';
        if(!in_array($state,['failed','rejected','uncertain'],true))return null;
        if($sale)return $state==='uncertain'?null:'resend';
        $failed=false;
        foreach($line['details']??[] as $detail){
            if(($detail['state']??null)==='uncertain'&&($detail['kind']??null)==='stock')return 'verify';
            if(in_array($detail['state']??null,['failed','rejected'],true)&&in_array($detail['kind']??null,['stock','price'],true))$failed=true;
        }
        return $failed&&$state!=='uncertain'?'resend':null;
    }

    public function retry(int $company,array $input,array $user):array
    {
        MarketplaceStockPolicy::requireOperator($this->db,$company,$user);
        $previousId=$input['previousId']??null;$provider=$input['provider']??null;$id=$input['requestId']??null;
        $verifyOnly=($input['verifyOnly']??false)===true;
        if(($input['confirmed']??false)!==true||!is_string($provider)||!is_string($previousId)||!is_string($id)
            ||!preg_match('/^[a-zA-Z0-9-]{16,40}$/D',$id)||!preg_match('/^[a-zA-Z0-9-]{16,40}$/D',$previousId))
            throw new \InvalidArgumentException('Tekrar gönderim onayı veya işlem numarası geçersiz.');
        if(!$this->installed()||!MarketplaceStockJob::allowed($this->db,MarketplaceStockPilot::load(),$company))
            throw new \DomainException('Bu mağazada pazaryeri gönderimi etkin değil.');
        $row=$this->db->one('SELECT t.* FROM marketplace_listing_transfers t WHERE t.company_id=? AND t.request_id=?'.$this->visibleTransfers($company),[$company,$previousId]);
        if(!$row)throw new \OutOfBoundsException('Tamamlanmış aktarım bulunamadı.');
        $prior=json_decode($row['payload'],true,64,JSON_THROW_ON_ERROR);
        $readback=$prior['readbackRetry']??[];
        if($readback===['id'=>$id,'actor'=>(int)$user['id'],'provider'=>$provider])return [...$this->result($row),'readback'=>true];
        if(!(bool)$row['done'])throw new \DomainException('Aktarım hâlâ işlemde. Güncel durumu kontrol edin.');
        $line=array_column($prior['lines'],null,'provider')[$provider]??[];
        $mode=self::retryMode($line,isset($prior['sale']));
        if($mode===null||($verifyOnly&&$mode!=='verify'))throw new \DomainException('Bu kayıt seçilen yeniden deneme işlemine uygun değil.');
        $card=InventoryStockCard::primaryKey($this->db,$company,$row['card_key']);
        if(isset($prior['sale'])){
            $sale=$prior['sale'];
            return (new MarketplaceListingSale($this->db,MarketplaceStockPilot::load(),$this->vault))->enqueue($company,$card,
                ['confirmed'=>true,'requestId'=>$id,'active'=>$sale['active'],'listingKey'=>MarketplaceListingSale::offerKey($sale['provider'],$sale['key']),'retryOf'=>$previousId],$user);
        }
        return TransactionRetry::run($this->db,function()use($company,$card,$id,$provider,$previousId,$user,$verifyOnly){
            $this->db->one('SELECT id FROM companies WHERE id=?'.$this->db->lock(),[$company]);
            (new InventoryVisibility($this->db))->requireVisible($company,$card);
            $row=$this->db->one('SELECT t.* FROM marketplace_listing_transfers t WHERE t.company_id=? AND t.request_id=?'.$this->visibleTransfers($company).$this->db->lock(),[$company,$previousId]);
            if(!$row)throw new \OutOfBoundsException('Aktarım kaydı bulunamadı.');
            $prior=json_decode($row['payload'],true,64,JSON_THROW_ON_ERROR);
            if(($prior['readbackRetry']??[])===['id'=>$id,'actor'=>(int)$user['id'],'provider'=>$provider])
                return [...$this->result($row),'readback'=>true];
            $line=array_column($prior['lines'],null,'provider')[$provider]??[];
            $mode=self::retryMode($line,false);
            if(!(bool)$row['done']||$mode===null||($verifyOnly&&$mode!=='verify'))
                throw new \DomainException('Aktarımın durumu değişti. Güncel sonucu kontrol edin.');
            $existing=$this->db->one('SELECT * FROM marketplace_listing_transfers WHERE company_id=? AND request_id=?',[$company,$id]);
            if($existing){
                $marker=json_decode($existing['payload'],true,64,JSON_THROW_ON_ERROR)['retryOf']??null;
                if($marker!==$previousId||$existing['card_key']!==$card||(int)$existing['actor_id']!==(int)$user['id'])
                    throw new \DomainException('İşlem kimliği farklı bir gönderimde kullanılmış.');
                return $this->result($existing);
            }
            $key=InventoryStockCard::productKeySql($this->db,'t','card_key');
            $newer=$this->db->all("SELECT t.done,t.payload FROM marketplace_listing_transfers t
                WHERE t.company_id=? AND $key=? AND (t.created>? OR (t.created=? AND t.request_id>?))",
                [$company,$card,$row['created'],$row['created'],$previousId]);
            foreach($newer as $entry){
                $plan=json_decode($entry['payload'],true,64,JSON_THROW_ON_ERROR);
                if(!$entry['done']||isset($plan['targets'][$provider])||($plan['sale']['provider']??null)===array_search($provider,MarketplaceStockJob::CHANNELS,true))
                    throw new \DomainException('Bu ürün için daha yeni bir aktarım var. Son işlem üzerinden devam edin.');
            }
            $readback=$this->retryUncertainStock($company,$row,$prior,$provider,$id,(int)$user['id']);
            if($readback!==null)return $readback;
            if($verifyOnly)throw new \DomainException('Doğrulanacak mevcut stok talebi bulunamadı.');
            $errors=[];
            foreach($line['details']??[] as $detail){
                if(in_array($detail['state']??null,['failed','rejected'],true)&&in_array($detail['kind']??null,['stock','price'],true))
                    $errors[$detail['sku']][$detail['kind']]=true;
            }
            if(array_column($errors,'stock'))FiestaParasutCards::requireLegacyWrites($this->db,$company);
            $targets=[];$kinds=[];$current=array_column($this->plan($company,$card)['targets'][$provider]??[],null,'key');
            foreach($prior['targets'][$provider]??[] as $target){
                $failed=$errors[$target['sku']]??[];
                if(!$failed)continue;
                $same=$current[$target['key']]??null;
                if(!$same||$same['sku']!==$target['sku']||$same['remoteId']!==$target['remoteId'])
                    throw new \DomainException('Satışa açık ilan güncel katalogda aynı stok kodu ve ilan kimliğiyle doğrulanamadı.');
                if(!isset($target['connectionVersion']))
                    throw new \DomainException('İlk onayda bağlantı sürümü kaydedilmemiş. İşlemi güncel stok kartından yeniden başlatın.');
                if($same['connectionVersion']!==$target['connectionVersion'])
                    throw new \DomainException('Pazaryeri bağlantısı ilk onaydan sonra değişti. İşlemi güncel stok kartından yeniden başlatın.');
                if(isset($failed['price'])&&($same['priceCents']??null)!==($target['priceCents']??null))
                    throw new \DomainException('Pazaryerindeki fiyat değişti. Güncel ilanı kontrol edin.');
                if(isset($failed['stock'])&&$same['quantity']!==$target['quantity'])
                    throw new \DomainException('Pazaryerindeki stok değişti. Güncel ilanı kontrol edin.');
                $targets[]=[...$same,'retryKinds'=>array_keys($failed)];
                $kinds+=$failed;
            }
            if(!$targets)throw new \DomainException('Yeniden gönderilecek doğrulanmış başarısız işlem bulunamadı.');
            $values=$prior['changes'][$provider]??['quantity'=>$row['quantity'],'priceCents'=>$row['price']];
            $changes=[$provider=>['quantity'=>isset($kinds['stock'])?(int)$values['quantity']:null,'priceCents'=>isset($kinds['price'])?(int)$values['priceCents']:null]];
            $stockToken=$prior['stockToken']??null;
            if(!is_string($stockToken)||!str_starts_with($stockToken,'sync-'))$this->requireManualFields($company,$card,$changes);
            $commonStock=new InventoryCommonStock($this->db);
            if($changes[$provider]['quantity']!==null&&$commonStock->enabled($company)){
                $movement=$commonStock->pending($company,$card,true);
                if(!is_string($stockToken)||!preg_match('/^(edit|sync)-([a-f0-9]{24})$/D',$stockToken,$mode)
                    ||$commonStock->revision($movement)!==$mode[2]||($mode[1]==='sync'&&(!$movement
                    ||$movement['provider']===$provider||$commonStock->sourceQuantity($company,$movement)!==$changes[$provider]['quantity'])))
                    throw new \DomainException('Ortak stok değişti. Güncel adedi Fiyat / Stok ekranından gönderin.');
            }
            $plan=['retryOf'=>$previousId,'changes'=>$changes,'targets'=>[$provider=>$targets],'stockToken'=>$stockToken,
                'lines'=>[['provider'=>$provider,'state'=>'waiting','hasListing'=>true,'details'=>[]]]];
            $json=json_encode($plan,JSON_THROW_ON_ERROR);
            $this->db->run('INSERT INTO marketplace_listing_transfers(company_id,request_id,card_key,actor_id,payload,done,due,created)
                VALUES(?,?,?,?,?,0,0,?)',[$company,$id,$card,$user['id'],$json,(int)(microtime(true)*1000000)]);
            return $this->result(['request_id'=>$id,'done'=>0,'payload'=>$json]);
        });
    }

    private function retryUncertainStock(int $company,array $row,array $plan,string $provider,string $id,int $actor):?array
    {
        $channel=array_search($provider,MarketplaceStockJob::CHANNELS,true);
        if($channel===false)return null;
        $active=false;
        foreach($plan['lines'] as &$line){
            if($line['provider']!==$provider||empty($line['details']))continue;
            foreach($line['details'] as &$detail){
                if(($detail['kind']??null)!=='stock'||($detail['state']??null)!=='uncertain')continue;
                $matches=array_values(array_filter($plan['targets'][$provider]??[],static fn($target)=>$target['sku']===$detail['sku']));
                if(count($matches)!==1)throw new \DomainException('Sonucu belirsiz stok talebi tek bir ilanla eşleşmedi.');
                $target=$matches[0];
                $request='pilot:'.$channel.':'.MarketplaceStockJob::transferRequestId($row['request_id'],'stock',$channel,$target['key'],$plan['stockToken']??null);
                $job=$this->db->one('SELECT * FROM marketplace_stock_requests WHERE company_id=? AND request_id=?'.$this->db->lock(),[$company,$request]);
                $destination=isset($target['identityToken'])?$target['catalogSku']:$target['remoteId'];
                if(!$job||$job['sku']!==$target['sku']||$job['remote_id']!==$destination||$job['listing_key']!==$target['key']||
                    (int)$job['connection_version']!==MarketplaceStockJob::connectionVersion($this->db,$company,$channel))
                    throw new \DomainException('Eski stok talebinin ilanı veya bağlantısı değişti. Güncel stok kartını kontrol edin.');
                if($this->db->one("SELECT 1 FROM marketplace_stock_requests WHERE company_id=? AND request_id LIKE ?
                    AND listing_key=? AND request_id<>? AND created>=? LIMIT 1",[$company,'pilot:'.$channel.':%',$target['key'],$request,$job['created']]))
                    throw new \DomainException('Bu ilan için daha yeni bir stok talebi var. Son aktarımı kontrol edin.');
                $state=$job['state'];
                if($state==='uncertain'){
                    if((int)$job['lease_until']>time())throw new \DomainException('Pazaryeri sonucu okunuyor. Biraz sonra tekrar kontrol edin.');
                    $state=$job['receipt_id']?'accepted':'sending';
                    $this->db->run('UPDATE marketplace_stock_requests SET state=?,next_run=0,attempts=0,error=NULL,updated=? WHERE company_id=? AND request_id=?',
                        [$state,gmdate('c'),$company,$request]);
                }
                $detail['state']=$state;
                $detail['message']='Pazaryerindeki güncel stok yeniden doğrulanıyor.';
                $active=true;
            }
            unset($detail);
            if($active)$line['state']='sending';
        }
        unset($line);
        if(!$active)return null;
        $plan['readbackRetry']=['id'=>$id,'actor'=>$actor,'provider'=>$provider];
        $payload=json_encode($plan,JSON_THROW_ON_ERROR);
        $this->db->run('UPDATE marketplace_listing_transfers SET payload=?,done=0,due=0 WHERE company_id=? AND request_id=?',
            [$payload,$company,$row['request_id']]);
        return [...$this->result([...$row,'payload'=>$payload,'done'=>0]),'readback'=>true];
    }

    /** Only explicit flags on the current card's saved draft affect new manual approvals. */
    public function manualBlocks(int $company,string $card):array
    {
        if((new UpcomingPayoutStore($this->db))->fiesta()!==$company||
            !IntegrationImportSchema::tableAvailable($this->db,InventoryProductContent::TABLE,'payload'))return [];
        $key=InventoryStockCard::primaryKey($this->db,$company,$card);
        $row=$this->db->one('SELECT payload FROM '.InventoryProductContent::TABLE.' WHERE company_id=? AND product_key=?',[$company,$key]);
        if(!$row)return [];
        try{$content=json_decode($row['payload'],true,32,JSON_THROW_ON_ERROR);}
        catch(\JsonException){throw new \DomainException('Ürünün kayıtlı gönderim tercihleri okunamadı. İlan taslağını kontrol edin.');}
        $blocks=[];
        foreach(ListingDraftFields::schema(fiesta:true) as $provider=>$schema){
            $label=MarketplaceStockJob::CHANNELS[$provider]??null;
            $draft=$content['listingDrafts'][$provider]??null;
            if(!$label||!is_array($draft)||($draft['provider']??$provider)!==$provider)continue;
            foreach(['stockOnly'=>'priceCents','priceOnly'=>'quantity'] as $option=>$field){
                if(isset($schema[$option])&&($draft['sellerFields'][$option]??false)===true)$blocks[$label][$field]=true;
            }
        }
        return $blocks;
    }

    private function requireManualFields(int $company,string $card,array $changes):void
    {
        foreach($this->manualBlocks($company,$card) as $provider=>$blocked){
            if(array_intersect_key(array_filter($changes[$provider]??[],'is_int'),$blocked))
                throw new \DomainException($provider.' için manuel gönderim kısıtlı. Yeni Pazaryeri İlanı bölümünde bu kartın pazaryerine özel taslak tercihlerini kontrol edin.');
        }
    }

    public function editor(int $company,string $card,bool $manual=false,bool $automaticStock=false): array
    {
        if(!preg_match('/^[a-f0-9]{64}$/D',$card))throw new \InvalidArgumentException('Stok kartı geçersiz.');
        (new InventoryVisibility($this->db))->requireVisible($company,$card);
        $product=(new InventoryStock($this->db))->product($company,$card);
        $plan=$this->plan($company,$card,$automaticStock);
        $snapshots=(new InventorySourceStock($this->db))->forKeys($company,[$card],true,includeCataloguePresence:true)[$card]??[];
        $mode=(new InventorySettings($this->db))->preferences($company)['mode'];
        $shared=$mode==='horoz'?(new InventorySharedStock($this->db))->forKeys($company,[$card])[$card]??[]:[];
        $quantity=$product['quantity']===null?null:(int)$product['quantity'];
        $totals=InventoryTotals::calculate($mode,$quantity,$snapshots,$shared);
        $snapshotsByProvider=[];
        foreach($snapshots as $offer)$snapshotsByProvider[$offer['provider']][]=$offer;
        $blocks=$manual?$this->manualBlocks($company,$card):[];
        $lines=[];
        foreach($plan['lines'] as $line){
            if(isset($blocks[$line['provider']]))$line['manualBlocks']=$blocks[$line['provider']];
            $offers=array_values(array_filter($snapshotsByProvider[$line['provider']]??[],
                static fn(array $offer):bool=>($offer['catalogPresent']??true)!==false));
            // Keep the approved offer family distinct from closed or obsolete records.
            $active=array_values(array_filter($offers,static fn(array $offer):bool=>$offer['saleActive']===true&&$offer['health']==='current'));
            $targets=$plan['targets'][$line['provider']]??[];
            $shown=$active?:$offers;
            $lines[]=[...$line,'listingPresence'=>$line['hasListing']||$offers?'present':$line['listingPresence'],
                'quantity'=>$targets?self::common($targets,'quantity'):self::common($shown,'quantity'),
                'priceCents'=>$targets?self::common($targets,'priceCents'):self::common($shown,'offerPriceCents'),
                'closed'=>$offers&&count(array_filter($offers,static fn(array $offer):bool=>$offer['saleActive']===false))===count($offers)];
        }
        $purchase=(new InventoryPurchasePrices($this->db))->forKeys($company,[$card])[$card]??[];
        return ['broadcastListings'=>InventoryWorkflow::enabled($this->db,$company),
            'commonStockOnly'=>(new InventoryCommonStock($this->db))->enabled($company),
            'product'=>['key'=>$card,'title'=>$product['title'],'sku'=>$product['sku'],...$purchase],
            'stock'=>['version'=>(int)$product['version'],'quantity'=>$totals['quantity']??($mode==='horoz'?null:$quantity),
                'sourceVersion'=>$totals['sourceVersion']??null,'storeQuantity'=>$totals['storeQuantity'],
                'marketplaceStockDifferent'=>$totals['marketplaceStockDifferent']??false],
            'lines'=>$lines,'latest'=>$this->latest($company,$card,fallbackLines:$plan['lines']),
            'pending'=>$this->installed()?array_map(fn(array $row)=>$this->result($row),$this->pending($company,$card,true)):[]];
    }

    private function pending(int $company,string $card,bool $visibleOnly=false):array
    {
        // The editor omits archived rows. Dispatch still accounts for every unresolved request.
        $visible=$visibleOnly?$this->visibleTransfers($company):'';
        return $this->db->all("SELECT request_id,done,payload,created FROM marketplace_listing_transfers t
            WHERE company_id=? AND card_key=? AND done=0 $visible ORDER BY created,request_id",[$company,$card]);
    }

    private static function chainStock(array &$plan,array $pending):void
    {
        $sources=[];
        foreach($pending as $row){
            $prior=json_decode($row['payload'],true,64,JSON_THROW_ON_ERROR);
            foreach(($prior['targets']??[]) as $provider=>$targets){
                $quantity=$prior['changes'][$provider]['quantity']??null;
                if($quantity===null)continue;
                foreach($targets as $target){
                    $sources[$provider][$target['key']]=[$row['request_id'],$quantity,$prior['stockToken']??null];
                }
            }
        }
        foreach($plan['targets'] as $provider=>&$targets){
            if(!isset($plan['changes'][$provider]['quantity']))continue;
            foreach($targets as &$target){
                $previous=$sources[$provider][$target['key']]??null;
                if($previous)[$target['afterStock'],$target['quantity'],$target['afterStockToken']]=$previous;
            }
            unset($target);
        }
        unset($targets);
    }

    private static function common(array $offers,string $field): ?int
    {
        if(!$offers)return null;
        $first=$offers[0][$field];
        foreach($offers as $offer)if($offer[$field]!==$first)return null;
        return $first;
    }

    private static function channelChanges(mixed $raw): array
    {
        if(!is_array($raw)||!array_is_list($raw)||!$raw||count($raw)>count(MarketplaceStockJob::CHANNELS))
            throw new \InvalidArgumentException('Pazaryeri değişikliklerini kontrol edin.');
        $changes=[];
        foreach($raw as $entry){
            if($entry instanceof \stdClass)$entry=get_object_vars($entry);
            if(!is_array($entry))throw new \InvalidArgumentException('Pazaryeri değişikliği geçersiz.');
            $provider=$entry['provider']??null;
            $quantity=$entry['quantity']??null;$price=$entry['priceCents']??null;
            if(!is_string($provider)||!in_array($provider,MarketplaceStockJob::CHANNELS,true)||isset($changes[$provider])
                ||($quantity===null&&$price===null)||($quantity!==null&&(!is_int($quantity)||$quantity<0||$quantity>100000000))
                ||($price!==null&&(!is_int($price)||$price<1||$price>999999999999))){
                throw new \InvalidArgumentException('Her pazaryeri için geçerli stok ve satış fiyatı girin.');
            }
            $changes[$provider]=['quantity'=>$quantity,'priceCents'=>$price];
        }
        ksort($changes,SORT_STRING);
        return $changes;
    }

    private const PAZARAMA_ZERO=['Pazarama'=>['quantity'=>0,'priceCents'=>null]];

    /** Only an outstanding barcode-specific approval may authorize its own child stock job. */
    public function approvedPazaramaZero(int $company,string $card,string $listing,int $operator,string $request,int $quantity):bool
    {
        if($quantity!==0||!preg_match('/^pilot:pazarama:edit-[a-f0-9]{24}-[a-f0-9]{16}$/D',$request)||!$this->installed())return false;
        $pending=$this->db->all('SELECT request_id,payload FROM marketplace_listing_transfers
            WHERE company_id=? AND card_key=? AND actor_id=? AND done=0 LIMIT 2',[$company,$card,$operator]);
        if(count($pending)!==1)return false;
        $plan=json_decode($pending[0]['payload'],true,64,JSON_THROW_ON_ERROR);
        $targets=$plan['targets']['Pazarama']??[];
        if(($plan['pazaramaZeroKey']??null)!==$listing||($plan['changes']??null)!==self::PAZARAMA_ZERO
            ||count($targets)!==1||$targets[0]['key']!==$listing||$targets[0]['productKey']!==$card
            ||!is_string($plan['stockToken']??null))return false;
        return $request==='pilot:pazarama:'.MarketplaceStockJob::transferRequestId(
            $pending[0]['request_id'],'stock','pazarama',$listing,$plan['stockToken']);
    }

    public function submit(int $company,array $input,array $actor,?array $sharedStock=null,?string $commonRevision=null,bool $commonEdit=false,?string $openingKey=null,?string $pazaramaZeroKey=null): array
    {
        $card=$input['cardKey']??'';$id=$input['requestId']??'';
        $quantity=$input['quantity']??null;$price=$input['priceCents']??null;
        $changes=array_key_exists('changes',$input)?self::channelChanges($input['changes']):null;
        if($changes!==null&&($quantity!==null||$price!==null))throw new \InvalidArgumentException('Gönderim değerlerini tek biçimde belirtin.');
        if(!is_string($card)||!preg_match('/^[a-f0-9]{64}$/D',$card)||!is_string($id)||!preg_match('/^[a-zA-Z0-9-]{16,40}$/D',$id)
            ||($changes===null&&$quantity===null&&$price===null)||($quantity!==null&&(!is_int($quantity)||$quantity<0||$quantity>100000000))
            ||($price!==null&&(!is_int($price)||$price<1||$price>999999999999))||($input['confirmed']??false)!==true){
            throw new \InvalidArgumentException('Stok kartını, güncellenecek değerleri ve gönderim onayını kontrol edin.');
        }
        if(($input['broadcastListings']??false)===true){
            if($changes===null||isset($changes['Shopify'])||!InventoryWorkflow::enabled($this->db,$company))
                throw new \InvalidArgumentException('Toplu gönderim mağazasını ve kanallarını kontrol edin.');
            foreach(['quantity','priceCents'] as $field){
                $values=array_filter(array_column($changes,$field),static fn(?int $v):bool=>$v!==null);
                if(count(array_unique($values))>1)throw new \InvalidArgumentException('Toplu gönderimde tek stok ve tek satış fiyatı kullanın.');
            }
        }
        if(!$this->installed())self::install($this->db);
        return TransactionRetry::run($this->db,function()use($company,$card,$id,$quantity,$price,$changes,$actor,$sharedStock,$commonRevision,$commonEdit,$openingKey,$pazaramaZeroKey){
            $this->db->one('SELECT id FROM companies WHERE id=?'.$this->db->lock(),[$company]);
            MarketplaceStockPolicy::requireOperator($this->db,$company,$actor);
            if(!MarketplaceStockJob::allowed($this->db,MarketplaceStockPilot::load(),$company))throw new \DomainException('Bu mağazada pazaryeri stok yönetimi kapalı.');
            $common=new InventoryCommonStock($this->db);
            // A reviewed barcode is passed by the internal caller, never read from an HTTP payload.
            if($pazaramaZeroKey!==null&&(!$commonEdit||!$common->enabled($company)||$changes!==self::PAZARAMA_ZERO
                ||$sharedStock!==null||$commonRevision!==null||$openingKey!==null||!preg_match('/^[a-f0-9]{64}$/D',$pazaramaZeroKey)))
                throw new \DomainException('Pazarama stok sıfırlama kapsamı geçersiz.');
            $stockChange=$quantity!==null||array_filter($changes??[],static fn(array $change):bool=>$change['quantity']!==null);
            if($stockChange)FiestaParasutCards::requireLegacyWrites($this->db,$company);
            $stock=null;
            if($stockChange&&$common->enabled($company)){
                if($commonRevision===null&&!$commonEdit)throw new \DomainException(InventoryCommonStock::COMMON_EDITOR);
                $stock=$common->pending($company,$card,true);
                $values=array_unique(array_column($changes??[],'quantity'));
                $wanted=$stock?$common->sourceQuantity($company,$stock):null;
                if(!$commonEdit&&($wanted===null||$stock['revision']!==$commonRevision||array_values($values)!==[$wanted]))throw new \DomainException('Kaynak pazaryeri stoğu yeniden doğrulanacak.');
            }
            $old=$this->db->one('SELECT * FROM marketplace_listing_transfers WHERE company_id=? AND request_id=?',[$company,$id]);
            if($old){
                $prior=json_decode($old['payload'],true,64,JSON_THROW_ON_ERROR);
                $same=$old['card_key']===$card&&(int)$old['actor_id']===(int)$actor['id']
                    &&($old['quantity']===null?null:(int)$old['quantity'])===$quantity
                    &&($old['price']===null?null:(int)$old['price'])===$price
                    &&($prior['pazaramaZeroKey']??null)===$pazaramaZeroKey&&($prior['changes']??null)===$changes;
                if(!$same)throw new \DomainException('İşlem kimliği farklı bir gönderimde kullanılmış.');
                return $this->result($old);
            }
            $pending=$this->pending($company,$card);
            if($pending&&($changes===null||$sharedStock!==null||$openingKey!==null)){
                throw new \DomainException('Bu stok kartının önceki aktarımı devam ediyor. Sonucu düzenleme penceresinden izleyebilirsiniz.');
            }
            $plan=$this->plan($company,$card,$commonRevision!==null,$pazaramaZeroKey!==null);
            if($pazaramaZeroKey!==null){
                $offers=$plan['targets']['Pazarama']??[];
                if($pending||count($offers)!==1||$offers[0]['key']!==$pazaramaZeroKey||$offers[0]['requestId']!==null
                    ||$offers[0]['quantity']<=0||$offers[0]['productKey']!==$card)
                    throw new \DomainException('Pazarama barkodu tek bir güncel ilanla doğrulanamadı.');
                $plan['pazaramaZeroKey']=$pazaramaZeroKey;
            }
            if($openingKey!==null){
                (new InventoryListingOpening($this->db))->verify($company,$card,$openingKey,$id,$changes??[],$plan,$stock);
            }
            if($commonEdit&&$openingKey===null)$common->forgetReference($company,$card);
            if($commonEdit)$plan['stockToken']='edit-'.$common->revision($stock);
            elseif($commonRevision!==null)$plan['stockToken']='sync-'.$commonRevision;
            if($changes!==null){
                (new InventoryVisibility($this->db))->requireVisible($company,$card);
                (new InventoryStock($this->db))->product($company,$card);
                $plan['changes']=$changes;
                $plan['targets']=array_intersect_key($plan['targets'],$changes);
                if($pending)self::chainStock($plan,$pending);
                foreach($plan['lines'] as &$line)if(!isset($changes[$line['provider']]))$line['state']='skipped';
                unset($line);
            }
            if($sharedStock!==null)$plan=(new ProductStockRebase($this->db))->prepare($company,$card,$plan,$sharedStock);
            // Pazarama is manual and must be explicitly selected in the per-channel form.
            if($changes===null&&isset($plan['targets']['Pazarama'])){
                unset($plan['targets']['Pazarama']);
                foreach($plan['lines'] as &$line)if($line['provider']==='Pazarama')$line['state']='skipped';
                unset($line);
            }
            // The common-stock revision is supplied internally, never accepted from the HTTP request.
            if($commonRevision===null&&$plan['targets']){
                $manual=$changes===null?array_fill_keys(array_keys($plan['targets']),['quantity'=>$quantity,'priceCents'=>$price])
                    :array_intersect_key($changes,$plan['targets']);
                $this->requireManualFields($company,$card,$manual);
            }
            if(array_sum(array_map('count',$plan['targets']))>100)throw new \DomainException('Bu kartta tek seferde gönderilebilecek ilan sınırı aşıldı.');
            $done=(int)!$plan['targets'];
            $row=['request_id'=>$id,'done'=>$done,'payload'=>json_encode($plan,JSON_THROW_ON_ERROR)];
            $this->db->run('INSERT INTO marketplace_listing_transfers(company_id,request_id,card_key,actor_id,quantity,price,payload,done,due,created)
                VALUES(?,?,?,?,?,?,?,?,0,?)',[$company,$id,$card,$actor['id'],$quantity,$price,$row['payload'],$done,(int)(microtime(true)*1000000)]);
            if($commonRevision!==null)$this->db->run('UPDATE '.InventoryCommonStock::TABLE.' SET transfer_id=? WHERE company_id=? AND product_key=? AND revision=?',
                [$id,$company,$card,$commonRevision]);
            if($commonEdit&&$stock&&$openingKey===null)$this->db->run('UPDATE '.InventoryCommonStock::TABLE.' SET next_run=?,transfer_id=NULL WHERE company_id=? AND product_key=? AND revision=?',
                [PHP_INT_MAX,$company,$card,$stock['revision']]);
            return $this->result($row);
        });
    }

    public function installed(): bool
    {
        return IntegrationImportSchema::tableAvailable($this->db,self::TABLE,'done');
    }

    public static function install(Database $db): void
    {
        $suffix=$db->mysql()?', INDEX transfer_due(done,due), INDEX transfer_card(company_id,card_key,created)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4':')';
        $text=$db->mysql()?'LONGTEXT':'TEXT';
        $db->run('CREATE TABLE IF NOT EXISTS marketplace_listing_transfers(
            company_id INT NOT NULL,request_id VARCHAR(40) NOT NULL,card_key VARCHAR(64) NOT NULL,
            actor_id INT NOT NULL,quantity INT,price BIGINT,payload '.$text.' NOT NULL,done INT NOT NULL,
            due BIGINT NOT NULL,created BIGINT NOT NULL,PRIMARY KEY(company_id,request_id)'.$suffix);
    }

    public static function restoredRow(array $row): array
    {
        if((int)$row['done']===1)return $row;
        $plan=json_decode($row['payload'],true,64,JSON_THROW_ON_ERROR);
        foreach($plan['lines'] as &$line){
            if(!in_array($line['state'],['waiting','sending'],true))continue;
            $line['state']='uncertain';
            $line['message']='Yedekten gelen bekleyen aktarım durduruldu. Pazaryerinden son durumu kontrol edin.';
        }
        unset($line);
        return [...$row,'payload'=>json_encode($plan,JSON_THROW_ON_ERROR),'done'=>1,'due'=>0];
    }

    private function plan(int $company,string $card,bool $automaticStock=false,bool $confirmedPazaramaZero=false): array
    {
        $listings=new ActiveMarketplaceListings($this->db,$automaticStock,$confirmedPazaramaZero);
        $providers=$listings->cardProviders($company,$card);
        $targets=[];
        foreach($listings->writableCardTargets($company,$card) as $target){
            $channel=array_search($target['provider'],MarketplaceStockJob::CHANNELS,true);
            $version=MarketplaceStockJob::connectionVersion($this->db,$company,$channel);
            if($version!==null)$targets[$target['provider']][]=[...$target,'connectionVersion'=>$version];
        }
        $unavailable=array_column((new MarketplaceListingCoverage($this->db,$this->vault))->unavailable($company,$card,[]),null,'provider');
        $targets=array_intersect_key($targets,$unavailable);
        $lines=[];
        $channels=CustomerMarketplaces::PROVIDERS;
        foreach(MarketplaceStockJob::DIRECT_WRITES as $provider=>$label){
            if(isset($unavailable[$label]))$channels[$provider]=$label;
        }
        foreach($channels as $label){
            $state=$unavailable[$label]['state']??'unconnected';
            if($state!=='approval_required'&&in_array($label,$providers,true))$state='ineligible';
            if(isset($targets[$label]))$state='waiting';
            $lines[]=['provider'=>$label,'state'=>$state,'details'=>[],'hasListing'=>in_array($label,$providers,true)||isset($targets[$label]),
                'listingPresence'=>$unavailable[$label]['listingPresence']??'unverified','closed'=>$unavailable[$label]['closed']??false];
        }
        return compact('lines','targets');
    }

    private function result(array $row,?array $plan=null): array
    {
        $plan??=json_decode($row['payload'],true,64,JSON_THROW_ON_ERROR);
        return ['requestId'=>$row['request_id'],'done'=>(bool)$row['done'],
            'changes'=>$plan['changes']??[],'lines'=>$plan['lines']];
    }
}

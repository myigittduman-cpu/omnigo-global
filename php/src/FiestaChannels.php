<?php
declare(strict_types=1);
namespace Omnigo;

/** Fiesta-only change feed. Never imports marketplace stock or creates a product. */
final class FiestaChannels
{
    private const SCOPE='fiesta:parasut:channel-changes:v1';
    private const PENDING=['ready','sending','accepted','uncertain'];

    private static function cipher():DeliveryCipher
    {
        return new DeliveryCipher(dirname(__DIR__).'/storage/backup.key');
    }

    private static function state(Database $db,bool $lock=false):?array
    {
        $row=$db->one('SELECT preference_value,version FROM application_preferences WHERE preference_key=?'.($lock?$db->lock():''),
            [hash('sha256',self::SCOPE)]);
        if(!$row)return null;
        $state=self::cipher()->open(4,self::SCOPE,$row['preference_value']);
        if(($state['version']??null)!==(int)$row['version']||empty($state['start'])||empty($state['warehouse']))
            throw new CommerceFailure('Kanal kaydı doğrulanamadı.');
        return $state;
    }

    private static function persist(Database $db,array &$state):void
    {
        $old=$state['version']++;
        $value=self::cipher()->seal(4,self::SCOPE,$state);
        $id=hash('sha256',self::SCOPE);
        if(!$old)$db->run('INSERT INTO application_preferences(preference_key,preference_value,version,updated) VALUES(?,?,1,?)',[$id,$value,time()]);
        elseif($db->run('UPDATE application_preferences SET preference_value=?,version=version+1,updated=? WHERE preference_key=? AND version=?',
            [$value,time(),$id,$old])->rowCount()!==1)throw new CommerceFailure('Kanal bilgisi değişti.');
    }

    private static function enabled(Database $db,array $snap):bool
    {
        return !empty($snap['multi'])&&FiestaParasutInventory::current($snap,time())&&FiestaParasutCards::trial(4)
            &&FiestaPaytrPayouts::matches($db,4)&&(new MarketplaceStockPolicy($db))->enabled(4)
            &&MarketplaceStockJob::allowed($db,MarketplaceStockPilot::load(),4);
    }

    public static function general(array $card):?int
    {
        $m=$card['master']??[];
        if(!in_array($m['saleUnit']??null,['TRL','TRY'],true)||!is_numeric($m['sale']??null))return null;
        $amount=(int)round((float)$m['sale']*100);
        return $amount>0&&$amount<=999999999?$amount:null;
    }

    /** All imports preceding activation are a baseline, never a batch price instruction. */
    public static function activate(Database $db,array $snap):void
    {
        if(PHP_SAPI!=='cli'||!self::enabled($db,$snap)||!$db->pdo->inTransaction())throw new CommerceFailure('Kanal başlangıcı doğrulanamadı.');
        if(self::state($db,true)!==null)throw new CommerceFailure('Kanal başlangıcı zaten kayıtlı.');
        $state=['version'=>0,'start'=>time(),'warehouse'=>$snap['warehouse'],'seen'=>[],'pending'=>[],'offers'=>[]];
        foreach($snap['rows'] as $key=>$card)$state['seen'][$key]=self::baseline($card);
        self::persist($db,$state);
    }

    public static function started(Database $db,int $created):bool
    {
        $state=self::state($db);
        $limit=getenv('FIESTA_PARASUT_STOCK_FROM');
        return $state&&$created>=$state['start']&&$created<=time()
            &&($limit===false||$limit===''||(preg_match('/^[1-9]\d{9}$/D',$limit)&&$created>=(int)$limit));
    }

    private static function baseline(array $card):array
    {
        return [$card['quantity'],self::general($card),$card['sku'],$card['barcode']];
    }

    private static function providers():array
    {
        return array_intersect_key(MarketplaceStockJob::CHANNELS,array_flip(FiestaParasutOrderFlow::CHANNELS));
    }

    private static function permission(Database $db,string $p,string $field):bool
    {
        return isset(self::providers()[$p])&&MarketplaceStockJob::writeScope($db,4,$p)
            &&($p!=='pazarama'||MarketplaceStockJob::pazaramaEnabled($db,MarketplaceStockPilot::load(),4))
            &&($p!=='idefix'||($field==='quantity'?IdefixStockGrant::parasutApproved($db,4):MarketplaceProviderWrites::idefixApproved($db,4)));
    }

    /** Resolve destinations from retained merchant identities only. Re-check them at execution. */
    private static function offers(Database $db,array $snap,array $keys):array
    {
        $unique=FiestaParasutInventory::skuIndex($snap['rows']);
        $codes=[];
        foreach($keys as $key){
            $card=$snap['rows'][$key]??null;
            if($card&&($unique[$card['sku']]??null)===$key&&$key===hash('sha256','fiesta:parasut:'.$card['parasutId']))$codes[]=$card['sku'];
        }
        if(!$codes)return [];
        $slots=implode(',',array_fill(0,count($codes),'?'));
        $rows=$db->all("SELECT l.*,EXISTS(SELECT 1 FROM marketplace_stock_requests q WHERE q.company_id=4 AND q.listing_key=l.listing_key
            AND q.state NOT IN ('failed','succeeded','cancelled','archived')) OR EXISTS(SELECT 1 FROM marketplace_price_jobs p
            WHERE p.company_id=4 AND p.listing_key=l.listing_key AND p.state IN ('queued','checking','uncertain')) AS busy
            FROM inventory_listings l WHERE l.company_id=4 AND l.sku IN ($slots) AND l.remote_id<>'' AND l.remote_id NOT LIKE 'order-sku:%'",$codes);
        $map=array_flip(self::providers());$seen=$offers=$versions=[];
        foreach($rows as $row){
            $key=$unique[$row['sku']]??null;$p=$map[$row['provider']]??null;
            if(!$key||!$p)continue;
            if(isset($seen[$key][$p])){unset($offers[$key][$p]);continue;}
            $seen[$key][$p]=true;
            $card=$snap['rows'][$key];$e=json_decode($row['evidence'],true,48);
            if(!is_array($e)||($row['product_key']!==$key&&isset($snap['rows'][$row['product_key']]))||!$row['listing_key']||!FiestaParasutInventory::matchesOffer($card,$row,$e))continue;
            $remote=$p==='hepsiburada'?HepsiburadaStockIdentity::catalogSku($row):$row['remote_id'];
            $version=$versions[$p]??=MarketplaceStockJob::connectionVersion($db,4,$p);
            if(!$remote||!$version)continue;
            $sale=$e['saleActive']??null;
            $active=in_array($sale,[true,1],true)&&in_array($e['stockWriteEligible']??($p!=='amazontr'),[true,1],true);
            $restriction=match(true){
                $active=>null,
                in_array($sale,[false,0],true)=>'İlan pasif',
                in_array($sale,[true,1],true)=>'Gönderime uygun değil',
                default=>'Durum doğrulanamadı',
            };
            $offers[$key][$p]=['provider'=>$p,'sku'=>$card['sku'],'barcode'=>$card['barcode'],'remote'=>$remote,
                'listing'=>$row['listing_key'],'connection'=>$version,'busy'=>(bool)$row['busy'],'active'=>$active,'restriction'=>$restriction,
                'quantity'=>ActiveMarketplaceListings::quantity($row),'price'=>is_int($e['offerPriceCents']??null)?$e['offerPriceCents']:null];
        }
        return $offers;
    }

    private static function binding(array $offer):string
    {
        return hash('sha256',json_encode(array_intersect_key($offer,array_flip(['provider','sku','barcode','remote','listing','connection'])),JSON_THROW_ON_ERROR));
    }

    private static function known(array $state,string $key,array $offer):array
    {
        $saved=$state['offers'][$key][$offer['provider']]??[];
        return ($saved['binding']??null)===self::binding($offer)?$saved:[];
    }

    private static function view(array $state,array $snap,string $key,array $offer,bool $permitted):array
    {
        $p=$offer['provider'];$known=self::known($state,$key,$offer);
        $price=$known['price']??$offer['price'];
        $q=$state['pending'][$key][$p]['price']??null;
        $s=$state['pending'][$key][$p]['quantity']??null;
        $can=$permitted&&$offer['active']&&!$offer['busy']&&is_int($price)&&$price>0&&!in_array($q['state']??null,self::PENDING,true);
        $status=match(true){
            !$permitted=>'Gönderim izni yok',!$offer['active']=>$offer['restriction'],$offer['busy']=>'İşlem bekliyor',
            ($q['state']??null)==='uncertain'=>'Sonuç belirsiz',($q['state']??null)==='blocked'=>'Kontrol gerekiyor',
            $q!==null=>'Fiyat bekliyor',!$price=>'Fiyat doğrulanamadı',isset($known['price'])=>'Doğrulandı',default=>'Son okuma'
        };
        if($s)$status.=in_array($s['state'],['blocked','uncertain'],true)?' · Stok kontrolü gerekiyor':' · Stok bekliyor';
        return ['provider'=>$p,'label'=>self::providers()[$p],'priceCents'=>$price,'override'=>!empty($known['override'])||
            ($price!==null&&$price!==self::general($snap['rows'][$key])),'editable'=>$can,'status'=>$status,
            'revision'=>hash('sha256',json_encode([$key,$offer,$known,$q,FiestaDepotCatalog::revision($snap['rows'][$key])],JSON_THROW_ON_ERROR))];
    }

    public static function listing(Database $db,array $snap,array $keys):array
    {
        $state=self::state($db);
        if(!$state||$state['warehouse']!==$snap['warehouse']||!self::enabled($db,$snap))return [];
        $out=$rights=[];
        foreach(self::offers($db,$snap,$keys) as $key=>$offers){
            foreach($offers as $p=>$offer){
                $rights[$p]??=self::permission($db,$p,'price');
                $out[$key][$p]=self::view($state,$snap,$key,$offer,$rights[$p]);
            }
        }
        return $out;
    }

    private static function schedule(array $offer,string $field,int $value,int $from,int $actor=0,bool $override=false):array
    {
        return ['id'=>bin2hex(random_bytes(12)),'binding'=>self::binding($offer),'state'=>'ready','from'=>$from,
            'value'=>$value,'actor'=>$actor,'override'=>$override,'created'=>time(),'due'=>time(),'attempts'=>0];
    }

    public static function request(Database $db,array $user,array $input):array
    {
        $key=$input['key']??null;$p=$input['provider']??null;$price=$input['priceCents']??null;
        if(($user['role']??null)!=='admin'||empty($user['id'])||!empty($user['websitePanel'])||isset($user['websiteSessionCompany'])
            ||!is_string($key)||!is_string($p)||!array_key_exists('priceCents',$input)||($price!==null&&!is_int($price)))
            throw new CommerceFailure('Fiyat isteği geçersiz.');
        return $db->transaction(static function()use($db,$key,$p,$price,$input,$user){
            $state=self::state($db,true);$snap=FiestaParasutInventory::local()->snapshot();
            if(!$state||$state['warehouse']!==$snap['warehouse']||!self::enabled($db,$snap))throw new CommerceFailure('Ana depo etkin değil.');
            $offer=self::offers($db,$snap,[$key])[$key][$p]??null;
            if(!$offer)throw new CommerceFailure('İlan eşleşmesi değişti.');
            $view=self::view($state,$snap,$key,$offer,self::permission($db,$p,'price'));
            if(!$view['editable']||$view['revision']!==($input['revision']??null))throw new CommerceFailure('İlanı yenileyin.');
            $blocks=(new MarketplaceListingTransfers($db))->manualBlocks(4,$key);
            if(!empty($blocks[$view['label']]['priceCents']))throw new CommerceFailure('İlan yalnız stok gönderimine açık.');
            $amount=$price??self::general($snap['rows'][$key]);
            if(!$amount||$amount<1||$amount>999999999||($p==='pttavm'&&$amount<=100))throw new CommerceFailure('Geçerli bir satış fiyatı gerekiyor.');
            $state['pending'][$key][$p]['price']=self::schedule($offer,'price',$amount,$view['priceCents'],(int)$user['id'],$price!==null);
            self::persist($db,$state);
            return ['queued'=>true];
        });
    }

    /** Record only confirmed differences after the cutover. Preserve any explicit or pre-existing price exception. */
    public static function observe(Database $db,array $snap):void
    {
        if(empty($snap['multi']))return;
        $state=self::state($db,true);
        if(!$state||$state['warehouse']!==$snap['warehouse']||!self::enabled($db,$snap))return;
        $changed=[];
        foreach($snap['rows'] as $key=>$card){
            $now=self::baseline($card);
            if(($state['seen'][$key]??null)!==$now)$changed[$key]=$now;
        }
        if(!$changed)return;
        $offers=self::offers($db,$snap,array_keys($changed));
        foreach($changed as $key=>$now){
            $prior=$state['seen'][$key]??null;
            $state['seen'][$key]=$now;
            if(!$prior||array_slice($prior,2)!==array_slice($now,2))continue;
            foreach($offers[$key]??[] as $p=>$offer){
                if(!$offer['active'])continue;
                $known=self::known($state,$key,$offer);
                foreach(['quantity','price'] as $i=>$field){
                    $job=$state['pending'][$key][$p][$field]??null;
                    if($prior[$i]===$now[$i]||!is_int($now[$i])||$now[$i]<0)continue;
                    if($job&&in_array($job['state'],['sending','accepted','uncertain'],true)){
                        $state['pending'][$key][$p][$field]['next']=$now[$i];
                        continue;
                    }
                    if(!empty($job['override']))continue;
                    $from=$known[$field]??$offer[$field];
                    if(!is_int($from))continue;
                    if($field==='quantity'&&FiestaParasutInventory::freeUnits($snap['rows'][$key],0)===null)continue;
                    if($field==='price'&&(!empty($known['override'])||$from!==($job['from']??$prior[1])||($p==='pttavm'&&$now[1]<=100)))continue;
                    $state['pending'][$key][$p][$field]=self::schedule($offer,$field,$now[$i],$from);
                }
            }
        }
        self::persist($db,$state);
    }

    private static function checkpoint(Database $db,string $key,string $p,string $field,array $job):void
    {
        $db->transaction(static function()use($db,$key,$p,$field,$job){
            $state=self::state($db,true);
            $current=$state['pending'][$key][$p][$field]??null;
            if(!$current||$current['id']!==$job['id']||($job['state']==='sending'&&$current['state']!=='ready'))throw new CommerceFailure('Talep yenilendi.');
            if($job['state']==='verified'){
                $saved=$state['offers'][$key][$p]??[];
                if(($saved['binding']??null)!==$job['binding'])$saved=['binding'=>$job['binding']];
                $saved[$field]=$job['value'];
                if($field==='price')$saved['override']=$job['override'];
                $state['offers'][$key][$p]=$saved;
                unset($state['pending'][$key][$p][$field]);
                if(isset($current['next'])&&!$job['override']&&$current['next']!==$job['value']){
                    $state['pending'][$key][$p][$field]=['id'=>bin2hex(random_bytes(12)),'binding'=>$job['binding'],
                        'state'=>'ready','from'=>$job['value'],'value'=>$current['next'],'actor'=>0,'override'=>false,
                        'created'=>time(),'due'=>time(),'attempts'=>0];
                }
                if(!$state['pending'][$key][$p])unset($state['pending'][$key][$p]);
                if(!$state['pending'][$key])unset($state['pending'][$key]);
            }else{
                $state['pending'][$key][$p][$field]=$job+array_intersect_key($current,['next'=>1]);
            }
            self::persist($db,$state);
        });
    }

    /** Called only within the existing worker lock, when other stores have no work. */
    public static function tick(Database $db,int $deadline):bool
    {
        if(PHP_SAPI!=='cli'||time()+6>=$deadline||!FiestaParasutCards::trial(4))return false;
        $state=self::state($db);
        if(empty($state['pending']))return false;
        $now=time();$work=null;
        foreach($state['pending'] as $key=>$channels)foreach($channels as $p=>$tasks)foreach($tasks as $field=>$job){
            if($job['due']>$now||!in_array($job['state'],['ready','sending','accepted'],true))continue;
            if($field==='price'&&isset($tasks['quantity'])&&in_array($tasks['quantity']['state'],self::PENDING,true))continue;
            if(!$work||$work[3]['due']>$job['due'])$work=[$key,$p,$field,$job];
        }
        if(!$work)return false;
        [$key,$p,$field,$job]=$work;
        $root=dirname(__DIR__).'/storage/';
        $gate=fopen($root.'fiesta-parasut-inventory-v2.enc.lock','c');
        if(!$gate)return false;
        $orders=null;
        try{
            if(!flock($gate,LOCK_SH|LOCK_NB))return false;
            $snap=FiestaParasutInventory::local()->snapshot();
            if(!self::enabled($db,$snap)||$snap['warehouse']!==$state['warehouse'])return false;
            $card=$snap['rows'][$key]??null;
            $offer=self::offers($db,$snap,[$key])[$key][$p]??null;
            $ready=$job['state']==='ready';
            $allowed=$offer&&$state['start']<=$job['created']&&!$offer['busy']&&self::binding($offer)===$job['binding']
                &&self::permission($db,$p,$field)&&(!$job['actor']||(MarketplaceStockPolicy::activeOperator($db,4,$job['actor'])['role']??null)==='admin')
                &&(!$ready||($offer['active']&&$now-$job['created']<=3600&&($job['override']||
                    $job['value']===($field==='price'?self::general($card):$card['quantity']))));
            if($allowed&&$ready){
                $blocks=(new MarketplaceListingTransfers($db))->manualBlocks(4,$key);
                $allowed=empty($blocks[self::providers()[$p]][$field==='price'?'priceCents':'quantity']);
            }
            if($ready&&$offer&&!empty($offer['busy'])&&$now-$job['created']<3500){
                $job['due']=time()+90;
                self::checkpoint($db,$key,$p,$field,$job);
                return true;
            }
            if(!$allowed){
                $job['state']=$ready?'blocked':'uncertain';
                self::checkpoint($db,$key,$p,$field,$job);
                return true;
            }
            $job['due']=time()+90;
            if($job['state']!=='sending')self::checkpoint($db,$key,$p,$field,$job);
            $job+=array_intersect_key($offer,array_flip(['sku','barcode','remote','listing','provider']));
            $job[$field]=$job['value'];
            $job['attempts']++;
            $job['due']=time()+max(45,min(600,30*$job['attempts']));
            $checkpoint=static function(array $sent)use($db,$key,$p,$field,$snap){
                if($sent['state']==='sending'){
                    $binding=self::offers($db,$snap,[$key])[$key][$p]??null;
                    if(!$binding||$binding['busy']||!$binding['active']||self::binding($binding)!==$sent['binding']
                        ||!self::enabled($db,$snap)||!self::permission($db,$p,$field)
                        ||($sent['actor']&&(MarketplaceStockPolicy::activeOperator($db,4,$sent['actor'])['role']??null)!=='admin'))
                        throw new CommerceFailure('İlan veya kullanıcı yetkisi değişti.');
                }
                self::checkpoint($db,$key,$p,$field,$sent);
            };
            if($field==='price'){
                $config=MarketplaceStockJob::configuration($db,new IntegrationVault($db,$root.'backup.key'),4,$p);
                if(empty($config['enabled']))throw new CommerceFailure('Bağlantı kapalı.');
                $gateway=MarketplaceStockJob::gateway($p,$db,4);
                $result=FiestaChannelPrice::advance($gateway,$config,$job,$checkpoint,$deadline);
            }else{
                if($ready){
                    $orders=fopen($root.'fiesta-orders.lock','c');
                    if(!$orders||!flock($orders,LOCK_EX|LOCK_NB))return false;
                    $held=FiestaWebStock::local($db,[],[])->reservations($card['parasutId']);
                    if(FiestaParasutInventory::freeUnits($card,$held)!==$job['quantity']||$held!==0){
                        $job['due']=time()+90;
                        if($held===0)$job['state']='blocked';
                        $checkpoint($job);
                        return true;
                    }
                }
                $sync=FiestaParasutStockSync::forChange($db,$job['created']);
                if(!$sync->enabled())throw new CommerceFailure('Gönderim başlangıcı doğrulanamadı.');
                $result=$sync->advance($job,$checkpoint,$deadline);
            }
            if($result['attempts']>30&&$result['state']==='accepted')$result['state']='uncertain';
            $checkpoint($result);
            return true;
        }catch(\Throwable $e){
            // Never overwrite a durable sending checkpoint with a fresh submission.
            error_log('Fiesta channel worker: '.get_class($e));
            return false;
        }finally{
            if(is_resource($orders))fclose($orders);
            fclose($gate);
        }
    }
}

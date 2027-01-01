<?php
declare(strict_types=1);
namespace Omnigo;

final class DirectMarketplaceHealth
{
    private readonly DirectMarketplaceConnections $connections;
    private readonly DirectMarketplaceTransfers $queue;
    private readonly DirectMarketplaceStore $store;

    public function __construct(private Database $db,?DirectMarketplaceStore $store=null)
    {
        $this->store=$store??new DirectMarketplaceStore($db);
        $this->connections=new DirectMarketplaceConnections($db,$this->store);
        $this->queue=new DirectMarketplaceTransfers($db,$this->store);
    }

    public function transfers(int $company): array
    {
        $items=[];
        foreach($this->connections->listing($company) as $connection){
            if($connection['provider']==='teknosa' && !$connection['configured']){
                if(!$connection['selected'] && $connection['version']>0)continue;
                $stage=['status'=>$connection['configured']?'unverified':'not_configured','error'=>null,'lastSuccessAt'=>null,'pages'=>0,'totalPages'=>null,'count'=>null];
                $items[]=[...$connection,'orders'=>$stage,'stock'=>$stage,'reconciliation'=>['state'=>'waiting'],'serviceStages'=>[]];
                continue;
            }
            if(!$connection['selected'])continue;
            $stages=$this->queue->status($company,$connection['provider']);
            $items[]=[
                'provider'=>$connection['provider'],'name'=>$connection['name'],'storeName'=>$connection['storeName'],
                'hidden'=>$connection['hidden'],'configured'=>$connection['configured'],
                'orders'=>self::stage($stages['orders'],$connection['configured']),
                'stock'=>self::stage($stages['stock'],$connection['configured']),
                'reconciliation'=>self::reconciliation($stages['reconciliation']??null,$connection),
                'serviceStages'=>array_map(
                    fn(array $stage)=>self::stage($stage,$connection['configured']),
                    array_intersect_key($stages,DirectMarketplaceTransfers::serviceJobs($connection['provider'])),
                ),
            ];
        }
        return $items;
    }

    private static function stage(array $stage,bool $configured): array
    {
        $status=match(true){
            $stage['state']==='unused'=>'unused',
            !$configured=>'not_configured',
            in_array($stage['state'],['failed','blocked'],true)=>'error',
            $stage['error']!==null=>'retry',
            $stage['state']==='running'||$stage['partial']=>'running',
            $stage['lastSuccessAt']!==null=>'ready',
            $stage['state']==='idle'=>'idle',
            default=>'waiting',
        };
        return (isset($stage['locationCheck'])?['locationCheck'=>$stage['locationCheck']]:[])+['status'=>$status,'error'=>$stage['error'],'lastSuccessAt'=>$stage['lastSuccessAt'],
            'returnDetails'=>$stage['returnDetails']??false,
            'pages'=>$stage['pages'],'totalPages'=>$stage['totalPages'],'reportStatus'=>$stage['reportStatus']??null,'count'=>$stage['count']??null];
    }

    private static function reconciliation(?array $stage,array $connection): array
    {
        if($stage===null)return ['state'=>'waiting'];
        $waiting=['state'=>'waiting','directCheck'=>true];
        $result=$stage['comparison'];
        if(!$connection['configured']||$stage['connectionVersion']!==$connection['version'])return $waiting;
        if($stage['error']!==null)return ['state'=>'retry','directCheck'=>true];
        if(!$result)return $waiting;
        if(time()-strtotime($result['checkedAt'])>DirectOrderReconciliation::INTERVAL+3600)$result['state']='stale';
        return $result+['directCheck'=>true];
    }

    public static function requestSnapshot(Database $db,int $company,string $provider,bool $includeDecision=false):array
    {
        if(!isset(DirectMarketplaceTransfers::serviceJobs($provider)['requests']))return [];
        if($provider==='teknosa'&&(new UpcomingPayoutStore($db))->fiesta()!==$company)return [];
        if($provider==='shopify'&&!ShopifyStoreScope::available($db,$company))return [];
        $version=(new DirectMarketplaceStore($db))->version($company,$provider);
        if($version===null)return [];
        $snapshots=[];
        foreach($provider==='amazontr'&&!$includeDecision?['requests','amazonReturns','amazonFbaReturns']:['requests'] as $type){
            $row=$db->one('SELECT preference_value FROM application_preferences WHERE preference_key=?',[
                DirectMarketplaceSyncAdapter::stateKey($company,$provider,$type),
            ]);
            $state=json_decode($row['preference_value']??'{}',true,64,JSON_THROW_ON_ERROR);
            if(($state['connectionVersion']??null)===$version&&isset($state['requests'],$state['lastCompletedAt'])){
                $snapshots[$type]=$state['requests']+['checkedAt'=>$state['lastCompletedAt']];
            }
        }
        if(!$snapshots)return [];
        if($provider!=='amazontr')return $snapshots['requests'];
        $coverage=match(true){
            isset($snapshots['requests'],$snapshots['amazonReturns'],$snapshots['amazonFbaReturns'])=>'amazon_returns',
            isset($snapshots['amazonFbaReturns'])=>'amazon_fba_returns_partial',
            isset($snapshots['requests'],$snapshots['amazonReturns'])=>'amazon_seller_returns_and_cancellations',
            isset($snapshots['amazonReturns'])=>'amazon_seller_returns',
            default=>'cancellations_only',
        };
        $items=array_merge(...array_values(array_column($snapshots,'items')));
        if(!$includeDecision){
            foreach($items as &$item)unset($item['_decision']);
            unset($item);
        }
        return ['items'=>$items,
            'from'=>max(array_column($snapshots,'from')),'through'=>min(array_column($snapshots,'through')),
            'checkedAt'=>min(array_column($snapshots,'checkedAt')),'coverage'=>$coverage];
    }

    private function merchantOnly(int $company):bool
    {
        if((new UpcomingPayoutStore($this->db))->fiesta()!==$company||!RecentOrderSchema::available($this->db))return false;
        $version=$this->store->version($company,'amazontr');
        if($version===null)return false;
        foreach(['stock','amazonFbaReturns','orders'] as $type){
            $row=$this->db->one('SELECT preference_value FROM application_preferences WHERE preference_key=?',[
                DirectMarketplaceSyncAdapter::stateKey($company,'amazontr',$type),
            ]);
            $state=json_decode($row['preference_value']??'{}',true);
            if(($state['connectionVersion']??null)!==$version)return false;
            if($type==='stock'){
                $at=$state['merchantOnlyAt']??null;
                if(!is_int($at)||$at<time()-7200||$at>time()+60||empty($state['catalogFullCoverage']))return false;
            }
            if($type==='amazonFbaReturns'&&!empty($state['requests']['items']))return false;
            if($type==='orders'&&(strtotime($state['lastCompletedAt']??'')?:0)<time()-7200)return false;
        }
        $orders=$this->db->run("SELECT payload FROM recent_orders WHERE company_id=? AND provider='amazontr' AND updated>=?",
            [$company,gmdate('Y-m-d',time()-90*86400)]);
        $seen=false;
        while($row=$orders->fetch()){
            $order=json_decode($row['payload'],true);
            if(($order['stockFulfillment']??null)!=='MERCHANT')return false;
            $seen=true;
        }
        return $seen;
    }

    private function services(int $company,array $transfer):array
    {
        $status=$transfer['configured']?'unverified':'not_configured';
        $unchecked=['status'=>$status];
        $stages=$transfer['serviceStages'];
        $questions=$unchecked;
        if($transfer['provider']==='amazontr'&&$transfer['configured']){
            $questions=['status'=>'seller_panel','message'=>'Amazon müşteri yazışmaları Seller Central’da izlenir. Mesaj API’si gelen görüşmeleri listelemez.'];
        }
        $catalog=$transfer['stock'];
        if($transfer['provider']==='shopify'&&$transfer['configured']){
            if(CustomerSetupSelection::hasLive($this->db,$company,'fileCenter')){
                $catalog=$stages['workspaceCatalog']??['status'=>'idle'];
                if($catalog['status']==='ready'){
                    $at=strtotime((string)$catalog['lastSuccessAt']);
                    if(!$at||$at>time()||time()-$at>1800||!is_int($catalog['count']))$catalog['status']='stale';
                }
                $message=match($catalog['status']){
                    'stale'=>'Son ürün taraması güncel değil.',
                    'ready'=>'Tamamlanan taramadaki ürün varyantı sayısı: '.(int)$catalog['count'].'.',
                    'running'=>'Ürün varyantları sayfa sayfa okunuyor.',
                    'error','retry'=>'Shopify bağlantısını ve ürün okuma iznini kontrol edin.',
                    default=>'İlk otomatik ürün okuması bekleniyor.',
                };
                if($catalog['status']==='ready'&&isset($catalog['locationCheck'])){
                    $check=$catalog['locationCheck'];
                    $message.=match($check['status']??null){
                        'checked'=>sprintf(' Depo miktarı eşleşen %d, farklı %d, doğrulanamayan %d.',$check['matched'],$check['different'],$check['unknown']),
                        'ambiguous'=>' Tek bir etkin depo belirlenemedi.',
                        'no_scope'=>' Depo miktarlarını okumak için stok izni gerekli.',
                        default=>' Depo miktarları doğrulanamadı.',
                    };
                }
                $catalog['message']=$message.' Dosya Merkezi açıldığında güncel verileri doğrudan okur. Ortak stok ve fiyat gönderimi kapalıdır.';
            }
            $questions=['status'=>'seller_panel','message'=>'Müşteri görüşmeleri Shopify Inbox üzerinden izlenir.'];
        }
        if($transfer['provider']==='teknosa'&&isset($stages['orderQuestions'])){
            $questions=$stages['orderQuestions'];
            $questions['message']=$questions['error']??'Müşteri mesajları okunur. Yanıtlar Teknosa panelinden gönderilir.';
        }
        if($transfer['provider']==='mediamarkt')$questions=MediaMarktInbox::health($this->db,$company,$this->store);
        if(isset($stages['productQuestions'],$stages['orderQuestions'])){
            $checks=[$stages['productQuestions'],$stages['orderQuestions']];
            $statuses=array_column($checks,'status');
            foreach(['not_configured','error','retry','running','waiting','idle','ready'] as $candidate){
                if(in_array($candidate,$statuses,true)){$questions=['status'=>$candidate];break;}
            }
        }
        $requests=$stages['requests']??$unchecked;
        if(isset($stages['requests'])&&$transfer['provider']==='shopify'){
            $detailed=$requests['returnDetails']===true;
            if(!$detailed&&$requests['status']==='ready')$requests['status']='probe';
            $requests['message']=$requests['error']??($detailed?'Sipariş iptalleri ve iade kalemleri okunur.'
                :'Sipariş bazında iptal ve iade durumları okunur. İade kalemleri için read_returns izni gerekir.');
        }
        if(isset($stages['requests'])&&in_array($transfer['provider'],['mediamarkt','teknosa'],true)){
            $requests['message']='Bu bağlantı iade taleplerini okur.';
        }
        if(isset($stages['requests'])&&$transfer['provider']==='amazontr'){
            $reportState=static function(array $stage):array{
                if(!in_array($stage['status']??null,['error','retry','not_configured'],true)){
                    $stage['status']=match($stage['reportStatus']??null){
                        'fatal'=>'error','cancelled'=>'probe',default=>$stage['status']??'waiting',
                    };
                }
                return $stage;
            };
            $returns=$reportState($stages['amazonReturns']??[]);
            $fba=$reportState($stages['amazonFbaReturns']??[]);
            $merchantOnly=in_array($fba['status'],['probe','running','waiting'],true)
                &&$requests['status']==='ready'&&in_array($returns['status'],['ready','running'],true)
                &&!in_array($transfer['stock']['status']??null,['error','retry'],true)&&$this->merchantOnly($company);
            if($requests['status']==='ready'){
                if(in_array($returns['status']??null,['error','retry'],true))$requests['status']=$returns['status'];
                elseif(in_array($fba['status']??null,['error','retry'],true))$requests['status']=$fba['status'];
                elseif($merchantOnly&&$returns['status']==='running')$requests['status']='running';
                elseif(($returns['status']??null)!=='ready'||(!$merchantOnly&&$fba['status']!=='ready'))$requests['status']='probe';
            }
            $requests['message']=match($returns['status']??null){
                'ready'=>match(true){
                    $merchantOnly=>'Sipariş iptalleri ve satıcı gönderimli iadeler okunur. Amazon deposu kullanılmıyor.',
                    in_array($fba['status']??null,['error','retry'],true)=>'Amazon depo iade raporu okunamadı. Son alınan kayıtlar korunuyor.',
                    ($fba['reportStatus']??null)==='cancelled'=>'Sipariş iptalleri ve satıcı gönderimli iadeler okunur. Amazon depo iade raporu belge üretmedi.',
                    ($fba['status']??null)==='ready'=>'Sipariş iptalleri, satıcı gönderimli iadeler ve Amazon deposuna ulaşan iadeler okunur.',
                    default=>'Sipariş iptalleri ve satıcı gönderimli iadeler okunur. Amazon depo iade raporu bekleniyor.',
                },
                'probe'=>'Amazon satıcı gönderimli iade raporu belge üretmedi. Son alınan kayıtlar korunuyor.',
                'running','waiting'=>'Amazon satıcı gönderimli iade raporu hazırlanıyor.',
                'retry','error'=>'Amazon satıcı gönderimli iade raporu okunamadı. Son alınan kayıtlar korunuyor.',
                default=>'Sipariş iptalleri okunur. İlk Amazon iade raporu bekleniyor.',
            };
        }
        $payouts=$stages['finance']??($transfer['provider']==='teknosa'?$unchecked:['status'=>'manual']);
        if($transfer['provider']==='ciceksepeti' && $transfer['configured']){
            $panel=CicekPayoutPanel::health($this->db,$company,$this->store);
            if($panel!==null)$payouts=$panel+['coverage'=>'estimated_payouts'];
        }
        if(isset($stages['finance'])){
            if($transfer['provider']==='amazontr'&&$payouts['status']==='ready')$payouts['status']='probe';
            $payouts['message']=$payouts['error']??($transfer['provider']==='amazontr'
                ?'Amazon Türkiye finans hareketleri okunur. Banka tahsilatı ayrıca doğrulanır.'
                :DirectMarketplaceTransfers::LABELS[$transfer['provider']].' finans dönemleri okunur. Banka tahsilatı ayrıca doğrulanır.');
            if($transfer['provider']==='shopify'){
                if($payouts['status']==='ready')$payouts['status']='probe';
                $payouts['message']=$payouts['error']??'Başarılı tahsilatlar ve iadeler otomatik okunur. Test işlemleri hariçtir. Banka ödemesi ayrıca doğrulanmalıdır.';
            }
        }
        if($transfer['provider']==='amazontr'&&($stages['amazonPayments']['status']??null)==='ready'
            &&SyncFreshness::age($stages['amazonPayments']['lastSuccessAt']??null,time())<=43200){
            if($payouts['status']==='probe'&&($stages['amazonPayments']['count']??0)>0)$payouts['status']='ready';
            $payouts['message']='Amazon’un Türkiye işlemleriyle eşleşen gönderilmiş ödemeleri Hakedişlerim ekranında gösterilir. Banka tahsilatı ayrıca doğrulanır.';
        }
        return [
            'catalog'=>$catalog,
            'questions'=>$questions,
            'payouts'=>$payouts,
            'requests'=>$requests,
        ];
    }

    public function cards(int $company,string $name,bool $allowUpdates=false,array $latestUpdates=[],array $operations=[]): array
    {
        $cards=[];
        foreach($this->transfers($company) as $transfer){
            if($transfer['hidden'])continue;
            $orders=$transfer['orders'];
            $provider=$transfer['provider'];
            $writes=$allowUpdates&&$transfer['configured']
                &&MarketplaceStockJob::writeScope($this->db,$company,$provider)
                &&MarketplaceStockJob::directWriteEnabled($provider,$this->store->read($company,$provider)['fields']??[]);
            $cards[]=[
                'companyId'=>$company,'companyName'=>$name,'channel'=>$transfer['name'],'provider'=>$transfer['provider'],
                'storeName'=>$transfer['storeName'],'active'=>true,'direct'=>true,
                'status'=>$orders['status'],'lastSuccessAt'=>$orders['lastSuccessAt'],
                'message'=>$orders['error']??match($orders['status']){
                    'not_configured'=>'API bilgileri bekleniyor.',
                    'idle'=>'Sipariş aktarımı henüz başlatılmadı.',
                    'unverified'=>'API bilgileri kayıtlı. Otomatik aktarım henüz etkin değil.',
                    'ready'=>'Son sipariş okuması tamamlandı.',
                    'running'=>'Sipariş aktarımı sürüyor.',
                    default=>'Sipariş aktarımı sırada.',
                },
                'configured'=>$transfer['configured'],'updateOperations'=>$operations[$provider]??[],'updatesEnabled'=>$writes,'updateResult'=>$writes?($latestUpdates[$provider]??null):null,
                'transfers'=>['orders'=>$orders,'catalog'=>$transfer['stock']],
                'services'=>$this->services($company,$transfer),
                'reconciliation'=>$transfer['reconciliation'],
            ];
        }
        return $cards;
    }
}

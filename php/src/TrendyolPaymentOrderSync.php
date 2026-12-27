<?php
declare(strict_types=1);
namespace Omnigo;

/** Paid payment orders are provider records. They do not approve a bank receipt. */
final class TrendyolPaymentOrderSync implements ScheduledReadAdapter
{
    public const JOB = 'Trendyol Ödeme Emirleri';
    private const STATE = 'trendyol_paid_orders';
    private int $delay = 60;

    public function __construct(private Database $db,private IntegrationVault $vault,private ?TrendyolPayoutReadClient $client=null) {}

    public function nextDelay(): int { return $this->delay; }

    public static function run(Database $db,IntegrationVault $vault,int $deadline): void
    {
        if(!PazaramaCommissionStore::available($db))return;
        $queue=new SyncQueue($db,[self::JOB=>new self($db,$vault)]);
        $companies=$db->all("SELECT r.company_id FROM records r LEFT JOIN jobs j ON j.company_id=r.company_id AND j.provider=?
            WHERE r.kind='integration_trendyol' AND j.id IS NULL",[self::JOB]);
        foreach($companies as $row){
            $company=(int)$row['company_id'];
            if(CustomerSetupSelection::jobEnabled($db,$company,self::JOB)&&!empty($vault->get($company,'trendyol')['enabled'])){
                $queue->enqueue($company,self::JOB);
            }
        }
        while(time()+3<$deadline&&$queue->runOne(null,[self::JOB],$deadline)){}
    }

    public function syncReadOnly(int $company,int $deadline): void
    {
        $this->delay=60;
        $connection=(new UpcomingPayoutStore($this->db))->connection($company,'trendyol');
        $settings=$this->vault->get($company,'trendyol')??[];
        if($connection===null||empty($settings['enabled']))throw new SyncFailure(403);
        $store=new FinanceStore($this->db);
        $snapshot=$store->state($company,self::STATE);
        $state=json_decode($snapshot['payload']??'{}',true,64,JSON_THROW_ON_ERROR);
        $client=$this->client??new TrendyolPayoutReadClient();
        $inProgress=($state['draft']['connection']??null)===$connection&&self::activeDraft($state['draft'],time());
        $published=$state['published']??[];
        // Bootstrap missing invoices once while a long payment crawl still has time left.
        if($inProgress&&($published['connection']??null)===$connection&&!isset($published['deductions'])
            &&empty($state['draft']['invoicesAttempted'])&&!isset($state['saleScan'])&&self::currentEarnings($published)
            &&time()-(int)$state['draft']['startedAt']<1500){
            $state['draft']['invoicesAttempted']=true;
            $state['invoiceScan']=TrendyolDeductionInvoices::start(time());
        }
        $invoice=$state['invoiceScan']??null;
        unset($state['invoiceScan']);
        if($invoice!==null&&($state['published']['connection']??null)===$connection
            &&$invoice['through']>(time()-1800)*1000&&(!$inProgress||!empty($state['draft']['invoicesAttempted']))&&!isset($state['saleScan'])){
            try{
                $invoice=$client->deductions($settings,$invoice,$deadline);
                if($invoice['page']===null){
                    $state['published']['deductions']=$invoice;
                    if(!$inProgress&&!isset($state['historyScan']))$this->delay=max(60,3600-(time()-intdiv($invoice['through'],1000)));
                }else $state['invoiceScan']=$invoice;
            }catch(SyncFailure $error){
                $this->delay=max($inProgress?60:900,$error->retryAfter);
            }
            $this->write($company,$connection,$snapshot,$state);
            return;
        }
        $scan=$state['saleScan']??null;
        unset($state['saleScan']);
        // Bootstrap missing earnings during a long payment import without losing its cursor.
        if($scan===null&&$inProgress&&($state['published']['connection']??null)===$connection
            &&!self::currentEarnings($state['published'])&&empty($state['draft']['earningsAttempted'])){
            $state['draft']['earningsAttempted']=true;
            $scan=self::newSalesScan();
        }
        if($scan!==null&&($state['published']['connection']??null)===$connection
            &&$scan['until']>=(time()-3000)*1000){
            // A separate turn ensures a slow earnings page cannot block payment orders.
            try {
                $scan=$client->sales($settings,$scan,$deadline);
                if($scan['page']!==null){
                    $state['saleScan']=$scan;
                }else{
                    $state['published']['earnings']=$scan['days'];
                    $state['published']['earningsCheckedAt']=gmdate('c',intdiv($scan['until'],1000));
                    $state['published']['earningsFrom']=$scan['from'];
                    if(!$inProgress){
                        // Backfill the two preceding windows after the current sales and invoice feeds.
                        $state['historyScan']=['anchor'=>$scan['from'],'startedAt'=>intdiv($scan['until'],1000),
                            'days'=>[],'seen'=>$scan['seen'],'window'=>self::previousWindow($scan['from'])];
                        if(($published['deductions']['through']??0)<(time()-1800)*1000)$state['invoiceScan']=TrendyolDeductionInvoices::start(time());
                    }
                }
            }catch(SyncFailure $failure){
                // Additional ledger permissions are not required for the existing paid feed.
                unset($state['published']['earningsCheckedAt']);
                $this->delay=max($inProgress?60:900,$failure->retryAfter);
            }
            $this->write($company,$connection,$snapshot,$state);
            return;
        }
        $history=$state['historyScan']??null;
        unset($state['historyScan']);
        if(!$inProgress&&$history!==null&&($published['connection']??null)===$connection
            &&$history['anchor']===($published['earningsFrom']??null)&&$history['startedAt']>time()-1800){
            try{
                $window=$client->sales($settings,$history['window'],$deadline);
                if($window['page']===null){
                    if(array_intersect_key($history['seen'],$window['seen']))throw new SyncFailure(409);
                    $history['days']+=$window['days'];
                    if($window['from']===$history['anchor']-28*86400000){
                        $state['published']['earningsHistory']=['anchor'=>$history['anchor'],'checkedAt'=>$history['startedAt'],
                            'days'=>$history['days']];
                        $this->delay=max(60,3600-(time()-$history['startedAt']));
                    }else{
                        $history['seen']+=$window['seen'];
                        $history['window']=self::previousWindow($window['from']);
                        $state['historyScan']=$history;
                    }
                }else{
                    $history['window']=$window;
                    $state['historyScan']=$history;
                }
            }catch(SyncFailure $failure){
                // A missing history page never replaces a complete snapshot or delays the paid feed.
                $this->delay=max(60,3600-(time()-$history['startedAt']),$failure->retryAfter);
            }
            $this->write($company,$connection,$snapshot,$state);
            return;
        }
        $draft=$state['draft']??[];
        if(!$inProgress){
            $draft=['connection'=>$connection,'startedAt'=>time(),'page'=>0,'items'=>[]];
        }
        $page=$client->page($settings,$draft['page'],$deadline);
        $items=array_column($page['entries'],null,'key');
        $consistent=($draft['total']??$page['count'])===$page['count']
            && !array_intersect_key($draft['items'],$items);
        $draft['items']+=$items;
        if(!$consistent||($page['cursor']===null&&count($draft['items'])!==$page['count'])){
            unset($state['draft']);
            $this->write($company,$connection,$snapshot,$state);
            throw new SyncFailure(503,60);
        }
        if($page['cursor']!==null){
            $state['draft']=[...$draft,'page'=>$page['cursor'],'total'=>$page['count'],'advancedAt'=>time()];
        }else{
            unset($state['draft']);
            $old=$state['published']??[];
            $state['published']=['connection'=>$connection,'checkedAt'=>gmdate('c'),'items'=>array_values($draft['items'])];
            if(($old['connection']??null)===$connection){
                $state['published']+=array_intersect_key($old,array_flip(['earnings','earningsCheckedAt','earningsFrom','earningsHistory','deductions']));
            }
            $state['saleScan']=self::newSalesScan();
        }
        $this->write($company,$connection,$snapshot,$state);
    }

    private static function activeDraft(array $draft,int $now):bool
    {
        $age=$now-(int)($draft['startedAt']??0);
        if($age<=3600)return $age>=0;
        // The queue waits at least one minute between ten-row pages. Extend only a progressing scan.
        $pages=intdiv((int)($draft['total']??0)+9,10);
        $page=$draft['page']??null;
        $idle=$now-(int)($draft['advancedAt']??0);
        return $pages<=100&&is_int($page)&&$page>0&&$page<$pages
            &&count($draft['items']??[])===$page*10&&$idle>=0&&$idle<=900&&$age<=$pages*180;
    }

    private static function newSalesScan():array
    {
        $today=new \DateTimeImmutable('today',new \DateTimeZone('Europe/Istanbul'));
        return ['from'=>$today->modify('-13 days')->getTimestamp()*1000,'until'=>time()*1000,
            'page'=>0,'seen'=>[],'days'=>[]];
    }

    private static function previousWindow(int $before):array
    {
        return ['from'=>$before-14*86400000,'until'=>$before-1,'page'=>0,'seen'=>[],'days'=>[]];
    }

    public static function currentHistory(array $published):bool
    {
        $history=$published['earningsHistory']??[];
        $at=$history['checkedAt']??0;
        return self::currentEarnings($published)&&isset($published['earningsFrom'])
            &&($history['anchor']??null)===$published['earningsFrom']&&is_array($history['days']??null)
            &&$at<=time()&&$at>=time()-7200;
    }

    public static function currentEarnings(array $published): bool
    {
        $at=strtotime($published['earningsCheckedAt']??'')?:0;
        return is_array($published['earnings']??null)&&$at<=time()&&$at>=time()-7200;
    }

    public static function earnings(array $published,string $from,string $to):array
    {
        if(!self::currentEarnings($published))return [];
        $rows=[];
        $days=$published['earnings'];
        if(self::currentHistory($published))$days+=$published['earningsHistory']['days'];
        foreach($days as $date=>$amounts){
            if($date<$from||$date>$to)continue;
            foreach($amounts as $due=>$units){
                $label=$due===''?'Vade belirtilmedi':'En erken vade '.implode('.',array_reverse(explode('-',$due)));
                $rows[]=['channel'=>'Trendyol','date'=>$date,'amountCents'=>intdiv($units+500000,1000000),
                    'status'=>'Satış satırı kazancı · '.$label.' · Kesin ödeme değildir'];
            }
        }
        usort($rows,static fn(array $a,array $b):int=>strcmp($a['date'],$b['date']));
        return $rows;
    }

    private function write(int $company,string $connection,?array $before,array $state): void
    {
        TransactionRetry::run($this->db,function()use($company,$connection,$before,$state){
            $this->db->one('SELECT id FROM companies WHERE id=?'.$this->db->lock(),[$company]);
            $store=new FinanceStore($this->db);
            if((new UpcomingPayoutStore($this->db))->connection($company,'trendyol')!==$connection
                ||($store->state($company,self::STATE)['version']??null)!==($before['version']??null))throw new SyncFailure(409);
            if(!CustomerSetupSelection::jobEnabled($this->db,$company,self::JOB))throw new SyncFailure(403);
            $store->writeState($company,self::STATE,$state,$before);
        });
    }

    public static function latest(Database $db,int $company): ?array
    {
        if(!PazaramaCommissionStore::available($db))return null;
        $connection=(new UpcomingPayoutStore($db))->connection($company,'trendyol');
        $row=(new FinanceStore($db))->state($company,self::STATE);
        $state=json_decode($row['payload']??'{}',true,64,JSON_THROW_ON_ERROR);
        $published=$state['published']??null;
        return $connection!==null&&($published['connection']??null)===$connection?$published:null;
    }
}

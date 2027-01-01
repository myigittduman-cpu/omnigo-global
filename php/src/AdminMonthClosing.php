<?php
declare(strict_types=1);
namespace Omnigo;

use DateTimeImmutable;
use DateTimeZone;

/** Read-only, company-scoped month closing. Both projections require an administrator. */
final class AdminMonthClosing
{
    private const MAX_SAFE_INTEGER=9007199254740991;

    public function __construct(private Database $db,private ?DeliveryCipher $cipher=null,private ?array $receipts=null,
        private ?string $statementDirectory=null){}

    public function report(array $user,int $company,string $month,bool $includePanel,?DateTimeImmutable $now=null):array
    {
        Security::admin($user);
        if(!empty($user['websiteOnly']))Http::fail(403,'Bu ekrana erişemezsiniz.');
        $clock=($now??new DateTimeImmutable())->setTimezone(new DateTimeZone('Europe/Istanbul'));
        [$from,$to]=MonthlyClosingReport::range($month,$clock);
        $read=function()use($user,$company,$month,$includePanel,$clock,$from,$to):array{
            if(!$this->db->one('SELECT id FROM companies WHERE id=?',[$company]))Http::fail(404,'Mağaza bulunamadı.');
            if($from<SalesPolicy::START&&$month<$clock->format('Y-m')){
                $statement=ClosingStatement::read($this->db,$company,$month,$this->statementDirectory??dirname(__DIR__).'/storage');
                if($statement!==null)return $includePanel?$statement:self::forStore($statement);
            }
            $start=new DateTimeImmutable($from,$clock->getTimezone());
            $end=min($clock,(new DateTimeImmutable($to,$clock->getTimezone()))->setTime(23,59,59,999999));
            $archive=new HistoricalSalesArchive($this->db);
            $policyPeriod=$from>=SalesPolicy::START;
            $entries=$policyPeriod?(new ManualClosingEntries($this->db))->entries($company,$from,$to):[];
            $manual=new ManualSalesTotals($entries,$this->db,$company,$this->cipher);
            // Operational non-delivery adjustments are not marketplace cancellations.
            $reader=new UndeliveredSalesReader($this->db,companies:[]);
            $receipts=$this->receipts??ClosingCancellationEvidence::receipts();
            $rows=[];$issues=[];$coverageGap=false;
            $names=$policyPeriod?PolicySalesSnapshot::channels($this->db,$company,$user,$from,$to):CustomerMarketplaces::activeNames($this->db,$company);
            foreach($names as $channel){
                if(!MarketplaceVisibility::visible($channel))continue;
                try{
                    $provider=MarketplaceSalesSummary::REPORT_PROVIDERS[$channel]??'';
                    $evidence=!$policyPeriod&&in_array($provider,['idefix','trendyol','n11'],true)?new ClosingCancellationEvidence($company,$receipts):null;
                    $data=(new SalesAnalytics($this->db,$reader,$archive,$evidence,decisionCipher:$this->cipher,decisionReceipts:$receipts,manualTotals:$manual))
                        ->report($user,$company,$channel,$from,$to,0,1,$clock);
                    $result=$this->marketplace($company,$channel,$data,$archive,$start,$end);
                    if($evidence!==null&&isset($result['cancelled']))$result['customer']=$evidence->buyer($result['cancelled']);
                }catch(\Throwable $error){
                    error_log('Month closing channel read failed ('.get_class($error).')');
                    $result=['issue'=>'Satış kayıtları okunamadı.'];
                }
                $rows[]=self::project($channel,$result,$issues,$policyPeriod);
                $coverageGap=$coverageGap||!empty($result['partial']);
            }
            foreach($this->webResults($company,$start,$end,$policyPeriod?$manual:null) as $label=>$result){
                $rows[]=self::project($label,$result,$issues,$policyPeriod);
                $coverageGap=$coverageGap||!empty($result['partial']);
            }
            if(!$rows)$issues[]='Bu mağazanın rapora açık satış kanalı bulunmuyor.';
            $stats=self::totals($coverageGap?[]:$rows,true);
            $partial=in_array(null,$stats,true);
            $report=compact('month','from','to','rows','stats','issues','partial')+['admin'=>true];
            if($policyPeriod&&$includePanel)$report['manualEntries']=$entries;
            return $includePanel?$report:self::forStore($report);
        };
        try{
            return $this->db->pdo->inTransaction()?$read():$this->db->transaction($read);
        }catch(HttpError $error){
            throw $error;
        }catch(\Throwable $error){
            error_log('Month closing failed ('.get_class($error).')');
            Http::fail(503,'Ay kapanışı okunamadı. Lütfen tekrar deneyin.');
        }
    }

    /** Build both projections from a single read. Do not forward administrative fields. */
    public static function forStore(array $report):array
    {
        $rows=[];
        foreach($report['rows'] as $row){
            // Hiding operator cancellations must not convert a cancelled test into a sale.
            if(($row['testOnly']??false)===true){
                $row['orders']=$row['gross']=0;
            }
            $revenue=isset($row['gross'],$row['returned'],$row['customer'])
                ?self::amount($row['gross']-$row['returned']-$row['customer']):null;
            $rows[]=['channel'=>$row['channel'],'orders'=>$row['orders'],'gross'=>$row['gross'],
                'returned'=>$row['returned'],'customer'=>$row['customer'],'revenue'=>$revenue];
        }
        $stats=self::totals(($report['stats']['orders']??null)===null?[]:$rows,false);
        $partial=in_array(null,$stats,true);
        return ['admin'=>false,'rows'=>$rows,'stats'=>$stats,'partial'=>$partial,
            'month'=>$report['month'],'from'=>$report['from'],'to'=>$report['to'],
            'issues'=>$partial?['Bazı kayıtların doğrulanması bekleniyor.']:[]]
            +array_intersect_key($report,['store'=>true]);
    }

    private static function amount(mixed $value):?int
    {
        return is_int($value)&&$value>=0&&$value<=self::MAX_SAFE_INTEGER?$value:null;
    }

    private function marketplace(int $company,string $channel,array $data,HistoricalSalesArchive $archive,DateTimeImmutable $start,DateTimeImmutable $end):array
    {
        if(empty($data['available']))return ['issue'=>'Bu dönem için doğrulanmış aktarım yok.'];
        $totals=$data['totals'];
        $orders=self::amount($totals['orders']??null);
        $gross=self::amount($totals['turnoverCents']??null);
        $cancelled=self::amount($totals['cancelledTurnoverCents']??null);
        $returned=($data['refundsVerified']??false)===true?self::amount($totals['returnCents']??null):null;
        $asOf=new DateTimeImmutable($data['asOf']);
        $partial=!empty($data['partialHistory'])||$asOf->setTimezone($end->getTimezone())->format('Y-m-d')<$end->format('Y-m-d');
        $manualOnly=!empty($data['salesPolicy'])&&$gross!==null&&$gross<=($totals['panelCancellationCents']??0);
        if($orders===null||($orders===0&&($partial||$cancelled!==0||($gross!==0&&!$manualOnly)))){
            return ['issue'=>'Dönemin sipariş kapsamı doğrulanamadı.'];
        }
        if($orders===0&&empty($data['salesPolicy']))$returned=0;
        $issue=$partial?'Dönemin yalnızca aktarılan kısmı gösteriliyor.':'';
        $customer=$panel=$cancelled===null?null:0;
        $platform=0;
        if(($data['salesPolicy']??false)===true){
            $panel=self::amount($totals['panelCancellationCents']??null);
            $customer=$cancelled;
            if(!empty($data['unresolvedCancellationCents'])){
                $issue=trim($issue.' Talep kaydı bulunmayan iptaller otomatik düşülmedi.');
            }
            return compact('orders','gross','returned','cancelled','customer','panel','platform','issue','partial');
        }
        if($channel==='Hepsiburada'&&$cancelled>0){
            try{
                $split=$this->hepsiburadaCancellations($company,$archive,$start,min($end,$asOf),$cancelled);
                if($split!==null){
                    [$customer,$panel,$platform]=$split;
                    if($platform>0)$issue=trim($issue.' Platform kaynaklı iptaller cirodan düşülmedi.');
                }
            }catch(\Throwable $error){
                error_log('Month closing cancellation details unavailable ('.get_class($error).')');
            }
        }
        if($channel==='Pazarama'&&$cancelled>0){
            try{
                $customer=$this->pazaramaRequested($company,$start,min($end,$asOf),$cancelled)??0;
            }catch(\Throwable $error){
                error_log('Pazarama cancellation details unavailable ('.get_class($error).')');
            }
        }
        if($channel===DirectMarketplaceTransfers::LABELS['amazontr']&&$cancelled>0&&!$partial){
            try{
                $requests=DirectMarketplaceHealth::requestSnapshot($this->db,$company,'amazontr');
                $state=DirectOrderSales::state($this->db,$company,'amazontr');
                if(!empty($requests['items'])&&isset($state['startDate'])&&new DateTimeImmutable($state['startDate'])<=$start){
                    $ordersFeed=DirectOrderSales::rows($this->db,$company,'amazontr',
                        $start->modify('-1 day')->format('Y-m-d'),$end->modify('+1 day')->format('Y-m-d'));
                    $customer=self::amazonRequested($requests['items'],$ordersFeed,$start,min($end,$asOf),$cancelled)??0;
                }
            }catch(\Throwable $error){
                error_log('Amazon cancellation details unavailable ('.get_class($error).')');
            }
        }
        return compact('orders','gross','returned','cancelled','customer','panel','platform','issue','partial');
    }

    /** Match observed request 18 and a final cancellation on the same order and line. */
    private function pazaramaRequested(int $company,DateTimeImmutable $start,DateTimeImmutable $end,int $total):?int
    {
        $row=$this->db->one('SELECT payload FROM records WHERE company_id=? AND kind=?',[$company,'sync_pazarama']);
        $state=json_decode($row['payload']??'{}',true,32,JSON_THROW_ON_ERROR);
        if(empty($state['startDate'])||empty($state['watermark'])||isset($state['scanEnd']))return null;
        $start=max($start,new DateTimeImmutable($state['startDate']));
        $end=min($end,new DateTimeImmutable($state['watermark']));
        $sales=[];$sum=0;
        foreach($this->db->run('SELECT payload FROM records WHERE company_id=? AND kind=?',[$company,'order_pazarama']) as $record){
            $order=json_decode($record['payload'],true,64,JSON_THROW_ON_ERROR);
            if(empty($order['cancelCents'])||empty($order['orders']))continue;
            $at=new DateTimeImmutable($order['createdAt']);
            if($at<$start||$at>$end)continue;
            $id=PazaramaSalesMapper::id($order['externalId']);
            if(isset($sales[$id]))return null;
            $lineSum=0;
            foreach($order['products'] as $item){
                if(($item['cancelCents']??null)===0)continue;
                $line=PazaramaSalesMapper::id($item['lineId']);
                if(isset($sales[$id][$line])||!self::amount($item['cancelCents']??null)
                    ||$item['cancelCents']!==$item['grossCents']||$item['returnCents']!==0)return null;
                $sales[$id][$line]=[$item['quantity'],$item['cancelCents']];
                $lineSum+=$item['cancelCents'];
            }
            if($lineSum!==$order['cancelCents'])return null;
            $sum+=$lineSum;
        }
        // Only matched live lines contribute to the buyer deduction.
        if($sum>$total)return null;
        $matched=0;
        $cipher=$this->cipher??=new DeliveryCipher(dirname(__DIR__).'/storage/backup.key');
        foreach(array_chunk(array_keys($sales),100) as $ids){
            $marks=implode(',',array_fill(0,count($ids),'?'));
            $deliveries=$this->db->run("SELECT external_id,payload FROM delivery_orders
                WHERE company_id=? AND provider=? AND external_id IN ($marks)",[$company,'Pazarama',...$ids]);
            foreach($deliveries as $delivery){
                $id=PazaramaSalesMapper::id($delivery['external_id']);
                if(!isset($sales[$id]))continue;
                try{
                    $value=$cipher->open($company,'order:Pazarama:'.$delivery['external_id'],$delivery['payload']);
                }catch(\Throwable $error){
                    error_log('Pazarama line evidence unavailable ('.get_class($error).')');
                    continue;
                }
                if(($value['provider']??null)!=='Pazarama'||strtolower($value['externalId']??'')!==$id)continue;
                $requested=array_fill_keys(array_map('strtolower',$value['cancellationRequestHistory']??[]),true);
                $seen=[];$confirmed=[];
                foreach($value['details']['products']??[] as $item){
                    $line=strtolower($item['lineId']??'');
                    if(isset($seen[$line])){unset($confirmed[$line]);continue;}
                    $seen[$line]=true;
                    if(!isset($sales[$id][$line]))continue;
                    [$quantity,$amount]=$sales[$id][$line];
                    // An unsupplied item (13) does not prove that a previous request was accepted.
                    if(isset($requested[$line])&&(string)($item['status']??'')==='6'
                        &&($item['quantity']??null)===$quantity&&($item['cancelledQuantity']??null)===$quantity){
                        $confirmed[$line]=$amount;
                    }
                }
                $matched+=array_sum($confirmed);
                unset($sales[$id]);
            }
        }
        return $matched;
    }

    /** A generic executed status cannot prove who requested or performed the cancellation. */
    private static function amazonRequested(array $requests,iterable $orders,DateTimeImmutable $start,DateTimeImmutable $end,int $total):?int
    {
        $lines=[];
        foreach($requests as $item){
            if(($item['kind']??null)!=='cancellation')continue;
            $order=$item['orderNumber']??'';$line=$item['lineId']??'';
            if($order===''||$line===''||($item['id']??null)!==$order.':'.$line)continue;
            $event=$item['cancellation']??[];
            $actor=$event['cancellationExecution']['cancelledBy']??null;
            $approved=($item['status']??null)==='executed'
                &&($actor==='BUYER'||($actor==='MERCHANT'&&($event['cancellationRequest']['requester']??null)==='BUYER'));
            $lines[$order][$line]=($lines[$order][$line]??true)&&$approved;
        }
        if(!$lines)return null;
        // The order-only projection has no per-line prices. All lines must have the same proof.
        $sum=0;$matched=0;
        foreach($orders as $row){
            $order=json_decode($row['payload'],true,64,JSON_THROW_ON_ERROR);
            $at=new DateTimeImmutable($order['createdAt']);
            if($at<$start||$at>$end||($order['cancelCents']??null)===0)continue;
            $number=$order['externalId'];
            if(!isset($order['cancelCents']))return null;
            $sum+=$order['cancelCents'];
            if(!isset($lines[$number])||empty($order['products'])
                ||$order['cancelCents']!==$order['grossCents']||$order['state']!=='CANCELED')continue;
            $proof=$lines[$number];
            unset($lines[$number]);
            foreach($order['products'] as $product){
                $line=$product['lineId'];
                if(empty($proof[$line])||$product['cancelledQuantity']!==$product['quantity'])continue 2;
                unset($proof[$line]);
            }
            if(!$proof)$matched+=$order['cancelCents'];
        }
        return $sum===$total&&$matched>0?$matched:null;
    }

    /** Reconcile line evidence with the exact archive/live boundary used by SalesAnalytics. */
    private function hepsiburadaCancellations(int $company,HistoricalSalesArchive $archive,DateTimeImmutable $start,DateTimeImmutable $end,int $total):?array
    {
        $row=$this->db->one('SELECT payload FROM records WHERE company_id=? AND kind=?',[$company,'sync_hepsiburada']);
        $state=HepsiburadaSalesOrders::reportingState($row?json_decode($row['payload'],true,32,JSON_THROW_ON_ERROR):[]);
        $live=null;
        if(!empty($state['startDate'])&&!empty($state['watermark'])&&!isset($state['scanEnd'])){
            $since=new DateTimeImmutable($state['startDate']);
            if($since<=$end&&new DateTimeImmutable($state['watermark'])>=$start)$live=$since;
        }
        $seen=[];$checked=0;$merchant=0;$customer=0;$platform=0;
        $collect=static function(array $order)use(&$seen,&$checked,&$merchant,&$customer,&$platform):bool{
            if(($order['orders']??0)===0||($order['cancelCents']??0)===0)return true;
            $checked+=$order['cancelCents'];
            $sum=0;$sellerAmount=0;$customerAmount=0;$platformAmount=0;
            foreach($order['products']??[] as $line){
                $amount=self::amount($line['cancelCents']??null);
                if(!$amount||empty($order['externalId'])||empty($line['lineId']))continue;
                $key=$order['externalId'].':'.$line['lineId'];
                if(isset($seen[$key]))return false;
                $seen[$key]=true;
                $source=$line['sourceStatus']??'';
                if($source==='CancelledByMerchant')$sellerAmount+=$amount;
                if($source==='CancelledByCustomer')$customerAmount+=$amount;
                if($source==='CancelledBySap')$platformAmount+=$amount;
                $sum+=$amount;
            }
            if($sum<=$order['cancelCents']){
                $merchant+=$sellerAmount;
                $customer+=$customerAmount;
                $platform+=$platformAmount;
            }
            return true;
        };
        if(!$live||$start<$live){
            $snapshot=$archive->snapshot($company,'hepsiburada',$start,$end);
            foreach($snapshot['orders']??[] as $order){
                $at=new DateTimeImmutable($order['createdAt']);
                if($at<$start||$at>$end||$at<$snapshot['from']||$at>=$snapshot['untilExclusive']||($live&&$at>=$live))continue;
                if(!$collect($order))return null;
            }
        }
        if($live)foreach((new HepsiburadaSalesOrders($this->db))->rows($company) as $row){
            $order=json_decode($row['payload'],true,64,JSON_THROW_ON_ERROR);
            if(($order['cancelCents']??0)===0)continue;
            $at=new DateTimeImmutable($order['createdAt']);
            if($at>=$start&&$at>=$live&&$at<=$end&&!$collect($order))return null;
        }
        return $checked===$total?[$customer,$merchant,$platform]:null;
    }

    /** Checkout cancellation is only possible before payment. Only a paid order can be returned. */
    private function checkout(int $company,array $keys,DateTimeImmutable $start,DateTimeImmutable $end):array
    {
        $marks=implode(',',array_fill(0,count($keys),'?'));
        $row=$this->db->one("SELECT COUNT(*) AS orders,COALESCE(SUM(w.total_cents),0) AS gross,
            COALESCE(SUM(CASE WHEN w.status='returned' THEN w.total_cents ELSE 0 END),0) AS returned
            FROM website_orders w JOIN website_projects p ON p.project_key=w.project_key
            WHERE p.company_id=? AND w.project_key IN ($marks) AND w.status IN ('paid','returned')
            AND w.created>=? AND w.created<=?",[$company,...$keys,gmdate('c',$start->getTimestamp()),gmdate('c',$end->getTimestamp())]);
        return ['orders'=>(int)$row['orders'],'gross'=>(int)$row['gross'],'returned'=>(int)$row['returned'],
            'customer'=>0,'panel'=>0,'cancelled'=>0];
    }

    /** Read the paid checkout stream once for the entire reporting interval. */
    private function webPeriod(int $company,array $keys,DateTimeImmutable $start,DateTimeImmutable $end):array
    {
        $marks=implode(',',array_fill(0,count($keys),'?'));
        $rows=$this->db->run("SELECT w.created,w.total_cents,w.status FROM website_orders w
            JOIN website_projects p ON p.project_key=w.project_key
            WHERE p.company_id=? AND w.project_key IN ($marks) AND w.status IN ('paid','returned')
            AND w.created>=? AND w.created<=?",[$company,...$keys,gmdate('c',$start->getTimestamp()),gmdate('c',$end->getTimestamp())]);
        $orders=$gross=$returned=0;
        $days=[];
        foreach($rows as $row){
            $amount=(int)$row['total_cents'];
            ++$orders;
            $gross+=$amount;
            if($row['status']==='returned')$returned+=$amount;
            self::webDay($days,SalesCalendar::day($row['created']),$amount);
        }
        return compact('orders','gross','returned','days')+['customer'=>0,'panel'=>0,'cancelled'=>0];
    }

    private static function webDay(array &$days,string $day,int $amount):void
    {
        $days[$day]??=['gross'=>0,'orders'=>0];
        $days[$day]['gross']+=$amount;
        ++$days[$day]['orders'];
    }

    /** Resolve the same paid order keys used for the aggregate. Never count unpaid checkouts. */
    private function matchCheckout(ManualSalesTotals $manual,string $label,int $company,array $keys,DateTimeImmutable $start,DateTimeImmutable $end):void
    {
        $marks=implode(',',array_fill(0,count($keys),'?'));
        $rows=$this->db->run("SELECT w.created,w.order_key,w.total_cents FROM website_orders w JOIN website_projects p ON p.project_key=w.project_key
            WHERE p.company_id=? AND w.project_key IN ($marks) AND w.status IN ('paid','returned')
            AND w.created>=? AND w.created<=?",[$company,...$keys,gmdate('c',$start->getTimestamp()),gmdate('c',$end->getTimestamp())]);
        foreach($rows as $row){
            $month=substr(SalesCalendar::day($row['created']),0,7);
            // Orders display the OG- prefix. Older ledger entries may contain the raw checkout key.
            foreach([$row['order_key'],'OG-'.$row['order_key']] as $reference){
                $manual->observe($label,$month,$reference,(int)$row['total_cents']);
            }
        }
    }

    /** Shared local Vizyona summary. The customer projection below permits only public totals. */
    private function vizyonaWeb(int $company,DateTimeImmutable $start,DateTimeImmutable $end,?ManualSalesTotals $manual):?array
    {
        if($company!==1||(new UpcomingPayoutStore($this->db))->pilot()!==$company)return null;
        $sync=new VizyonaWebSync($this->db,dirname(__DIR__).'/storage');
        try{
            $health=$sync->health();
            if(!$health['configured'])return null;
            $source=$sync->history($company);
            $result=self::webHistory($source,$health,$start,$end,$manual);
            return $manual===null?$result:self::requestedWeb($result,$manual,'Vizyona Web',$start->format('Y-m-d'),$end->format('Y-m-d'));
        }catch(\Throwable $error){
            error_log('Web history unavailable ('.get_class($error).')');
            return ['issue'=>'Web siparişleri okunamadı.'];
        }
    }

    /** Group readable projects once per channel. Both reports use the same order matching and cutoff. */
    private function webResults(int $company,DateTimeImmutable $start,DateTimeImmutable $end,?ManualSalesTotals $manual):\Generator
    {
        $result=$this->vizyonaWeb($company,$start,$end,$manual);
        if($result!==null)yield 'Vizyona Web'=>$result;
        $sites=[];
        foreach(WebsiteCommonOrders::projects($this->db,$company) as $key){
            $label=FiestaWebOrders::matches($company,$key)?FiestaWebOrders::LABEL:WebsiteCommonOrders::LABEL;
            $sites[$label][]=$key;
        }
        $from=$start->format('Y-m-d');$to=$end->format('Y-m-d');
        foreach($sites as $label=>$keys){
            try{
                $result=$manual===null?$this->checkout($company,$keys,$start,$end):$this->webPeriod($company,$keys,$start,$end);
                if($manual!==null){
                    if($manual->amount($label,$from,$to)>0)$this->matchCheckout($manual,$label,$company,$keys,
                        $start->modify('first day of this month')->setTime(0,0),$end->modify('last day of this month')->setTime(23,59,59));
                    $result=self::requestedWeb($result,$manual,$label,$from,$to);
                }
            }catch(\Throwable $error){
                error_log('Website checkout unavailable ('.get_class($error).')');
                $result=['issue'=>'Web siparişleri okunamadı.'];
            }
            yield $label=>$result;
        }
    }

    /** Financial reporting only. No checkout identifiers, addresses or manual notes. */
    public function webPeriods(int $company,DateTimeImmutable $start,DateTimeImmutable $end,ManualSalesTotals $manual):\Generator
    {
        if($start->format('Y-m-d')<SalesPolicy::START)throw new \InvalidArgumentException('Invalid reporting period');
        yield from $this->webResults($company,$start,$end,$manual);
    }

    /** Only customer-safe aggregates leave this projection. */
    public function customerWebRows(int $company,DateTimeImmutable $start,DateTimeImmutable $end,ManualSalesTotals $manual):\Generator
    {
        foreach($this->webResults($company,$start,$end,$manual) as $label=>$result){
            $issues=[];
            $row=self::project($label,$result,$issues,true);
            $available=isset($row['orders'],$row['gross'],$row['revenue']);
            $partial=!empty($result['partial']);
            yield ['channel'=>$label,'state'=>!$available?'unavailable':($partial?'partial':'complete'),
                'message'=>!$available?'Veri bekleniyor':($partial?'Eksik tarih kapsamı':'Aktarılmış kayıtlar doğrulandı'),
                'orders'=>$row['orders'],'policyGrossCents'=>$row['gross'],
                'policyAdjustmentCents'=>$available?$row['gross']-$row['revenue']:null,'policyRevenueCents'=>$row['revenue']];
        }
    }

    private static function webHistory(array $source,array $health,DateTimeImmutable $start,DateTimeImmutable $end,?ManualSalesTotals $manual=null):array
    {
        $orders=$gross=$returned=0;
        $days=[];
        $incomplete=false;
        foreach($source['rows'] as $row){
            $at=new DateTimeImmutable($row['date']);
            if($manual!==null&&in_array($row['status'],['approved','completed','returned'],true)){
                $manual->observe('Vizyona Web',substr(SalesCalendar::day($row['date']),0,7),($row['orderNo']??'')?:$row['externalId'],$row['totalCents']);
            }
            if($at<$start||$at>$end)continue;
            if($row['status']==='unknown')$incomplete=true;
            if(!in_array($row['status'],['approved','completed','returned'],true))continue;
            $orders++;
            $gross+=$row['totalCents'];
            if($manual!==null)self::webDay($days,SalesCalendar::day($row['date']),$row['totalCents']);
            if($row['status']==='returned')$returned+=$row['totalCents'];
        }
        $partial=$incomplete||$health['sourceState']==='unavailable'||empty($source['checkedAt']);
        if(!$orders&&$partial)return ['issue'=>'Web siparişi aktarımı bekleniyor.'];
        $issue=$partial?'Yalnız doğrulanmış web siparişleri dahil edildi.':'';
        return ($manual===null?[]:compact('days'))+compact('orders','gross','returned','issue','partial')+['customer'=>0,'panel'=>0,'cancelled'=>0];
    }

    /** Both web feeds expose order status, with no independent buyer request. */
    private static function requestedWeb(array $source,ManualSalesTotals $manual,string $label,string $from,string $to):array
    {
        if(!isset($source['cancelled']))return $source;
        if(!empty($source['returned']))$source['issue']=trim(($source['issue']??'').' Talep kaydı bulunmayan iadeler düşülmedi.');
        $source['returned']=$source['customer']=0;
        $source['gross']+=$manual->missing($label,$from,$to);
        $source['panel']=$manual->amount($label,$from,$to);
        return $source;
    }

    private static function project(string $channel,array $source,array &$issues,bool $manualPeriod):array
    {
        $orders=self::amount($source['orders']??null);
        $gross=self::amount($source['gross']??null);
        $returned=self::amount($source['returned']??null);
        $customer=self::amount($source['customer']??null);
        $merchant=self::amount($source['panel']??null);
        $platform=self::amount($source['platform']??0);
        $cancelled=self::amount($source['cancelled']??null);
        // Only historical reports deduct the residual. New panel values are manually recorded for reference.
        $panel=$unclassified=null;
        if($manualPeriod){
            $panel=$merchant;
            $unclassified=isset($panel)?0:null;
        }elseif(isset($cancelled,$customer,$merchant,$platform)&&$customer+$merchant+$platform<=$cancelled){
            $panel=$cancelled-$customer-$platform;
            $unclassified=0; // No unallocated balance for clients using the previous report contract.
        }
        $revenue=null;
        $notes=[];
        if(!empty($source['issue']))$notes[]=$source['issue'];
        if($orders===null){
            $notes[]='Genel toplam doğrulanamadı.';
        }else{
            if($gross===null)$notes[]='Satış tutarı doğrulanamadı.';
            if($returned===null)$notes[]='İade tutarı doğrulanamadı.';
            if($cancelled===null)$notes[]='İptal tutarı doğrulanamadı.';
            elseif($panel===null){
                $notes[]='İptal dağılımı doğrulanamadı.';
                $customer=null;
            }
            if(isset($gross,$returned,$cancelled)&&$returned+$cancelled>$gross){
                $notes[]='İade ile iptal tutarları satışla uyuşmuyor.';
                $customer=$panel=$unclassified=null;
            }elseif(isset($gross,$returned,$customer,$panel)){
                $revenue=self::amount($gross-$returned-$customer-($manualPeriod?0:$panel));
            }
        }
        if($notes)$issues[]=$channel.' · '.implode(' ',$notes);
        return compact('channel','orders','gross','returned','customer','panel','unclassified','revenue');
    }

    private static function totals(array $rows,bool $includePanel):array
    {
        $keys=['orders','gross','returned','customer','revenue'];
        if($includePanel)array_push($keys,'panel','unclassified');
        $stats=array_fill_keys($keys,$rows?0:null);
        foreach($rows as $row)foreach($keys as $key){
            $stats[$key]=isset($stats[$key],$row[$key])?self::amount($stats[$key]+$row[$key]):null;
        }
        return $stats;
    }
}

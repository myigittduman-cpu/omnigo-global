<?php
declare(strict_types=1);
namespace Omnigo;

final class Repository
{
    public const CHANNELS = ['Hepsiburada','n11','idefix','PTT AVM','Pazarama','Koçtaş','Teknosa','Trendyol'];
    public function __construct(private Database $db,private ?UndeliveredSalesReader $salesProjection=null,private ?DeliveryCipher $deliveryCipher=null,private ?string $closingDirectory=null) {}
    public function createCompany(string $name,?array $marketplaces=null): int
    {
        // Onboarding and initial setup already own the surrounding transaction.
        $create=fn():int=>$this->insertCompany($name,$marketplaces);
        return $this->db->pdo->inTransaction()?$create():TransactionRetry::run($this->db,$create);
    }
    private function insertCompany(string $name,?array $marketplaces): int
    {
        $this->db->run('INSERT INTO companies(name) VALUES(?)', [$name]);
        $id = $this->db->insertId();
        foreach ($marketplaces??self::CHANNELS as $channel) {
            $value = ['name'=>$channel,'status'=>'active','storeName'=>'','connection'=>'not_connected',...($marketplaces===null?[]:['selected'=>true])];
            $this->db->run('INSERT INTO records(company_id,kind,payload,updated) VALUES(?,?,?,?)', [$id,'channels',json_encode($value,JSON_UNESCAPED_UNICODE),gmdate('c')]);
        }
        if(!PortalCompanies::isProbe($name))WebsiteWorkspaceProvisioning::ensure($this->db,$id);
        return $id;
    }
    public function records(int $company, string $kind, array $user): array
    {
        $order = $kind === 'channels' ? 'ASC' : 'DESC';
        $rows = $this->db->all('SELECT * FROM records WHERE company_id=? AND kind=? ORDER BY id '.$order, [$company,$kind]);
        $result = [];
        foreach ($rows as $row) {
            $value = json_decode($row['payload'],true,32,JSON_THROW_ON_ERROR);
            if($kind==='payments'&&(!empty($value['integration'])||!empty($value['archivedAt'])))continue;
            if ($user['role'] !== 'admin' && (($kind === 'tasks' && $value['visibility'] !== 'client') || ($kind === 'reports' && $value['status'] !== 'published'))) continue;
            $result[] = [...$value, 'id'=>(int)$row['id'],'version'=>(int)$row['version'],'updated'=>$row['updated']];
        }
        if ($kind === 'channels') {
            // Existing company records retain their IDs; presentation order is shared by all consumers.
            $ranks = array_flip(self::CHANNELS);
            usort($result,fn($a,$b)=>($ranks[$a['name']]??PHP_INT_MAX)<=>($ranks[$b['name']]??PHP_INT_MAX));
        }
        if($kind==='payments')$result=array_map([PaymentPolicy::class,'decorate'],$result);
        return $result;
    }
    public function save(array $user, int $company, string $kind, array $data, ?int $id): array
    {
        if($kind==='payments')Security::admin($user);
        if($user['role']!=='admin'){
            if(!in_array($kind,['tasks','reports'],true))Security::admin($user);
            (new CustomerPermissions($this->db,$company))->require($user,$kind,$id?'edit':'create');
            if($kind==='tasks')$data['visibility']='client';
            if($kind==='reports')$data['status']='published';
        }
        $value = Validation::record($kind,$data);
        $manualForecast = $kind === 'payments' && $id === null && $value['source'] === UpcomingManualPayout::SOURCE;
        $save = function() use($user,$company,$kind,$data,$id,$value,$manualForecast) {
            // Serialise writes per company, including duplicate period checks.
            if ($manualForecast && !$this->db->mysql()) $this->db->run('UPDATE records SET version=version WHERE 1=0');
            $this->db->one('SELECT id FROM companies WHERE id=?'.$this->db->lock(),[$company]);
            if ($kind==='payments' && $id===null && $value['status']==='pending'
                && !UpcomingManualPayout::forecastChannels($this->db,$company,[$value['channel']])) {
                Http::fail(409,'Bu pazaryerinin beklenen hakedişi otomatik alınıyor.');
            }
            if ($manualForecast && ($record=UpcomingManualPayout::existing($this->db,$this,$user,$company,$value))) {
                if ($record['source'] === $value['source'] && $record['expectedCents'] === $value['expectedCents']) return $record;
                $id = $record['id'];
                $data['version'] = $record['version'];
                $value = [...$value,...array_intersect_key($record,array_flip(['periodStart','periodEnd','reference','notes','taxBasis','details']))];
            }
            if($user['role']!=='admin')(new CustomerPermissions($this->db,$company))->require($user,$kind,$id?'edit':'create');
            $existing = $id ? $this->db->one('SELECT * FROM records WHERE id=? AND company_id=? AND kind=?',[$id,$company,$kind]) : null;
            if ($id && !$existing) Http::fail(404,'Kayıt bulunamadı.');
            if($existing&&$user['role']!=='admin'){
                $prior=json_decode($existing['payload'],true);
                if(($kind==='tasks'&&($prior['visibility']??'')!=='client')||($kind==='reports'&&($prior['status']??'')!=='published'))Http::fail(403,'Bu kaydı düzenleme yetkiniz yok.');
            }
            if ($existing && ($data['version']??null) !== (int)$existing['version']) Http::fail(409,'Bu kayıt başka bir işlemde değişti. Sayfayı yenileyin.');
            if($existing&&$kind==='payments'){
                $previous=json_decode($existing['payload'],true,32,JSON_THROW_ON_ERROR);
                if ($value['status']==='pending' && ($previous['status']!=='pending' || $previous['channel']!==$value['channel'])
                    && !UpcomingManualPayout::forecastChannels($this->db,$company,[$value['channel']])) {
                    Http::fail(409,'Bu pazaryerinin beklenen hakedişi otomatik alınıyor.');
                }
                if(!empty($previous['integration'])||!empty($previous['archivedAt']))Http::fail(409,'Bu hakediş arşivdedir. Yeni bir manuel hakediş ekleyin.');
                $value=PaymentApproval::afterCorrection($previous,$value,($data['correctApproved']??false)===true);
                if(isset($previous['upcomingReceiptSource']))$value['upcomingReceiptSource']=$previous['upcomingReceiptSource'];
            }
            if ($existing && $kind==='sales' && in_array(json_decode($existing['payload'],true)['integration']??null,['koctas','n11','pazarama','hepsiburada'],true)) Http::fail(409,'Bu satış özeti pazaryeri API üzerinden güncellenir.');
            $channels = $this->records($company,'channels',['role'=>'admin']);
            if ($kind === 'channels') {
                if($existing)$value=[...array_intersect_key(json_decode($existing['payload'],true),array_flip(['selected','hidden'])),...$value];
                foreach ($channels as $channel) if ($channel['name'] === $value['name'] && $channel['id'] !== $id) Http::fail(409,'Bu pazaryeri zaten tanımlı.');
                if ($existing && json_decode($existing['payload'],true)['name'] !== $value['name']) Http::fail(400,'Pazaryeri adı değiştirilemez.');
            }
            if($kind==='payments'){
                if(!$manualForecast&&($previous['channel']??null)!==$value['channel']
                    &&!in_array($value['channel'],UpcomingManualPayout::channels($this->db,$company,$channels),true)){
                    Http::fail(403,'Bu pazaryeri mağazada etkin değil.');
                }
            }
            if (in_array($kind,['sales','tasks'],true) && !($kind==='tasks' && $value['channel']==='Tüm kanallar') && !in_array($value['channel'],array_column($channels,'name'),true)) Http::fail(400,'Firma için tanımlanmış bir pazaryeri seçin.');
            if ($kind === 'sales') foreach ($this->records($company,$kind,['role'=>'admin']) as $sale) {
                if ($sale['channel']===$value['channel'] && $sale['month']===$value['month'] && $sale['id']!==$id) Http::fail(409,'Bu kanal ve ay için satış özeti zaten var.');
            }
            $updated = gmdate('c');
            $payload = json_encode($value,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
            if ($existing) $this->db->run('UPDATE records SET payload=?,updated=?,version=version+1 WHERE id=?',[$payload,$updated,$id]);
            else {
                $this->db->run('INSERT INTO records(company_id,kind,payload,updated) VALUES(?,?,?,?)',[$company,$kind,$payload,$updated]);
                $id = $this->db->insertId();
            }
            $this->db->run('INSERT INTO audit(user_id,company_id,action,record_id,before_value,after_value,created) VALUES(?,?,?,?,?,?,?)',[$user['id'],$company,$existing?'Güncellendi':'Eklendi',$id,$existing['payload']??null,$payload,$updated]);
            if($kind==='payments')CustomerServiceNotifications::payment($this->db,$user,$company,(int)$id,$this->db->insertId(),$existing!==null,channel:$value['channel']);
            if($kind==='payments'&&UpcomingPayoutReviewStore::available($this->db)) {
                (new UpcomingPayoutReviewService($this->db))->observe($company);
            }
            return [...$value,'id'=>$id,'version'=>$existing?(int)$existing['version']+1:1,'updated'=>$updated];
        };
        return $manualForecast ? TransactionRetry::run($this->db,$save) : $this->db->transaction($save);
    }
    public function dashboard(array $user, int $company, string $month, ?array $range=null, bool $shopify=false): array
    {
        if(!$this->db->pdo->inTransaction())return $this->db->transaction(fn()=>$this->dashboard($user,$company,$month,$range,$shopify));
        $result = ['company'=>CustomerBranding::read($this->db,$company,$user),'modules'=>CustomerModules::read($this->db,$company),'deliveryCities'=>CustomerCities::read($this->db,$company),'shippingScope'=>CustomerShippingScope::read((new CustomerManagement($this->db))->profile($company,true))];
        foreach (Validation::KINDS as $kind) {
            if($shopify&&$kind==='channels'){
                $result['channels']=ShopifyPageScope::salesChannels($this->db,$company,$user);
                continue;
            }
            $field=$kind==='channels'?'name':'channel';
            $rows=MarketplaceVisibility::rows($this->records($company,$kind,$user),$field);
            $result[$kind]=ShopifyPageScope::rows($rows,$field,$shopify);
        }
        $historyChannels=$shopify?array_values(array_filter($result['channels'],static fn(array $row):bool=>!empty($row['historical'])))
            :CustomerMarketplaces::historyChannels($this->db,$company,$result['channels'],$result['sales']);
        if($shopify&&$historyChannels)$result['channels']=[];
        // A legacy placeholder does not enable a marketplace or revive its old figures.
        $unselected=array_column(array_filter($result['channels'],fn($row)=>!CustomerMarketplaces::available($row)),'name');
        $result['channels']=array_values(array_filter($result['channels'],[CustomerMarketplaces::class,'available']));
        foreach(['sales','payments','tasks','reports'] as $kind)$result[$kind]=array_values(array_filter($result[$kind],fn($row)=>!in_array($row['channel']??'',$unselected,true)));
        if(!$shopify)$result['channels']=IntegrationRoutes::channels($this->db,$company,$result['channels']);
        $health=$shopify?[]:(new IntegrationHealthSnapshot($this->db))->badges($company);
        foreach($result['channels'] as &$channel)$channel['health']=$health[$channel['name']]??null;
        unset($channel);
        if ($user['role'] !== 'admin') {
            $result['channels'] = array_values(array_filter($result['channels'],fn($r)=>$r['status']==='active'));
            $active = array_column([...$result['channels'],...$historyChannels],'name');
            $result['sales'] = array_values(array_filter($result['sales'],fn($r)=>in_array($r['channel'],$active,true)));
            $result['tasks'] = array_values(array_filter($result['tasks'],fn($r)=>in_array($r['status'],['planned','running'],true) && ($r['channel']==='Tüm kanallar'||in_array($r['channel'],$active,true))));
            // Company-scoped receipts and receivables share the same totals in both portals.
            $result['payments'] = array_values(array_filter($result['payments'],fn($r)=>in_array($r['status'],['pending','sent','paid'],true)));
        }
        $projection=$this->salesProjection??new UndeliveredSalesReader($this->db);
        $reportChannels=[...$result['channels'],...$historyChannels];
        if(!$shopify)$reportChannels=CustomerMarketplaces::salesChannels($this->db,$company,$reportChannels);
        $allPayments=$result['payments'];
        $clock=new \DateTimeImmutable('now',new \DateTimeZone('Europe/Istanbul'));
        $protected=$user['role']==='client'&&(new CustomerPermissions($this->db,$company))->protectsLifecycle($user,$clock->format('Y-m-d'));
        $archive=new HistoricalSalesArchive($this->db);
        $today=$clock->format('Y-m-d');
        $historyStart=ReportPeriod::historyStart($this->db,$company,$reportChannels,$today,$archive);
        if($range!==null){
            unset($range['history']);
            if($range['from']===$historyStart&&$range['to']===$today)$range['history']=true;
            ReportPeriod::range($range['from'],$range['to'],!empty($range['history']));
        }
        $closedPeriod=false;
        $result['marketplaceSales']=(new MarketplaceSalesSummary($this->db,$projection,$archive,$this->closingDirectory))->dashboard(
            $company,$reportChannels,$month,$clock,$range,includePeriodMetrics:$user['role']==='admin',
            customerView:$user['role']!=='admin',homeMonth:!$shopify,shopify:$shopify,closedPeriod:$closedPeriod);
        // Hiding/deleting a store changes presentation and connectivity, never historical totals.
        if(!$shopify)$result['channels']=array_values(array_filter($result['channels'],CustomerMarketplaces::active(...)));
        $result['storeMarketplaces']=ShopifyPageScope::names(CustomerMarketplaces::activeNames($this->db,$company,$result['channels']),$shopify);
        unset($range['history']);
        $result['marketplaceSales']['historyStart']=$historyStart;
        $snapshotChannels=['idefix','PTT AVM','Trendyol','Shopify',...array_keys(DirectOrderSales::PROVIDERS)];
        foreach(array_unique($snapshotChannels) as $channelName){
            $sale=MarketplaceSalesSummary::idefixSale($result['marketplaceSales'],$month,$channelName);
            if(!$sale)continue;
            $result['sales']=array_values(array_filter($result['sales'],fn($row)=>$row['channel']!==$channelName||$row['month']!==$month));
            $result['sales'][]=$sale;
        }
        $result['salesToday']=SalesCalendar::today($result['sales'],includeTurnover:$protected);
        foreach($result['marketplaceSales']['channels'] as $item)if(in_array($item['channel'],$snapshotChannels,true)&&$item['available']){
            $today=$item['periods']['today'];$result['salesToday']['channels'][]=['channel'=>$item['channel'],'available'=>$today['available'],'netCents'=>$today['amountCents'],'orders'=>$today['orders'],'asOf'=>$item['asOf']]
                +array_intersect_key($today,TurnoverAmounts::ZERO);
        }
        if($range===null&&$projection->enabled($company))$result=UndeliveredSales::dashboard($result,$month);
        if($range!==null||$closedPeriod)$result['sales']=DashboardDateRange::sales($result['marketplaceSales'],$month);
        if($range!==null)$result['dateRange']=$range;
        $inRange=fn(?string $date)=>$date!==null&&$date!==''&&($range!==null?DashboardDateRange::includes($date,$range['from'],$range['to']):str_starts_with($date,$month));
        $result['sales']=array_values(array_filter($result['sales'],fn($r)=>$r['month']===$month));
        $result['reports']=array_values(array_filter($result['reports'],fn($r)=>$range!==null?($r['month']>=substr($range['from'],0,7)&&$r['month']<=substr($range['to'],0,7)):$r['month']===$month));
        foreach ($result['sales'] as &$sale) unset($sale['dailySales']);
        unset($sale);
        $result['tasks'] = array_values(array_filter($result['tasks'],fn($r)=>$inRange($r['date'])));
        $result['missingPaymentChannels']=PaymentPolicy::missing($result['payments'],array_column($result['channels'],'name'));
        $result['payments'] = array_values(array_filter($result['payments'],fn($r)=>$r['expectedDate']===''||$inRange($r['expectedDate'])||$inRange($r['paidDate'])));
        $summary = array_fill_keys(['grossCents','cancelCents','returnCents','orders','expectedCents','paidCents','sentCents','undatedCents','undatedCount'],0);
        foreach ($result['sales'] as $row) foreach (['grossCents','cancelCents','returnCents','orders'] as $key) $summary[$key]=$summary[$key]===null||$row[$key]===null?null:$summary[$key]+$row[$key];
        foreach ($result['payments'] as $row) {
            if($row['excludedFromTotals'])continue;
            if($row['status']!=='paid'&&$row['expectedDate']===''){$summary['undatedCents']+=$row['expectedCents'];$summary['undatedCount']++;}
            if ($row['status'] === 'pending' && $inRange($row['expectedDate'])) $summary['expectedCents'] += $row['expectedCents'];
            if ($row['status'] === 'sent' && $inRange($row['expectedDate'])) $summary['sentCents'] += $row['expectedCents'];
            if ($row['status'] === 'paid' && $inRange($row['paidDate'])) $summary[PaymentApproval::isApproved($row)?'paidCents':'sentCents'] += $row['actualCents'];
        }
        $summary['netCents'] = in_array(null,[$summary['grossCents'],$summary['cancelCents'],$summary['returnCents']],true)?null:$summary['grossCents']-$summary['cancelCents']-$summary['returnCents'];
        $summary['refundsVerified']=!array_filter($result['sales'],fn($sale)=>($sale['refundsVerified']??true)===false);
        $result['summary'] = $summary;
        $result=TurnoverAmounts::dashboard($result,customerView:$user['role']==='client');
        if($closedPeriod&&$user['role']==='admin')ClosingDashboard::breakdown($result);
        if(($range['from']??$month.'-01')>=SalesPolicy::START){
            $result['salesPolicy']=true;
            $customerView=$user['role']!=='admin';
            foreach($result['sales'] as &$sale){
                $sale['salesOrders']=$sale['orders'];
                SalesPolicy::decorate($sale,$customerView,$sale['refundsVerified']??true);
            }
            unset($sale);
            $result['summary']['salesOrders']=$result['summary']['orders'];
            SalesPolicy::decorate($result['summary'],$customerView,$result['summary']['refundsVerified']);
        }
        if(!$shopify&&$clock->format('Y-m-d')>=SalesPolicy::START){
            $start=$user['role']==='admin'?min($clock->format('Y-01-01'),$clock->modify('first day of last month')->format('Y-m-01')):$clock->format('Y-m-01');
            $earliest=max(SalesPolicy::START,min($range['from']??$month.'-01',$start));
            $snapshot=new PolicySalesSnapshot($this->db,$user,$company,$clock,$earliest,$archive);
            $snapshot->dashboard($result,$month,$range);
        }
        $result=CustomerDashboardAccess::filter($this->db,$user,$company,$result,$month,$shopify);
        if($closedPeriod&&$user['role']==='admin'&&empty($result['homeMonth']['unified'])&&isset($result['homeMonth']['channels'])){
            $result['homeMonth']['channels']=array_values(array_filter($result['homeMonth']['channels'],
                static fn(array $row):bool=>$row['channel']!==ClosingSales::WEB));
        }
        if(isset($result['inventoryLayout']['marketplaceChannels'])){
            $result['inventoryLayout']['marketplaceChannels']=array_values(array_intersect(
                $result['inventoryLayout']['marketplaceChannels'],$result['storeMarketplaces']));
        }
        if(!empty($result['workspaceAccess']['grants']['payments']['view'])){
            $direct=$shopify?[]:ShopifyPageScope::rows(CustomerMarketplaces::directPayoutChannels($this->db,$company),'name',false);
            $reportChannels=CustomerMarketplaces::payoutChannels([...$reportChannels,...$direct],$allPayments);
            $paymentChannels=array_column($reportChannels,'name');
            if($user['role']==='admin')$result['paymentChannels']=ShopifyPageScope::names(UpcomingManualPayout::channels($this->db,$company,$reportChannels),$shopify);
            if(isset($result['paymentChannels']))$result['forecastChannels']=UpcomingManualPayout::forecastChannels($this->db,$company,$result['paymentChannels']);
            $result['upcoming']=(new UpcomingPaymentForecast($this->db))->read($company,$allPayments,$reportChannels,$paymentChannels);
            $access=$result['workspaceAccess'];
            if($user['role']==='admin'||(!empty($access['grants']['overview']['view'])&&!isset($access['overviewSections']))){
                $result['overviewPaymentPeriods']=OverviewPaymentPeriods::summarize($allPayments,$paymentChannels,$clock);
            }
        }
        if($shopify)return $result;
        if($user['role']==='admin') {
            $inbox=new InboxRepository($this->db);
            $result['directQuestionSources']=InboxQuestionFilters::directSources($this->db,$company);
            if($inbox->ready()){
                try{$result['marketplaceQuestionsPending']=$inbox->waitingCount($company);}
                catch(\PDOException $error){error_log('Omnigo soru sayacı: '.get_class($error));}
            }
            try{$result['marketplaceRequestsPending']=(new ReturnRequestList($this->db,null,$this->deliveryCipher))->pendingCount($company);}
            catch(\Throwable $error){error_log('Omnigo talep sayacı: '.get_class($error));}
        }
        if(WebsitePortalAvailability::companyAllowed($company)){
            if(WebsitePortalAvailability::operatorAllowed($user)&&StorefrontPilot::available($this->db,$company))$result['storefrontPilot']=true;
            if(WebsitePortalAvailability::managerAllowed($company,$user)&&WebsiteAccess::available($this->db,$company))$result['websiteBuilder']=true;
        }
        if(empty($result['websiteBuilder'])&&WebsitePortalAvailability::adminWorkspace($this->db,$company,$user))$result['websiteBuilder']=true;
        return $result;
    }
}

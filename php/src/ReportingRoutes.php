<?php
declare(strict_types=1);
namespace Omnigo;

final class ReportingRoutes
{
    public function __construct(private Database $db,private Security $security) {}
    public function handle(string $path,string $method,array $user): void
    {
        if($path==='/api/admin/fiesta-history'){
            Security::admin($user);
            if(!empty($user['websiteOnly']))Http::fail(403,'Bu ekrana erişemezsiniz.');
            if($method!=='GET')Http::fail(405,'Geçmiş yalnızca görüntülenebilir.');
            $company=$this->security->company($user,$_GET['company']??null);
            header('Cache-Control: private, no-store');
            Http::json((new FiestaParasutHistory($this->db))->listing($company,$_GET));
        }
        (new FinanceOverviewRoutes($this->db,$this->security))->handle($path,$method,$user);
        if($path==='/api/payments/upcoming-receipt'&&$method==='POST'){
            Security::admin($user);$data=Http::body(2048);
            $company=$this->security->company($user,$data['company']??null);
            Http::json((new UpcomingPaymentReceipt($this->db))->approve($user,$company,$data));
        }
        if ($path==='/api/payments/upcoming-panel') {
            (new UpcomingPayoutSourceRoute($this->db))->handle($method,$user);
        }
        if ($path==='/api/payments/upcoming-adjustment' && $method==='POST') {
            Security::admin($user);
            $data=Http::body(2048);
            $company=$this->security->company($user,$data['company']??null);
            Http::json((new UpcomingPayoutAdjustment($this->db))->save($user,$company,$data));
        }
        if ($path==='/api/payments/upcoming-review' && $method==='POST') {
            Security::admin($user);
            $data=Http::body(2048);
            $company=$this->security->company($user,$data['company']??null);
            $key=$data['key']??null;$revision=$data['revision']??null;
            if (!is_string($key)||!preg_match('/^[a-f0-9]{64}$/D',$key)
                ||!is_string($revision)||!preg_match('/^[a-f0-9]{32}$/D',$revision)) {
                Http::fail(400,'Hakediş değişikliği geçersiz.');
            }
            if (!UpcomingPayoutReviewStore::available($this->db)) Http::fail(503,'Hakediş onayı şu anda kullanılamıyor.');
            if(isset($data['manual'])&&!is_bool($data['manual']))Http::fail(400,'Onay yöntemi geçersiz.');
            Http::json((new UpcomingPayoutReviewService($this->db))->approve($user,$company,$key,$revision,$data['manual']??false));
        }
        if($path==='/api/admin/month-closing/entries'){
            Security::admin($user);
            if(!empty($user['websiteOnly']))Http::fail(403,'Bu ekrana erişemezsiniz.');
            if($method!=='POST')Http::fail(405,'İşlem desteklenmiyor.');
            $this->security->csrf($user);
            $data=Http::body(8192);
            $company=$this->security->company($user,$data['companyId']??null);
            header('Cache-Control: private, no-store');
            Http::json((new ManualClosingEntries($this->db))->save($user,$company,$data));
        }
        if($path==='/api/admin/month-closing'){
            Security::admin($user);
            if(!empty($user['websiteOnly']))Http::fail(403,'Bu ekrana erişemezsiniz.');
            if($method!=='GET')Http::fail(405,'Ay kapanışı yalnızca görüntülenebilir.');
            $company=$this->security->company($user,$_GET['company']??null);
            $month=$_GET['month']??'';
            if(!is_string($month))Http::fail(400,'Geçerli bir ay seçin.');
            header('Cache-Control: private, no-store');
            $report=(new AdminMonthClosing($this->db))->report($user,$company,$month,true);
            $store=$this->db->one('SELECT name FROM companies WHERE id=?',[$company]);
            if(!$store)Http::fail(404,'Mağaza bulunamadı.');
            Http::json(['company'=>$company,'store'=>$store['name'],'manager'=>$report,
                'customer'=>AdminMonthClosing::forStore($report)]);
        }
        if($path==='/api/overview/monthly-closing'&&$method==='GET'){
            $company=$this->security->company($user,$_GET['company']??null);
            $month=$_GET['month']??'';
            if(!is_string($month))Http::fail(400,'Geçerli bir ay seçin.');
            Http::json((new MonthlyClosingReport($this->db))->report($user,$company,$month));
        }
        if($path==='/api/fiesta-web/orders'){
            if($method!=='GET')Http::fail(405,'Web siparişleri yalnızca görüntülenebilir.');
            $company=$this->security->company($user,$_GET['company']??null);
            $view=$_GET['view']??'history';
            if(!is_string($view))Http::fail(400,'Sipariş görünümünü kontrol edin.');
            $orders=new FiestaWebOrders($this->db,new DeliveryCipher(dirname(__DIR__).'/storage/backup.key'));
            header('Cache-Control: private, no-store');
            Http::json($orders->report($user,$company,$view));
        }
        if($method!=='GET')return;
        if($path==='/api/work/pending-counts')Http::fail(410,'Bu sayfa kullanımdan kaldırıldı.');
        if($path==='/api/vizyona-web/orders'){
            $company=$this->security->company($user,$_GET['company']??null);
            if($company!==1||(new UpcomingPayoutStore($this->db))->pilot()!==$company)Http::fail(404,'Mağaza bulunamadı.');
            $policy=new CustomerPermissions($this->db,$company);
            $policy->require($user,'orders');
            $amounts=($user['role']??'')==='admin'||CustomerTurnoverDisplay::canView($policy->access($user));
            $sync=new VizyonaWebSync($this->db,dirname(__DIR__).'/storage');
            $data=$sync->history($company);
            if(($_GET['view']??null)==='summary'){
                $day=(new \DateTimeImmutable('today',new \DateTimeZone('Europe/Istanbul')))->format('Y-m-d');
                $data=VizyonaWebStore::summary($data,$day,$amounts);
            }else{
                foreach($data['rows'] as &$row){
                    unset($row['externalId']);
                    if(!$amounts)$row['totalCents']=null;
                }
                unset($row);
            }
            header('Cache-Control: private, no-store');
            Http::json($sync->health()+$data);
        }
        if($path==='/api/connection-health'){
            $company=$this->security->company($user,$_GET['company']??null);
            Http::json((new ConnectionHealth($this->db))->storeReport($user,$company));
        }
        if($path==='/api/admin/connection-health') {
            Security::admin($user);$page=filter_var($_GET['page']??0,FILTER_VALIDATE_INT);
            if($page===false)Http::fail(400,'Sayfa numarası geçersiz.');
            $company=$this->security->company($user,$_GET['company']??null);
            Http::json((new ConnectionHealth($this->db))->report($user,$page,$company));
        }
        if(!in_array($path,['/api/analytics/report','/api/analytics/sales-map','/api/payments/calendar'],true))return;
        $company=$this->security->company($user,$_GET['company']??null);
        if($path==='/api/analytics/report'&&($_GET['stockInsights']??null)==='1'){
            Http::json((new ReportStockInsights($this->db))->report($user,$company));
        }
        $from=Validation::date($_GET['from']??null);$to=Validation::date($_GET['to']??null);
        $channels=in_array($path,['/api/payments/calendar','/api/analytics/sales-map'],true)
            ?[...Repository::CHANNELS,...array_values(DirectMarketplaceTransfers::LABELS)]:array_keys(MarketplaceSalesSummary::REPORT_PROVIDERS);
        $channel=Validation::choice($_GET['channel']??'all',['all',...$channels]);
        if($path==='/api/analytics/sales-map'){
            if(($_GET['scope']??null)==='overview')Http::fail(410,'Satış haritası Analiz ve Raporlar bölümüne taşındı.');
            Http::json((new SalesProvinceReport($this->db,$company))->report($user,$from,$to,$channel,allHistory:($_GET['history']??'')==='1'));
        }
        $periodStart = $path === '/api/payments/calendar' && isset($_GET['period'])
            ? ($_GET['period'] === '' ? '' : Validation::date($_GET['period'])) : null;
        $result=$path==='/api/analytics/report'
            ?(new ReportingService($this->db,new HistoricalSalesArchive($this->db)))->report($user,$company,$from,$to,$channel)
            :(new PaymentCalendar($this->db))->report($user,$company,$from,$to,$channel,true,true,periodStart:$periodStart);
        $analytics=$path==='/api/analytics/report';
        if(!$analytics&&$company===4&&$channel==='all'){
            header('Cache-Control: private, no-store');
            $result=FiestaPaytrPayouts::attach($this->db,$user,$company,$result);
        }
        Http::json(CustomerSensitiveVisibility::financial($this->db,$user,$company,$result,salesAmounts:$analytics,
            page:$analytics?'analytics':'payments'));
    }
}

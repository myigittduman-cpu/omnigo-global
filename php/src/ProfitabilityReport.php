<?php
declare(strict_types=1);
namespace Omnigo;

final class ProfitabilityReport
{
    private const PAGE_SIZE=10;

    public function __construct(private Database $db) {}

    public function read(array $user,int $company,array $filters): array
    {
        $policy=new CustomerPermissions($this->db,$company);
        $policy->require($user,'financeProfitability');
        $admin=$user['role']==='admin';
        $flags=$admin?CustomerTableVisibility::ALL:CustomerTableVisibility::fromAccess($policy->access($user),'orders');
        $documents=$admin||(!$policy->protectsLifecycle($user)&&$flags['cancellations']&&$flags['returns']);
        $from=$filters['from'];$to=$filters['to'];$channel=$filters['channel'];
        [$start,$end]=ReportPeriod::range($from,$to);
        MarketplaceVisibility::requireVisible($channel);
        $page=filter_var($filters['page']??1,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>1000000]]);
        if($page===false)Http::fail(400,'Sayfa numarası geçersiz.');
        $pageSize=TablePageSize::resolve($filters['pageSize']??null,self::PAGE_SIZE);
        $active=ProfitabilitySchema::startedAt($this->db);
        $startedAt=$active===null?null:gmdate('c',$active);
        $marketplaces=$this->marketplaces($company,$user);
        $effectiveStart=$active===null?null:max($active,$start->getTimestamp());
        $meta=[...compact('from','to','channel','marketplaces','startedAt'),'pageSize'=>$pageSize,
            'limitedByActivation'=>$active!==null&&$active>$start->getTimestamp(),
            'commissionBasisPoints'=>null,'shippingCents'=>null,'calculationBasis'=>'marketplace_deductions'];
        $invoices=[];
        if($documents&&in_array('Trendyol',$marketplaces,true)&&in_array($channel,['all','Trendyol'],true)){
            $links=new InvoiceOrderLinks($this->db,new DeliveryCipher(dirname(__DIR__).'/storage/backup.key'));
            $snapshot=$links->resolve($company,TrendyolPaymentOrderSync::latest($this->db,$company)??[],$admin);
            $meta['trendyolInvoices']=TrendyolDeductionInvoices::report($snapshot,$from,$to,$admin);
            $invoices=TrendyolDeductionInvoices::report($snapshot,'0000-01-01','9999-12-31',$admin)['items']??[];
        }
        if($effectiveStart===null||$effectiveStart>$end->getTimestamp()||($channel!=='all'&&!in_array($channel,$marketplaces,true)))return [...$meta,'page'=>1,'total'=>0,'rows'=>[]];
        $scope='company_id=? AND ordered_at BETWEEN ? AND ? AND '.MarketplaceVisibility::sql();
        $args=[$company,$effectiveStart,$end->getTimestamp()];
        if($channel!=='all'){
            $scope.=' AND provider=?';
            $args[]=array_search($channel,OrderList::PROVIDERS,true);
        }
        return $this->db->transaction(function()use($invoices,$documents,$admin,$company,$scope,$args,$page,$meta,$pageSize){
            $total=(int)$this->db->one('SELECT COUNT(*) AS n FROM profitability_orders WHERE '.$scope,$args)['n'];
            $page=min($page,max(1,intdiv(max(0,$total-1),$pageSize)+1));
            $orders=$this->db->all('SELECT * FROM profitability_orders WHERE '.$scope.
                ' ORDER BY ordered_at DESC,provider,external_id LIMIT '.$pageSize.' OFFSET '.(($page-1)*$pageSize),$args);
            $sources=(new ProfitabilityOrderSales($this->db))->read($company,$orders);
            $rates=(new ProfitabilityCommissionRates($this->db))->all($company);
            $observed=ProfitabilityCommissionSync::observations($this->db,$company,$orders);
            $history=new ProfitabilityCostHistory($this->db);
            $costs=$history->forOrders($company,$orders,$history->available(),includeStockCardCost:true);
            $rows=[];
            $ledger=new OrderExpenseLedger($this->db,new DeliveryCipher(dirname(__DIR__).'/storage/backup.key'));
            $expenses=$documents?$ledger->report($company,$scope,$args,$orders,$admin):['details'=>[],'summary'=>null];
            $linked=[];
            foreach($invoices as $invoice){
                unset($invoice['target']);
                if($invoice['order']!=='')$linked[$invoice['order']][]=$invoice;
            }
            foreach($orders as $i=>$order){
                $provider=$order['provider'];$id=$order['external_id'];
                $lines=$costs[$provider][$id]??[];
                $row=ProfitabilityCalculator::row($order,$sources[$provider][$id]??null,$lines,$rates,$observed[$provider][$id]??null);
                $row['expenses']=$expenses['details'][$i]??[];
                if($provider==='trendyol'&&isset($linked[$row['orderNumber']]))$row['linkedInvoices']=$linked[$row['orderNumber']];
                if($admin)$row['expenseTarget']=['provider'=>$provider,'id'=>$id,'version'=>count($row['expenses'])];
                $rows[]=$row;
            }
            return [...$meta,'expenseSummary'=>$expenses['summary'],...compact('page','total','rows')];
        });
    }

    private function marketplaces(int $company,array $user): array
    {
        $repository = new Repository($this->db);
        $registered = $repository->records($company,'channels',$user);
        $marketplaces=CustomerMarketplaces::reportingChannels($this->db,$company,$registered);
        return array_values(array_intersect(Repository::CHANNELS,OrderList::PROVIDERS,array_column($marketplaces,'name')));
    }
}

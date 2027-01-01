<?php
declare(strict_types=1);
namespace Omnigo;

final class CustomerDashboardAccess
{
    public static function filter(Database $db,array $user,int $company,array $result,?string $selectedMonth=null,bool $shopify=false): array
    {
        $policy=new CustomerPermissions($db,$company);$result['workspaceAccess']=$policy->access($user);
        $result['shopifyAvailable']=!$policy->isVizyona()&&ShopifyPageScope::visible($db,$company,$user,$result['workspaceAccess']);
        if($shopify&&!$result['shopifyAvailable'])Http::fail(404,'Mağaza bulunamadı.');
        if(!$shopify&&!empty($result['workspaceAccess']['grants']['inventory']['view'])){
            $settings=(new InventorySettings($db))->preferences($company);
            $result['inventoryLayout']=[
                'settings'=>$settings,
                'newProductWorkflow'=>($user['role']==='admin'||!empty($result['workspaceAccess']['storeOperator']))&&InventoryWorkflow::enabled($db,$company),
            ];
            if($policy->protectsLifecycle($user)||!empty($result['workspaceAccess']['grants']['inventory']['viewMarketplaceStocks'])){
                try{
                    $connected=(new InventoryStatusCoverage($db))->homeConnected($company);
                    $result['inventoryLayout']['marketplaceChannels']=array_values($connected);
                }catch(\JsonException|\RuntimeException $error){
                    // A failed connector read must not prevent opening the dashboard.
                    error_log('Omnigo marketplace directory: '.get_class($error));
                }
            }
        }
        $shortcuts=$shopify?null:WorkspaceOperationShortcuts::read($db,$user,$company,$result['channels']??[]);
        if($shortcuts!==null)$result['operationShortcuts']=$shortcuts;
        $access=$result['workspaceAccess'];
        $through=$result['dateRange']['to']??($selectedMonth===null?null:$selectedMonth.'-01');
        $protected=$user['role']==='client'&&$policy->protectsLifecycle($user,$through);
        $visible=static fn(string $page):bool=>!empty($access['grants'][$page]['view']);
        $admin=$user['role']==='admin';
        $canReadSales=$admin||$visible('overview')||$visible('overviewSales')||$visible('analytics');
        if(!$shopify&&$canReadSales){
            $money=$admin||CustomerTurnoverDisplay::canView($access);
            $channels=$result['marketplaceSales']['channels']??[];
            $date=$result['marketplaceSales']['date']??SalesCalendar::day('now');
            if($protected||(!$admin&&!$visible('orders')))$result['homeDay']=self::homeDay($channels,$money,$date);
            $result['homeMonth']=self::homeMonth($channels,$money,$date);
            if(isset($result['policyHome'])){
                [$daily,$current]=$result['policyHome'];
                $result['homeDay']=PolicySalesSnapshot::home($daily,$date,$money,true);
                $result['homeMonth']=PolicySalesSnapshot::home($current,$date,$money,false);
            }
            unset($channels);
            foreach($result['marketplaceSales']['channels'] as &$channel)unset($channel['periods']['homeMonth']);
            unset($channel);
        }
        unset($result['policyHome']);
        if($admin){
            if($policy->isVizyona())$result['detailedTurnover']=true;
            return $result;
        }
        foreach(['payments','tasks','reports'] as $page)if(!$visible($page))$result[$page]=[];
        if(!$visible('payments')){
            $result['missingPaymentChannels']=[];
            foreach(['expectedCents','paidCents','sentCents','undatedCents','undatedCount'] as $key)$result['summary'][$key]=0;
        }
        if(!$canReadSales){
            $result['sales']=[];$result['salesToday']=['channels'=>[]];$result['marketplaceSales']=['channels'=>[]];
            foreach([...array_keys(TurnoverAmounts::ZERO),'grossCents','cancelCents','returnCents','netCents','orders','salesOrders'] as $key)$result['summary'][$key]=0;
            unset($result['salesPartial'],$result['salesPolicy'],$result['summary']['policyGrossCents'],$result['summary']['policyAdjustmentCents'],$result['summary']['policyRevenueCents']);
        }
        $salesSections=['summary'=>'overview','sales'=>'overviewSales','salesToday'=>'overview','marketplaceSales'=>'overviewSales'];
        $sales=[];
        foreach($salesSections as $section=>$page){
            $periodOnly=in_array($section,['summary','sales'],true);
            $flags=CustomerTableVisibility::fromAccess($access,$page);
            $sales[$section]=CustomerSensitiveVisibility::redact(
                CustomerTurnoverDisplay::project($result[$section],$flags['afterCancellationTurnover'],$protected),$flags,$protected);
            unset($result[$section]);
            if($periodOnly)$result['tableSensitiveVisibility'][$page]=$flags;
        }
        $tableFlags=$result['tableSensitiveVisibility'];
        unset($result['tableSensitiveVisibility']);
        $result=[...CustomerSensitiveVisibility::financial($db,$user,$company,$result),...$sales,
            'turnoverDisplayBasis'=>CustomerTurnoverDisplay::BASIS,
            'sensitiveVisibility'=>$tableFlags['overview'],'tableSensitiveVisibility'=>$tableFlags];
        if(!$shopify&&!empty($access['storeOverview'])&&$visible('inbox')){
            try{
                $result['directQuestionSources']=InboxQuestionFilters::directSources($db,$company);
                $inbox=new InboxRepository($db);
                if($inbox->ready())$result['marketplaceQuestionsPending']=$inbox->waitingCount($company);
            }catch(\Throwable $error){
                error_log('Store overview questions: '.get_class($error));
            }
        }
        $returns=CustomerTableVisibility::fromAccess($access,'returns');
        if(!$tableFlags['overviewSales']['cancellations'])$result['hideMarketplaceSalesCancellations']=true;
        if(!$shopify&&($returns['cancellations']||$returns['returns'])){
            $result['marketplaceRequestsPending']=(new ReturnRequestList($db))->pendingCount($company,
                includeCancellations:$returns['cancellations'],includeReturns:$returns['returns']);
        }
        if(!$visible('overviewSales')&&!$visible('analytics'))$result=self::overviewSummary($result);
        return CustomerTurnoverDisplay::canView($access)?$result:CustomerTurnoverDisplay::dashboardWithoutAmounts($result);
    }

    /** Expose only the authorized daily aggregates, never the source lifecycle fields. */
    public static function homeDay(array $channels,bool $money,?string $date=null):array
    {
        return ['date'=>$date??SalesCalendar::day('now'),...self::homePeriod($channels,$money,'today')];
    }

    public static function homeMonth(array $channels,bool $money,string $date):array
    {
        return ['month'=>substr($date,0,7),...self::homePeriod($channels,$money,'homeMonth')];
    }

    private static function homePeriod(array $channels,bool $money,string $key):array
    {
        $rows=[];
        foreach($channels as $item){
            $period=$item['periods'][$key]??null;
            if(!is_string($item['channel']??null))continue;
            $known=!empty($period['available'])&&empty($period['partial']);
            $row=['channel'=>$item['channel'],'orders'=>$known?($period['salesOrders']??null):null];
            if($money)$row['turnoverCents']=$known?(array_key_exists('policyRevenueCents',$period)
                ?$period['policyRevenueCents']:($period['salesTurnoverCents']??null)):null;
            $rows[]=$row;
        }
        return ['channels'=>$rows,'showAmounts'=>$money];
    }

    private static function overviewSummary(array $data): array
    {
        // Keep only the data used by the summary cards, charts and marketplace filter.
        $only=static fn(array $row,array $fields):array=>array_intersect_key($row,array_flip($fields));
        $amount=['turnoverCents','grossCents','amountCents','salesCents','turnoverDisplayBasis',
            'policyGrossCents','policyAdjustmentCents','policyRevenueCents'];
        $data['channels']=array_map(fn(array $row)=>$only($row,['name','status','lastSyncAt']),$data['channels']);
        $data['sales']=array_map(fn(array $row)=>$only($row,['channel','month','integration','orders',...$amount]),$data['sales']);
        $data['salesToday']=['channels'=>[]];
        $data['marketplaceSales']['channels']=array_map(static function(array $row)use($only,$amount){
            return [
                ...$only($row,['channel','available']),
                'days'=>array_map(fn(array $day)=>$only($day,['date','quantity','orderedQuantity',...$amount]),$row['days']??[]),
            ];
        },$data['marketplaceSales']['channels']);
        return $data;
    }
}

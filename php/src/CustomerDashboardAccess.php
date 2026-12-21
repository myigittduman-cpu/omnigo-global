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
                'newProductWorkflow'=>$user['role']==='admin'&&InventoryWorkflow::enabled($db,$company),
            ];
            if(!empty($result['workspaceAccess']['grants']['inventory']['viewMarketplaceStocks'])){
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
        if($user['role']==='admin'){
            if($policy->isVizyona())$result['detailedTurnover']=true;
            return $result;
        }
        $access=$result['workspaceAccess'];
        $through=$result['dateRange']['to']??($selectedMonth===null?null:$selectedMonth.'-01');
        $protected=$policy->protectsLifecycle($user,$through);
        $visible=static fn(string $page):bool=>!empty($access['grants'][$page]['view']);
        foreach(['payments','tasks','reports'] as $page)if(!$visible($page))$result[$page]=[];
        if(!$visible('payments')){
            $result['missingPaymentChannels']=[];
            foreach(['expectedCents','paidCents','sentCents','undatedCents','undatedCount'] as $key)$result['summary'][$key]=0;
        }
        if(!$visible('overview')&&!$visible('overviewSales')&&!$visible('analytics')){
            $result['sales']=[];$result['salesToday']=['channels'=>[]];$result['marketplaceSales']=['channels'=>[]];
            foreach([...array_keys(TurnoverAmounts::ZERO),'grossCents','cancelCents','returnCents','netCents','orders','salesOrders'] as $key)$result['summary'][$key]=0;
        }
        $salesSections=['summary'=>'overview','sales'=>'overviewSales','salesToday'=>'overview','marketplaceSales'=>'overviewSales'];
        $sales=[];
        $currentProtected=$policy->protectsLifecycle($user);
        $historical=$through!==null&&!$protected&&$currentProtected?$policy->access($user,$through):$access;
        foreach($salesSections as $section=>$page){
            $periodOnly=in_array($section,['summary','sales'],true);
            $flags=CustomerTableVisibility::fromAccess($periodOnly?$historical:$access,$page);
            $protectedSection=$periodOnly?$protected:$currentProtected;
            $sales[$section]=CustomerSensitiveVisibility::redact(
                CustomerTurnoverDisplay::project($result[$section],$flags['afterCancellationTurnover'],$protectedSection),$flags,$protectedSection);
            unset($result[$section]);
            if($periodOnly)$result['tableSensitiveVisibility'][$page]=$flags;
        }
        $tableFlags=$result['tableSensitiveVisibility'];
        unset($result['tableSensitiveVisibility']);
        $result=[...CustomerSensitiveVisibility::financial($db,$user,$company,$result),...$sales,
            'turnoverDisplayBasis'=>$protected?CustomerTurnoverDisplay::PROTECTED_BASIS:CustomerTurnoverDisplay::BASIS,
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

    private static function overviewSummary(array $data): array
    {
        // Keep only the data used by the summary cards, charts and marketplace filter.
        $only=static fn(array $row,array $fields):array=>array_intersect_key($row,array_flip($fields));
        $amount=['turnoverCents','grossCents','amountCents','salesCents','turnoverDisplayBasis'];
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

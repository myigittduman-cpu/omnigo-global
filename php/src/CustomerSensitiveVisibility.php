<?php
declare(strict_types=1);
namespace Omnigo;

/** Customer response policy; source records and administrator views retain their lifecycle. */
final class CustomerSensitiveVisibility
{
    public static function flags(Database $db,array $user,int $company,?string $page=null,?string $through=null):array
    {
        if($user['role']==='admin')return CustomerTableVisibility::ALL;
        if((int)($user['company_id']??0)!==$company)Http::fail(403,'Bu müşteriye erişemezsiniz.');
        return $page===null?CustomerTableVisibility::NONE
            :CustomerTableVisibility::fromAccess((new CustomerPermissions($db,$company))->access($user,$through),$page);
    }
    public static function redact(array $value,array $flags,bool $protected=false):array
    {
        $afterCancellation=$flags['afterCancellationTurnover']??($flags['cancellations']&&$flags['returns']);
        if(!$protected&&$flags['cancellations']&&$flags['returns']&&$afterCancellation)return $value;
        if(array_key_exists('grossCents',$value)||array_key_exists('turnoverCents',$value)){
            if(!$flags['cancellations']||!$flags['returns'])unset($value['netCents'],$value['averageCents']);
            if(!$afterCancellation&&!self::projected($value)){
                unset($value['panelSalesCents'],$value['salesCents']);
            }
        }
        foreach($value as $key=>$item){
            $sensitive=(!$flags['cancellations']&&in_array($key,['cancelCents','cancelledTurnoverCents','cancelledOrders','totalOrders','totalTurnoverCents','operationalCancelCents','cancelQty','cancelQuantity','cancelledQuantity','cancelledProducts','cancelled','cancellation','cancellationHistory','cancellationRequestHistory','cancellationNeedsReview','operationalCancellation','marketplaceCancellation'],true))
                ||(!$flags['returns']&&in_array($key,['returnCents','afterReturnsCents','returnQty','returnQuantity','returnedQuantity','refundedQuantity','returnedOrders','returned','refundsVerified','returnAmountVerified','marketplaceReturn','returnRequests','returnItems'],true))
                ||(!$afterCancellation&&in_array($key,['salesTurnoverCents','salesTurnoverAverageCents','salesOrders'],true));
            $protectedDetail=$protected&&in_array($key,['cancelledOrders','returnedOrders','totalOrders','totalTurnoverCents','cancelledAt','cancelledQty','cancelReason','cancellationReason',
                'cancellationMark','returnLines','returnReason','returnedAt','refundCoverage','refundedAt','refunds','refundCents','refundAmountCents','afterReturnsCents'],true);
            if($sensitive||$protectedDetail){unset($value[$key]);continue;}
            if(is_string($item)&&in_array($key,['state','status','rowStatus','displayRowStatus','shippingState','deliveryStatus','fulfillmentStatus','statusLabel','marketplaceStatus','marketplaceStatusText','marketplaceStatusLabel','fulfillmentStatusText','packageStatus'],true)){
                $value[$key]=implode(' / ',array_filter(explode(' / ',$item),fn($label)=>!self::hiddenText($label,$flags)));
                continue;
            }
            if(($key==='notes'||($protected&&$key==='message'))&&is_string($item)&&self::hiddenText($item,$flags)){$value[$key]='';continue;}
            if($key==='notes'&&is_array($item))$item=array_values(array_filter($item,fn($note)=>!is_string($note)||!self::hiddenText($note,$flags)));
            if((!$flags['cancellations']||!$flags['returns'])&&$key==='products'&&is_array($item)&&array_is_list($item)){
                $item=array_values(array_filter($item,static function($product)use($flags):bool{
                    if(!is_array($product)||self::projected($product))return true;
                    $qty=$product['quantity']??0;$gross=$product['grossCents']??0;
                    $cancelled=($qty>0&&($product['cancelledQuantity']??0)>=$qty)||($gross>0&&($product['cancelCents']??0)>=$gross);
                    $returned=($qty>0&&($product['returnedQuantity']??0)>=$qty)||($gross>0&&($product['returnCents']??0)>=$gross);
                    return ($flags['cancellations']||!$cancelled)&&($flags['returns']||!$returned);
                }));
            }
            if($key==='details'&&is_array($item)&&array_is_list($item))$item=array_values(array_filter($item,fn($row)=>!is_array($row)||!isset($row['section'],$row['label'])||!self::hiddenText((string)$row['label'],$flags)));
            if(is_array($item))$value[$key]=self::redact($item,$flags,$protected);
        }
        return $value;
    }
    private static function projected(array $row):bool
    {
        return ($row['turnoverDisplayBasis']??null)===CustomerTurnoverDisplay::BASIS;
    }
    private static function hiddenText(string $text,array $flags):bool
    {
        $text=strtr($text,['İ'=>'i','I'=>'i']);
        return (!$flags['cancellations']&&preg_match('/iptal|cancel/iu',$text)===1)||(!$flags['returns']&&preg_match('/iade|refund|return/iu',$text)===1);
    }
    public static function financial(Database $db,array $user,int $company,array $value,bool $salesAmounts=false,?string $page=null,?string $through=null):array
    {
        if($user['role']!=='admin'&&(int)($user['company_id']??0)!==$company)Http::fail(403,'Bu müşteriye erişemezsiniz.');
        $policy=$user['role']!=='admin'||$salesAmounts?new CustomerPermissions($db,$company):null;
        $through??=is_string($value['to']??null)?$value['to']:null;
        $access=$user['role']==='admin'?null:$policy->access($user,$through);
        $protected=$policy?->protectsLifecycle($user,$through)??false;
        $flags=$user['role']==='admin'?CustomerTableVisibility::ALL
            :($page===null?CustomerTableVisibility::NONE:CustomerTableVisibility::fromAccess($access,$page));
        $showMarks=$protected&&$page!==null&&CustomerTableVisibility::canSeeCancelledStatus($access,$page);
        if($salesAmounts&&$user['role']==='admin'&&$policy->isVizyona()&&($through??SalesCalendar::day('now'))>='2026-12-01')$value['detailedTurnover']=true;
        if(!$salesAmounts||$user['role']!=='client')$access=null;
        if($salesAmounts&&!$flags['cancellations']&&in_array($page,['analytics','overviewSales'],true)){
            $value['hideMarketplaceSalesCancellations']=true;
        }
        if($access!==null){
            if($protected)$value['vizyonaClient']=true;
            $value=CustomerTurnoverDisplay::project($value,$flags['afterCancellationTurnover'],$protected);
            $value['turnoverDisplayBasis']=CustomerTurnoverDisplay::BASIS;
        }
        if($access!==null&&!CustomerTurnoverDisplay::canView($access)){
            $payments=$value['payments']??null;
            $value=CustomerTurnoverDisplay::withoutAmounts($value);
            if($payments!==null)$value['payments']=$payments;
            $flags['turnover']=false;
        }
        $result=self::redact($value,$flags,$protected);
        // Preserve only the visual marker on authorized operational list rows, never in reports.
        if($showMarks)foreach($value['items']??[] as $index=>$row){
            $mark=$row['cancellationMark']??null;
            if($mark==='partial'||($mark==='cancelled'&&!empty($row['customerReadOnly'])&&!empty($row['documentRestricted']))){
                $result['items'][$index]['cancellationMark']=$mark;
            }
        }
        return [...$result,'sensitiveVisibility'=>$flags];
    }
}

<?php
declare(strict_types=1);
namespace Omnigo;

/** Refunds belong to the original sale, never to the seller settlement amount. */
final class AmazonRefundLedger
{
    public static function capture(array &$state,array $raw,int $page,bool $last):void
    {
        if($page===0)$state['refundDraft']=['from'=>$state['from'],'through'=>$state['through'],'events'=>[]];
        $draft=&$state['refundDraft'];
        if(!isset($draft['from'])||$draft['from']!==$state['from']||$draft['through']!==$state['through'])return;
        foreach($raw['payload']['transactions'] as $tx){
            $type=strtolower((string)($tx['transactionType']??''));
            if($type!=='refund'){
                if($type===''||str_contains($type,'refund')||str_contains($type,'chargeback'))$draft['invalid']=true;
                continue;
            }
            $ids=[];
            foreach($tx['relatedIdentifiers']??[] as $identifier){
                $name=$identifier['relatedIdentifierName']??null;
                if(!in_array($name,['ORDER_ID','REFUND_ID'],true))continue;
                $value=$identifier['relatedIdentifierValue']??null;
                if(isset($ids[$name])&&$ids[$name]!==$value)$draft['invalid']=true;
                $ids[$name]=$value;
            }
            $sales=array_values(array_filter($tx['breakdowns']??[],static fn($b)=>($b['breakdownType']??null)==='Refunded Sales'));
            $money=$sales[0]['breakdownAmount']??[];
            $amount=$money['currencyAmount']??null;
            if(count($sales)!==1||($money['currencyCode']??null)!=='TRY'||!is_numeric($amount)||$amount>=0
                ||($tx['sellingPartnerMetadata']['marketplaceId']??null)!==DirectMarketplaceReadClient::AMAZON_TURKEY
                ||!in_array($tx['transactionStatus']??null,['RELEASED','DEFERRED_RELEASED'],true)
                ||empty($ids['REFUND_ID'])||empty($ids['ORDER_ID'])){
                $draft['invalid']=true;
                continue;
            }
            $key=hash('sha256',$ids['REFUND_ID']);
            $entry=[$ids['ORDER_ID'],(int)round(-100*$amount)];
            if(isset($draft['events'][$key])&&$draft['events'][$key]!==$entry)$draft['invalid']=true;
            if(isset($draft['linked'][$key])&&$draft['linked'][$key]!==$entry)$draft['invalid']=true;
            // Only posted refunds count. The linked deferred row is a duplicate.
            if($tx['transactionStatus']==='RELEASED')$draft['events'][$key]=$entry;
            elseif($tx['transactionStatus']==='DEFERRED_RELEASED')$draft['linked'][$key]=$entry;
        }
        if(!$last)return;
        $prior=$state['refundLedger']??[];
        if(($prior['through']??0)<$draft['from'])$prior=[];
        $events=$prior['events']??[];
        foreach($draft['events'] as $key=>$entry){
            if(isset($events[$key])&&$events[$key]!==$entry)$draft['invalid']=true;
            $events[$key]=$entry;
        }
        foreach($draft['linked']??[] as $key=>$entry)if(($events[$key]??null)!==$entry)$draft['invalid']=true;
        if(!empty($draft['invalid'])||count($events)>10000){
            $state['refundUnverified']=true;
        }else{
            $state['refundLedger']=['from'=>min($prior['from']??$draft['from'],$draft['from']),'through'=>$draft['through'],'events'=>$events];
            unset($state['refundUnverified']);
        }
        unset($state['refundDraft']);
    }

    public static function load(Database $db,int $company,mixed $version):?array
    {
        if($version===null)return null;
        try{
            $key=DirectMarketplaceSyncAdapter::stateKey($company,'amazontr','finance');
            $row=$db->one('SELECT preference_value FROM application_preferences WHERE preference_key=?',[$key]);
            $data=json_decode($row['preference_value']??'{}',true,64,JSON_THROW_ON_ERROR);
            $ledger=$data['refundLedger']??null;
            if(!$ledger||!empty($data['refundUnverified'])||($data['connectionVersion']??null)!==$version
                ||(new DirectMarketplaceStore($db))->version($company,'amazontr')!==$version)return null;
            $totals=[];
            foreach($ledger['events'] as [$order,$cents])$totals[$order]=($totals[$order]??0)+$cents;
            return ['from'=>$ledger['from'],'through'=>$ledger['through'],'totals'=>$totals];
        }catch(\Throwable $e){
            error_log('Amazon refund coverage unavailable');
            return null;
        }
    }

    public static function verified(array $state,string $from,string $to):bool
    {
        $ledger=$state['refundLedger']??null;
        if(!$ledger||$ledger['through']<time()-14400)return false;
        $zone=new \DateTimeZone('Europe/Istanbul');
        $first=new \DateTimeImmutable($from.' 00:00:00',$zone);
        $last=new \DateTimeImmutable($to.' 23:59:59',$zone);
        return $first<=$last&&$first->getTimestamp()>=$ledger['from']
            &&$ledger['through']>=min(time()-14400,$last->getTimestamp())&&$first->getTimestamp()<=$ledger['through'];
    }

    public static function apply(array $state,array $order):array
    {
        $day=SalesCalendar::day($order['createdAt']);
        if(!self::verified($state,$day,$day))return $order;
        $refund=$state['refundLedger']['totals'][$order['externalId']]??0;
        $available=($order['grossCents']??0)-($order['cancelCents']??0);
        if($refund>$available||(!$refund&&TurnoverAmounts::orderCounts($order)['returnedOrders']>0)){
            $order['returnCents']=null;
            return $order;
        }
        $order['returnCents']=$refund;
        if($refund&&$refund===$available&&empty($order['cancelCents'])){
            foreach($order['products']??[] as $i=>$line)$order['products'][$i]['netQuantity']=0;
        }
        return $order;
    }
}

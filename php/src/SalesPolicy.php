<?php
declare(strict_types=1);
namespace Omnigo;

/** Apply the sales reporting policy to copies only. Never modify order, invoice or stock records. */
final class SalesPolicy
{
    public const START='2027-01-01';
    private ?SalesDecisionEvidence $evidence=null;

    public function __construct(private Database $db,private int $company,private string $provider,
        private bool $customerView,private ?DeliveryCipher $cipher=null,private ?array $receipts=null){}

    /** Add only aggregate financial columns. The normal permission filter strips money for restricted roles. */
    public static function decorate(array &$row,bool $customerView,bool $verified=true):void
    {
        $gross=$row['turnoverCents']??null;
        $sales=$row['salesTurnoverCents']??null;
        $returned=$row['returnCents']??null;
        if($customerView){
            unset($row['panelCancellationCents'],$row['closingBreakdown']);
            $panel=0;
        }else{
            $row['closingBreakdown']=true;
            if(!array_key_exists('panelCancellationCents',$row))$row['panelCancellationCents']=0;
            $panel=$row['panelCancellationCents'];
        }
        $beforePanel=$verified&&is_int($sales)&&($customerView||is_int($returned))
            ?$sales-($customerView?0:$returned):null;
        $valid=is_int($gross)&&is_int($panel)&&$panel>=0&&$beforePanel!==null&&$beforePanel>=0&&$beforePanel<=$gross;
        $row['policyGrossCents']=$gross;
        $row['policyAdjustmentCents']=$valid?$gross-$beforePanel:null;
        $row['policyRevenueCents']=$valid?$beforePanel-$panel:null;
    }

    public function apply(array $entry):array
    {
        $source=$entry['source'];
        if(!empty($entry['closedSale'])||empty($source['orders'])||SalesCalendar::day($source['createdAt'])<self::START)return $entry;
        $gross=$source['grossCents']??null;
        $rawCancel=$source['cancelCents']??null;
        $decision=['customer'=>0,'panel'=>0,'platform'=>0,'lines'=>[]];
        if(is_int($rawCancel)&&$rawCancel>0){
            $reader=$this->evidence??=new SalesDecisionEvidence($this->db,$this->company,$this->provider,$this->cipher,$this->receipts);
            $decision=$reader->classify($source);
            if($decision['customer']<0||$decision['panel']<0||$decision['customer']+$decision['panel']+$decision['platform']>$rawCancel){
                throw new \UnexpectedValueException('Invalid sales attribution');
            }
        }
        // Operator entries live in a separate monthly ledger. Never infer them from order status.
        $cancel=$rawCancel===null?null:$decision['customer'];
        $returned=$source['returnCents']??null;
        $approved=['returned'=>0,'lines'=>[]];
        if(is_int($returned)&&$returned>0){
            $reader=$this->evidence??=new SalesDecisionEvidence($this->db,$this->company,$this->provider,$this->cipher,$this->receipts);
            $approved=$reader->refunds($source);
            if($approved['returned']<0||$approved['returned']>$returned)throw new \UnexpectedValueException('Invalid refund attribution');
        }
        $rawReturn=$returned;
        if($returned!==null)$returned=$approved['returned'];
        unset($source['operationalCancelCents']);
        foreach($source['products']??[] as $index=>$line){
            $split=$decision['lines'][$index]??[];
            $lineCancel=isset($line['cancelCents'])?($split['customer']??0):null;
            $lineReturn=isset($line['returnCents'])?($approved['lines'][$index]??0):null;
            $qty=$line['quantity']??null;
            if($lineCancel===0&&(($line['cancelCents']??0)>0||($line['cancelledQuantity']??0)>0)){
                $line['cancelledQuantity']=0;
                if($lineReturn===0)$line['netQuantity']=$qty;
            }
            if($lineReturn===0&&($line['returnCents']??0)>0&&$lineCancel===0){
                $line['refundedQuantity']=$line['returnedQuantity']=0;
                $line['netQuantity']=$qty;
            }
            $line['cancelCents']=$lineCancel;
            $line['returnCents']=$lineReturn;
            $line['netCents']=self::net($line['grossCents']??null,$lineCancel,$lineReturn);
            $source['products'][$index]=$line;
        }
        $source['cancelCents']=$cancel;
        $source['returnCents']=$returned;
        $source['netCents']=self::net($gross,$cancel,$returned);
        if($rawCancel>0||$rawReturn!==$returned){
            $source['state']=$cancel>0&&$cancel===$gross?'CANCELLED':($returned>0?'RETURNED':'COMPLETED');
        }
        // PTT reports amounts before coupons. Keep the original reporting basis for both roles.
        if($this->provider==='pttavm'){
            $amount=TurnoverAmounts::order('pttavm',$source);
            $source['grossCents']=$amount['turnoverCents'];
            $source['cancelCents']=$amount['cancelledTurnoverCents'];
            $source['netCents']=self::net($source['grossCents'],$source['cancelCents'],$returned);
        }
        $source['_closedSale']=true;
        $result=['source'=>$source,'order'=>$source,'closedSale'=>true,
            'salesOrders'=>$this->customerView?$source['orders']:TurnoverAmounts::activeOrders($source)];
        if(!$this->customerView){
            $result['closingBreakdown']=true;
            $result['panelCancellationCents']=0;
            $result['unclassifiedCents']=$rawCancel===null?null:$rawCancel-$cancel-$decision['platform'];
            $result['platformCents']=$decision['platform'];
        }
        return $result;
    }

    private static function net(?int $gross,?int $cancel,?int $returned):?int
    {
        if(!isset($gross,$cancel,$returned)||$cancel<0||$returned<0||$gross<$cancel+$returned)return null;
        return $gross-$cancel-$returned;
    }

}

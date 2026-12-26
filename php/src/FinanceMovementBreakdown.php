<?php
declare(strict_types=1);
namespace Omnigo;

/** Signed marketplace entries. Never add these to manual charges or confirmed bank payments. */
final class FinanceMovementBreakdown
{
    private const HB = [
        'Stoppage'=>'Stopaj','StoppageRefund'=>'Stopaj iadesi','ShipmentCostSharingExpense'=>'Kargo katkı payı',
        'PaymentServiceCostReflectionRefund'=>'Ödeme hizmeti iadesi','CampaignDiscountRefund'=>'Kampanya indirimi iadesi',
        'Commission'=>'Komisyon','CampaignDiscount'=>'Kampanya indirimi','PaymentServiceCostReflection'=>'Ödeme hizmeti',
        'ProcessingFeeExpense'=>'İşlem bedeli','Payment'=>'Ödeme','Refund'=>'İade','TotalPayment'=>'Toplam ödeme',
    ];
    private const PAZ = [
        'amount'=>'İşlem tutarı','commissionAmount'=>'Komisyon','couponDiscount'=>'Kupon',
        'integrationAmount'=>'Entegrasyon bedeli','merchantCargoDebt'=>'Kargo borcu',
        'stoppageAmount'=>'Stopaj','allowanceAmount'=>'Hakediş',
    ];

    public function __construct(private Database $db) {}

    public function read(int $company,array $selected,string $start,string $end):array
    {
        if(!PazaramaCommissionStore::available($this->db))return [];
        $store=new UpcomingPayoutStore($this->db);
        $output=[];
        foreach(['n11'=>'n11','hepsiburada'=>'Hepsiburada','pazarama'=>'Pazarama','koctas'=>'Koçtaş',
            'teknosa'=>'Teknosa','mediamarkt'=>'MediaMarkt Türkiye'] as $provider=>$channel){
            if(!in_array($channel,$selected,true))continue;
            try{
                $snapshot=$this->snapshot($company,$provider,$store);
                if(!$snapshot)continue;
                $from=max($start,$snapshot['from']??$start);
                $to=min($end,$snapshot['to']??$end);
                if($from>$to)continue;
                $basis=match($provider){
                    'n11'=>'Hakediş tarihi','hepsiburada'=>'Vade tarihi','pazarama'=>'İşlem tarihi',default=>'Ekstre tarihi',
                };
                $groups=[];
                foreach($snapshot['days'] as $day=>$values){
                    if($day<$from||$day>$to)continue;
                    foreach(self::lines($provider,$values) as [$status,$label,$amount]){
                        $key=$status.'|'.$label;
                        $groups[$key]??=['status'=>$status,'label'=>$label,'amountCents'=>0];
                        $sum=$groups[$key]['amountCents'];
                        $groups[$key]['amountCents']=is_int($sum)&&is_int($amount)&&is_int($sum+$amount)?$sum+$amount:null;
                    }
                }
                $verified=empty($snapshot['skipped']);
                foreach($snapshot['unreconciled']??[] as $window){
                    if($window['from']<=$to&&$window['to']>=$from)$verified=false;
                }
                if(!array_filter(array_column($groups,'amountCents'),'is_int'))continue;
                $evidence=[];
                if($provider==='pazarama'){
                    $stats=['balanced'=>0,'unconfirmed'=>0,'adjustments'=>0];
                    foreach($snapshot['checks'] as $day=>$check){
                        if($day<$from||$day>$to)continue;
                        foreach($stats as $name=>$count)$stats[$name]+=$check[$name];
                    }
                    if(array_sum($stats))$evidence=['movementChecks'=>$stats];
                }
                foreach($groups as $group){
                    $row=[...compact('channel','basis','from','to','verified'),...$group];
                    if($provider==='pazarama'){
                        $field=array_search($group['label'],self::PAZ,true);
                        $row['verified']=false;
                        foreach($snapshot['totals'] as $period){
                            if($period['from']>$to||$period['to']<$from)continue;
                            if(empty($period['matched'][$field])){$row['verified']=false;break;}
                            $row['verified']=true;
                        }
                        if(!in_array($field,['amount','commissionAmount','allowanceAmount'],true))$row['detailOnly']=true;
                    }
                    $output[]=$row+$evidence;
                    $evidence=[];
                }
            }catch(\Throwable $error){
                error_log('Finance component read failed: '.$provider.' '.get_class($error));
            }
        }
        return $output;
    }

    private function snapshot(int $company,string $provider,UpcomingPayoutStore $store):?array
    {
        if(in_array($provider,['mediamarkt','teknosa'],true)){
            if(!IntegrationImportSchema::tableAvailable($this->db,'application_preferences','preference_key'))return null;
            $days=[];
            foreach(DirectMarketplaceFinance::billingItems($this->db,$company,$provider) as $item){
                $day=$item['transactionDate'];
                $days[$day][]=$item['billingSummary']??[];
            }
            return ['days'=>$days];
        }
        $connection=$store->connection($company,$provider);
        if(!$connection)return null;
        $key=match($provider){
            'pazarama'=>PazaramaCommissionStore::PROVIDER,'koctas'=>'koctas',default=>UpcomingPayoutAdapter::stateKey($provider),
        };
        $row=(new FinanceStore($this->db))->state($company,$key);
        if(!$row)return null;
        $state=json_decode($row['payload'],true,64,JSON_THROW_ON_ERROR);
        if($provider==='koctas'){
            if(($state['publishedConnection']??null)!==$connection||empty($state['billingSummary']))return null;
            return ['days'=>array_map(static fn(array $fields)=>[$fields],$state['billingSummary']),
                'from'=>$state['publishedFrom'],'to'=>$state['publishedThrough']];
        }
        $p=$state['published']??[];
        if($provider==='pazarama'){
            if(($p['sourceVersion']??null)!==$connection||empty($p['components']))return null;
            return ['days'=>$p['components'],'from'=>$p['from'],'to'=>$p['to'],'unreconciled'=>$p['unreconciled']??[],
                'checks'=>$p['checks']??[],'totals'=>$p['totals']??[]];
        }
        if(($p['connection']??null)!==$connection)return null;
        $data=$p[$provider==='n11'?'settlementTotals':'transactionTotals']??null;
        $history=$state['history']??[];
        if($provider==='hepsiburada' && ($data['version']??null)===1 && ($history['connection']??null)===$connection
            && $history['to']===(new \DateTimeImmutable($data['from']))->modify('-1 day')->format('Y-m-d')){
            $data['from']=$history['from'];
            $data['days']+=$history['days'];
            $data['skipped']+=$history['skipped'];
            if(isset($state['historyError']))$data['skipped']++;
        }
        return ($data['version']??null)===1?$data:null;
    }

    private static function lines(string $provider,array $values):iterable
    {
        if($provider==='pazarama'){
            foreach(self::PAZ as $key=>$label)yield ['Hareket',$label,$values[$key]??null];
        }elseif($provider==='n11'){
            foreach(['sent'=>'Gönderildi','pending'=>'Bekliyor','estimated'=>'Tahmini'] as $state=>$status){
                if(!isset($values[$state]))continue;
                foreach(['paymentCents'=>'Brüt ödeme','deductionCents'=>'Toplam kesinti','netCents'=>'Net ödeme'] as $key=>$label){
                    yield [$status,$label,$values[$state][$key]??null];
                }
            }
        }elseif($provider==='hepsiburada'){
            foreach(['Paid'=>'Ödendi','WillBePaid'=>'Bekliyor'] as $state=>$status){
                foreach($values[$state]??[] as $type=>$entry){
                    if(isset(self::HB[$type]))yield [$status,self::HB[$type],$entry['amountCents']??null];
                    elseif($type==='unknown')foreach(['income'=>'Diğer gelir','expense'=>'Diğer gider'] as $sign=>$label){
                        if(isset($entry[$sign]))yield [$status,$label,$entry[$sign]['amountCents']??null];
                    }
                }
            }
        }else{
            foreach($values as $fields)foreach(MiraklFinanceSummary::labels() as $key=>$label){
                yield ['Ekstre',$label,$fields[$key]??null];
            }
        }
    }
}

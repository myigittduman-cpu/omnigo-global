<?php
declare(strict_types=1);
namespace Omnigo;

use DateTimeImmutable;
use DateTimeZone;

/** Only finalized, requested adjustments are deducted. Operator entries are handled separately. */
final class SalesDecisionEvidence
{
    private const EMPTY=['customer'=>0,'panel'=>0,'platform'=>0,'lines'=>[]];
    private const NO_REFUND=['returned'=>0,'lines'=>[]];
    private ?array $directCancellations=null;
    private ?array $claims=null;
    private ?array $shopifyReturns=null;
    private array $pazarama=[];

    public function __construct(private Database $db,private int $company,private string $provider,
        private ?DeliveryCipher $cipher=null,private ?array $receipts=null){}

    /** A paid amount and an independent request must agree on the original order and product. */
    public function refunds(array $source):array
    {
        $amount=$source['returnCents']??null;
        $gross=$source['grossCents']??null;
        $cancel=$source['cancelCents']??null;
        $id=$source['externalId']??null;
        $time=$source['createdAt']??null;
        if(!is_int($amount)||$amount<1||!is_int($gross)||!is_int($cancel)||$cancel<0||$amount>$gross-$cancel
            ||($source['orders']??1)!==1||($source['refundsVerified']??true)!==true||(!is_string($id)&&!is_int($id))
            ||trim((string)$id)===''||!is_string($time))return self::NO_REFUND;
        try{
            if(SalesCalendar::day($time)<SalesPolicy::START)return self::NO_REFUND;
            if($this->provider==='shopify'){
                if($cancel!==0||$amount!==$gross||($source['orders']??null)!==1)return self::NO_REFUND;
                $this->shopifyReturns??=ShopifyReturnEvidence::confirmed($this->db,$this->company);
                $match=$this->shopifyReturns[$id]??null;
                // Shopify sales have no product amounts, so never allocate a refund across lines.
                return $match===[$time,$gross]?['returned'=>$amount,'lines'=>[]]:self::NO_REFUND;
            }
            if(empty($source['products'])||!is_array($source['products']))return self::NO_REFUND;
            $this->claims??=$this->claimIndex();
            $claims=$this->claims[$id]??[];
            if(!$claims)return self::NO_REFUND;
            if($this->provider==='amazontr')return self::amazonRefund($source,$claims);
            $keys=$this->lineKeys($source);
            $seen=$lines=[];
            $total=0;
            foreach($source['products'] as $index=>$line){
                $key=$keys[$index]??'';
                if($key!==''&&isset($seen[$key]))return self::NO_REFUND;
                $seen[$key]=true;
                $value=$line['returnCents']??null;
                if(!is_int($value)||$value<0)return self::NO_REFUND;
                if(!$value)continue;
                $total+=$value;
                if(empty($claims[$key])||!is_int($line['grossCents']??null)||!is_int($line['cancelCents']??null)
                    ||$line['cancelCents']<0||$value>$line['grossCents']-$line['cancelCents'])continue;
                $matched=$this->refundAmount($line,$claims[$key],$time);
                if($matched>0)$lines[$index]=$matched;
            }
            return $total===$amount?['returned'=>array_sum($lines),'lines'=>$lines]:self::NO_REFUND;
        }catch(\Throwable $error){
            error_log('Return decision unavailable ('.get_class($error).')');
            return self::NO_REFUND;
        }
    }

    /** Do not use the display list: it also contains synthetic rows derived from order status. */
    private function claimIndex():array
    {
        if($this->provider==='trendyol'){
            $state=(new TrendyolClaimStore($this->db))->read($this->company);
        }elseif(in_array($this->provider,['hepsiburada','n11','idefix','pazarama','koctas'],true)){
            $row=$this->db->one('SELECT payload FROM records WHERE company_id=? AND kind=?',[$this->company,'sync_'.$this->provider]);
            $state=json_decode($row['payload']??'{}',true,64,JSON_THROW_ON_ERROR);
            if($this->provider==='hepsiburada')$state=$state['financial']??[];
        }elseif(in_array($this->provider,['amazontr','ciceksepeti','teknosa','mediamarkt'],true)){
            $state=['returnRequests'=>DirectMarketplaceHealth::requestSnapshot($this->db,$this->company,$this->provider)];
        }else{
            // PTT has order statuses only. They are not independent return requests.
            return [];
        }
        if(!empty($state['returnRequestError']))return [];
        $items=$state['returnRequests']['items']??[];
        if(in_array($this->provider,['koctas','hepsiburada','idefix','trendyol'],true)){
            $scan=$state['returnRequests']??[];
            // Catch-up scans keep source claims only until the next complete scan covers them.
            try{
                $items=NewReturnRecords::merge($this->db,$this->company,$this->provider,$items,
                    $scan['checkedAt']??null,$scan['through']??null);
            }catch(\Throwable $error){
                // An unreadable optional feed must not displace the verified automatic snapshot.
                error_log('Supplemental return evidence unavailable ('.get_class($error).')');
            }
        }
        $unique=$conflict=$index=[];
        foreach($items as $item){
            $id=(string)($item['id']??'');
            if($id===''||($item['kind']??'return')!=='return'||($item['recordType']??'')==='order_line')continue;
            if(isset($unique[$id])&&$unique[$id]!==$item)$conflict[$id]=true;
            $unique[$id]=$item;
        }
        foreach($unique as $id=>$item){
            $order=(string)($item['orderNumber']??'');
            $line=(string)($this->provider==='n11'?($item['orderLineId']??''):($item['lineId']??''));
            if($order===''||$line===''||isset($conflict[$id]))continue;
            $status=$item['status']??null;
            if($this->provider==='hepsiburada'){
                $refund=$state['refunds'][$id]??[];
                if($refund&&(($refund['orderNumber']??null)!==$order||($refund['lineId']??null)!==$line
                    ||($refund['amountCents']??null)!==($item['amountCents']??null)))continue;
                $item['claimType']??=$refund['claimType']??null;
            }
            $approved=match($this->provider){
                'hepsiburada'=>$status==='Refunded'&&HepsiburadaClaims::reportsReturn($item)
                    &&strcasecmp(trim((string)($item['claimType']??'')),'UndeliveredProduct')!==0,
                'n11'=>$status==='APPROVED',
                'trendyol'=>$status==='Accepted'&&!empty($item['claimId']),
                'idefix'=>$status==='approved'&&!empty($item['claimId']),
                'pazarama'=>in_array($status,['8','10'],true)&&!empty($item['claimId']),
                'koctas','mediamarkt','teknosa'=>$status==='CLOSED'&&!empty($item['claimId'])
                    &&empty($item['rejectionReason'])&&($item['compliant']??true)===true,
                'amazontr'=>in_array($status,['return:authorized','return:approved'],true)&&!empty($item['claimId']),
                'ciceksepeti'=>$status==='Bayi Onay',
                default=>false,
            };
            if($approved)$index[$order][$line][]=$item;
        }
        return $index;
    }

    private function refundAmount(array $line,array $claims,string $time):int
    {
        $qty=$line['quantity']??null;
        if(!is_int($qty)||$qty<1)return 0;
        $units=$amount=0;
        foreach($claims as $claim){
            if(!empty($claim['orderedAt'])&&SalesCalendar::day($claim['orderedAt'])!==SalesCalendar::day($time))return 0;
            if(!empty($claim['createdAt'])&&in_array($this->provider,['koctas','mediamarkt','teknosa'],true)
                &&strtotime($claim['createdAt'])<strtotime($time))return 0;
            $count=$claim['quantity']??null;
            if($qty===1&&$count===null&&in_array($this->provider,['idefix','pazarama','ciceksepeti'],true))$count=1;
            if(!is_int($count)||$count<=0||$count>$qty-$units)return 0;
            $units+=$count;
            if($this->provider==='hepsiburada'||$this->provider==='idefix'){
                $paid=$claim['amountCents']??null;
                if(!is_int($paid)||$paid<=0||$paid>$line['returnCents']-$amount)return 0;
                $amount+=$paid;
            }
        }
        if($amount>0)return $amount;
        // n11 uses the original invoiced amount, not the buyer's discounted claim amount.
        $net=$line['netQuantity']??null;
        $cancel=$line['cancelledQuantity']??($line['cancelCents']===0?0:null);
        // Mirakl sometimes omits the quantity from a paid refund. Require exact RT11 quantities
        // and the full settled line amount. A partial payment must never imply a quantity.
        if($net===null&&in_array($this->provider,['koctas','mediamarkt','teknosa'],true)
            &&$units===$qty&&$cancel===0&&$line['cancelCents']===0&&$line['returnCents']===$line['grossCents'])return $line['returnCents'];
        if(!is_int($net)||!is_int($cancel)||$net<0||$cancel<0||$units!==$qty-$net-$cancel)return 0;
        return $line['returnCents'];
    }

    /** Some older sales projections omit line IDs. Recover them only via unique matching package lines. */
    private function lineKeys(array $source):array
    {
        $keys=[];
        foreach($source['products'] as $index=>$line)$keys[$index]=(string)($line['lineId']??'');
        if(!in_array('',$keys,true)||!in_array($this->provider,['koctas','n11'],true))return $keys;
        $id=(string)$source['externalId'];
        $n11=$this->provider==='n11';
        $provider=$n11?'n11':'Koçtaş';
        $condition=$n11?"LIKE ? ESCAPE '!'":'= ?';
        $match=$n11?strtr($id,['!'=>'!!','%'=>'!%','_'=>'!_']).':%':$id;
        $rows=$this->db->run("SELECT external_id,payload FROM delivery_orders WHERE company_id=? AND provider=? AND external_id $condition",
            [$this->company,$provider,$match]);
        $cipher=$this->cipher??=new DeliveryCipher(dirname(__DIR__).'/storage/backup.key');
        $identities=[];
        foreach($rows as $row){
            $order=$cipher->open($this->company,'order:'.$provider.':'.$row['external_id'],$row['payload']);
            if(($order['provider']??null)!==$provider||($order['orderNumber']??null)!==$id||!empty($order['details']['superseded']))continue;
            foreach($order['details']['products']??[] as $line){
                if(empty($line['lineId'])||empty($line['sku'])||($line['status']??'')==='Unpacked')continue;
                $identities[$line['sku']][$line['quantity']][$line['amountCents']??''][]=(string)$line['lineId'];
            }
        }
        foreach($source['products'] as $index=>$line){
            $options=$identities[$line['sku']??''][$line['quantity']??''][$line['grossCents']??'']??[];
            if($keys[$index]===''&&count($options)===1)$keys[$index]=$options[0];
        }
        return $keys;
    }

    /** The Amazon ledger only verifies the order total. Require a complete set of matching request lines. */
    private static function amazonRefund(array $source,array $claims):array
    {
        if($source['returnCents']!==$source['grossCents']||$source['cancelCents']!==0)return self::NO_REFUND;
        foreach($source['products'] as $index=>$line){
            $key=$line['lineId']??'';
            if(!isset($claims[$key])||count($claims[$key])!==1||!is_int($line['quantity']??null)||$line['quantity']<=0
                ||($claims[$key][0]['quantity']??null)!==$line['quantity'])return self::NO_REFUND;
            unset($claims[$key]);
        }
        if($claims)return self::NO_REFUND;
        return ['returned'=>$source['returnCents'],'lines'=>count($source['products'])===1?[$index=>$source['returnCents']]:[]];
    }

    /** A missing actor never means the seller cancelled. Amounts are integer cents. */
    public function classify(array $source):array
    {
        $cancel=$source['cancelCents']??null;
        $gross=$source['grossCents']??null;
        $id=$source['externalId']??null;
        $time=$source['createdAt']??null;
        if(!is_int($cancel)||$cancel<1||!is_int($gross)||$cancel>$gross||($source['orders']??1)!==1
            ||(!is_string($id)&&!is_int($id))||trim((string)$id)===''||!is_string($time)
            ||!preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}/D',$time)
            ||empty($source['products'])||!is_array($source['products']))return self::EMPTY;
        try{
            $zone=new DateTimeZone('Europe/Istanbul');
            $at=(new DateTimeImmutable($time,$zone))->setTimezone($zone);
            if(DateTimeImmutable::getLastErrors()!==false||$at->format('Y-m-d')<SalesPolicy::START)return self::EMPTY;
            $returned=$source['returnCents']??0;
            if(!is_int($returned)||$returned<0||$returned>$gross-$cancel)return self::EMPTY;
            if(in_array($this->provider,['amazontr','ciceksepeti'],true))return $this->directCancellation($source,(string)$id);
            if(!in_array($this->provider,['hepsiburada','trendyol','idefix','n11','pazarama'],true))return self::EMPTY;
            return $this->match($source,(string)$id,$at);
        }catch(\Throwable $error){
            error_log('Sales decision unavailable ('.get_class($error).')');
            return self::EMPTY;
        }
    }

    private function match(array $source,string $id,DateTimeImmutable $at):array
    {
        $total=$quantity=0;
        $seen=$matched=[];
        foreach($source['products'] as $index=>$line){
            $amount=$line['cancelCents']??null;
            $key=(string)($line['lineId']??'');
            if($this->provider==='pazarama')$key=PazaramaSalesMapper::id($key);
            if($key!==''&&isset($seen[$key]))return self::EMPTY;
            $seen[$key]=true;
            if($amount===0)continue;
            $qty=$line['quantity']??null;
            if(!is_int($amount)||$amount<1||$amount!==($line['grossCents']??null)||($line['returnCents']??null)!==0
                ||!is_int($qty)||$qty<1||($this->provider!=='n11'&&trim($key)===''))return self::EMPTY;
            $total+=$amount;
            $quantity+=$qty;
            $matched[$index]=compact('amount','qty','key');
        }
        if($total!==$source['cancelCents'])return self::EMPTY;
        $proof=match($this->provider){
            'pazarama'=>$this->pazarama(PazaramaSalesMapper::id($id),$at),
            'n11'=>$this->receipt($id,$at,'',$quantity,$total),
            default=>null,
        };
        $result=self::EMPTY;
        foreach($matched as $index=>['amount'=>$amount,'qty'=>$qty,'key'=>$key]){
            $line=$source['products'][$index];
            if($this->provider==='pazarama'){
                $actor=($proof[$key]??null)===$qty?'customer':null;
            }elseif($this->provider==='n11'){
                $actor=$proof;
            }else{
                if(($line['shippingState']??null)!=='cancelled'||($line['cancelledQuantity']??null)!==$qty)continue;
                if($this->provider==='hepsiburada'){
                    $actor=match($line['sourceStatus']??null){
                        'CancelledByCustomer'=>'customer','CancelledBySap'=>'platform',default=>null,
                    };
                }else{
                    $actor=$this->receipt($id,$at,$key,$qty,$amount);
                    if(isset($line['cancelledBy'])&&$actor!==self::actor($line['cancelledBy']))$actor=null;
                }
            }
            if($actor!==null)self::add($result,$index,$actor,$amount);
        }
        return $result;
    }

    private static function actor(mixed $code):?string
    {
        return match($code){'CUSTOMER'=>'customer','OPERATOR'=>'platform',default=>null};
    }

    private static function add(array &$result,int|string $index,string $actor,int $amount):void
    {
        $result[$actor]+=$amount;
        if($actor==='customer')$result['lines'][$index]=['customer'=>$amount,'panel'=>0];
    }

    private function receipt(string $id,DateTimeImmutable $at,string $line,int $quantity,int $amount):?string
    {
        $this->receipts??=ClosingCancellationEvidence::receipts();
        if(!$this->receipts)return null;
        $key=hash('sha256',json_encode([$this->company,$this->provider,$id,$at->getTimestamp(),$line,$quantity,$amount],JSON_THROW_ON_ERROR));
        return self::actor($this->receipts[$key]??null);
    }

    /** Require a previously observed cancellation request (18) followed by final status 6. */
    private function pazarama(string $id,DateTimeImmutable $at):array
    {
        $cacheKey=$id.':'.$at->getTimestamp();
        if(isset($this->pazarama[$cacheKey]))return $this->pazarama[$cacheKey];
        $this->pazarama[$cacheKey]=[];
        $rows=$this->db->all('SELECT external_id,payload FROM delivery_orders WHERE company_id=? AND provider=? AND external_id IN (?,?)',
            [$this->company,'Pazarama',$id,strtoupper($id)]);
        if(count($rows)!==1)return [];
        $row=$rows[0];
        $cipher=$this->cipher??=new DeliveryCipher(dirname(__DIR__).'/storage/backup.key');
        $order=$cipher->open($this->company,'order:Pazarama:'.$row['external_id'],$row['payload']);
        if(($order['provider']??null)!=='Pazarama'||strtolower($order['externalId']??'')!==$id
            ||($order['createdAt']??'')!==$at->format('Y-m-d H:i'))return [];
        $requests=array_fill_keys(array_map('strtolower',$order['cancellationRequestHistory']??[]),true);
        $seen=$approved=[];
        foreach($order['details']['products']??[] as $line){
            $key=PazaramaSalesMapper::id($line['lineId']??null);
            if(isset($seen[$key]))return [];
            $seen[$key]=true;
            if(isset($requests[$key])&&(string)($line['status']??'')==='6'
                &&($line['cancelledQuantity']??null)===($line['quantity']??null))$approved[$key]=$line['quantity']??null;
        }
        return $this->pazarama[$cacheKey]=$approved;
    }

    private function directCancellationIndex():array
    {
        $snapshot=DirectMarketplaceHealth::requestSnapshot($this->db,$this->company,$this->provider,includeDecision:true);
        $index=[];
        foreach($snapshot['items']??[] as $item){
            if(($item['kind']??null)!=='cancellation')continue;
            $order=$item['orderNumber']??'';
            $key=$item['lineId']??'';
            if($order===''||$key===''||($item['id']??null)!==$order.':'.$key)continue;
            $proof=$item['_decision']??[];
            $request=$proof['requester']??null;
            $actor=null;
            $status=$item['status']??null;
            if($this->provider==='ciceksepeti'&&$status==='Bayi Onay')$actor='customer';
            if($this->provider==='amazontr'&&$status==='executed'){
                $execution=$proof['actor']??null;
                if(in_array($execution,['BUYER','MERCHANT','AMAZON'],true)&&in_array($request,['BUYER','AMAZON'],true))$actor='customer';
                elseif($execution==='AMAZON')$actor='platform';
            }
            if(array_key_exists($key,$index[$order]??[])&&$index[$order][$key]!==$actor)$actor=null;
            $index[$order][$key]=$actor;
        }
        return $index;
    }

    /** Direct projections lack line prices. Never prorate a total across unknown lines. */
    private function directCancellation(array $source,string $id):array
    {
        if(($source['state']??null)!=='CANCELED'||$source['cancelCents']!==$source['grossCents']||($source['returnCents']??0)!==0)return self::EMPTY;
        $this->directCancellations??=$this->directCancellationIndex();
        $proof=$this->directCancellations[$id]??[];
        $actor=null;
        foreach($source['products'] as $index=>$line){
            $key=(string)($line['lineId']??'');
            $qty=$line['quantity']??null;
            if(!is_int($qty)||$qty<=0||($line['cancelledQuantity']??null)!==$qty||!isset($proof[$key])
                ||($actor!==null&&$proof[$key]!==$actor))return self::EMPTY;
            $actor=$proof[$key];
            unset($proof[$key]);
        }
        if($proof||$actor===null)return self::EMPTY;
        $result=self::EMPTY;
        if(count($source['products'])===1)self::add($result,$index,$actor,$source['cancelCents']);
        else $result[$actor]=$source['cancelCents'];
        return $result;
    }
}

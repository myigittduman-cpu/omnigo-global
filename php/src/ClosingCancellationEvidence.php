<?php
declare(strict_types=1);
namespace Omnigo;

/** Match final cancellations from the exact sales rows included in the report. */
final class ClosingCancellationEvidence
{
    private array $seen=[];
    private int $buyer=0;
    private int $checked=0;

    public function __construct(private int $company, private array $receipts) {}

    /** Historical receipts contain only opaque fingerprints and an actor, never order or buyer details. */
    public static function receipts():array
    {
        $path=dirname(__DIR__).'/storage/month-closing-evidence.json';
        if(!is_file($path))return [];
        try{
            $bytes=file_get_contents($path);
            if($bytes===false)throw new \RuntimeException('Cannot read closing evidence');
            $data=json_decode($bytes,true,8,JSON_THROW_ON_ERROR);
            if(!is_array($data))throw new \UnexpectedValueException();
            foreach($data as $key=>$actor){
                if(!preg_match('/^[a-f0-9]{64}$/D',(string)$key)||!in_array($actor,['CUSTOMER','SELLER','OPERATOR'],true)){
                    throw new \UnexpectedValueException();
                }
            }
            return $data;
        }catch(\Throwable $error){
            throw new \RuntimeException('Invalid closing evidence',0,$error);
        }
    }

    public function observe(string $provider,array $order):void
    {
        if(!in_array($provider,['idefix','trendyol','n11'],true))return;
        $ref=(string)($order['externalId']??'');
        $amount=$order['cancelCents']??null;
        if(!is_int($amount)||$amount<=0)return;
        $this->checked+=$amount;
        if($ref===''||empty($order['createdAt']))return;
        if(isset($this->seen[$ref]))throw new \UnexpectedValueException('Repeated cancellation');
        $this->seen[$ref]=true;
        $at=(new \DateTimeImmutable($order['createdAt']))->getTimestamp();
        $key=fn(string $line,int $qty,int $cents):string=>hash('sha256',json_encode(
            [$this->company,$provider,$ref,$at,$line,$qty,$cents],JSON_THROW_ON_ERROR));
        $sum=$quantity=$customer=0;
        $lines=[];
        foreach($order['products']??[] as $row){
            $value=$row['cancelCents']??null;
            if($value===0)continue;
            $qty=$row['quantity']??null;
            if(!is_int($qty)||$qty<=0||!is_int($value)||$value<=0||$value!==($row['grossCents']??null)
                ||($row['returnCents']??null)!==0)return;
            $sum+=$value;
            $quantity+=$qty;
            // Older n11 sales projections have no line id. Require an exact complete claim match.
            if($provider==='n11')continue;
            $line=(string)($row['lineId']??'');
            if($line===''||isset($lines[$line])||$qty!==1||($row['cancelledQuantity']??null)!==1)return;
            $lines[$line]=true;
            if($provider==='trendyol'){
                $actor=$row['cancelledBy']??$this->receipts[$key($line,$qty,$value)]??null;
                if($actor==='CUSTOMER'&&($row['shippingState']??null)==='cancelled')$customer+=$value;
            }
        }
        if($sum!==$amount)return;
        // IdefixOrderMapper preserves shipment_cancelled as CANCELED and shipment_unsupplied as REFUSED.
        if($provider==='idefix'&&($order['state']??null)==='CANCELED'&&$amount===($order['grossCents']??null)
            &&($order['returnCents']??null)===0)$customer=$sum;
        if($provider==='n11'&&($this->receipts[$key('',$quantity,$amount)]??null)==='CUSTOMER')$customer=$sum;
        $this->buyer+=$customer;
    }

    public function buyer(int $total):int
    {
        if($this->checked!==$total||$this->buyer>$total)throw new \UnexpectedValueException('Closing evidence mismatch');
        return $this->buyer;
    }
}

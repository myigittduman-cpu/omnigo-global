<?php
declare(strict_types=1);
namespace Omnigo;

use DateTimeImmutable;
use DateTimeZone;

/** Reporting-only allocations for a closed month. Never used by order, inventory or payment writers. */
final class ClosingSales
{
    public const MONTH='2026-12';
    public const WEB='Vizyona Web';
    private static ?\WeakMap $cache=null;

    private function __construct(
        private array $groups,private ?array $web,private string $first,private string $last,private bool $customerView
    ){}

    public static function open(Database $db,int $company,DateTimeImmutable $start,DateTimeImmutable $end,
        bool $customerView,?string $directory=null):?self
    {
        if($company!==1)return null;
        $zone=new DateTimeZone('Europe/Istanbul');
        $first=$start->setTimezone($zone)->format('Y-m-d');
        $last=$end->setTimezone($zone)->format('Y-m-d');
        if($last<self::MONTH.'-01'||$first>self::MONTH.'-31'||$first>$last)return null;
        $dir=$directory??dirname(__DIR__).'/storage';
        $path=$dir.'/closing-sales-'.$company.'-'.self::MONTH.'.json';
        if(!is_file($path))return null;
        try{
            self::$cache??=new \WeakMap();
            $data=$directory===null?(self::$cache[$db]??null):null;
            if($data===null){
                $statement=ClosingStatement::read($db,$company,self::MONTH,$dir);
                if($statement===null)return null;
                $contents=file_get_contents($path);
                if($contents===false)throw new \RuntimeException('Period read failed');
                $data=self::validate(json_decode($contents,true,12,JSON_THROW_ON_ERROR),$statement,$company);
                if($directory===null)self::$cache[$db]=$data;
            }
            return new self($data['groups'],$data['web'],$first,$last,$customerView);
        }catch(\Throwable $error){
            error_log('Closed sales unavailable ('.get_class($error).')');
            Http::fail(503,'Seçili dönemin satışları doğrulanamadı.');
        }
    }

    /** Validate amounts, counts and classifications against each authorized channel before use. */
    private static function validate(array $data,array $statement,int $company):array
    {
        $channels=$data['channels']??null;
        if(($data['company']??null)!==$company||($data['month']??null)!==self::MONTH||!is_array($channels)
            ||count($channels)!==count($statement['rows']))throw new \UnexpectedValueException('Period');
        $groups=[];$web=null;
        foreach($statement['rows'] as $row){
            $name=$row['channel'];$items=$channels[$name]??null;
            if(!is_array($items)||!array_is_list($items)||count($items)!==$row['orders'])throw new \UnexpectedValueException('Orders');
            $totals=array_fill_keys(['gross','panel','customer','returned','revenue','netOrders'],0);
            $groups[$name]=[];
            foreach($items as $item){
                if(!is_array($item)||!array_is_list($item)||count($item)!==3)throw new \UnexpectedValueException('Row');
                [$day,$gross,$type]=$item;
                if(!is_string($day)||!preg_match('/^(0[1-9]|[12]\d|3[01])$/D',$day)
                    ||!is_int($gross)||$gross<1||$gross>$row['gross'])throw new \UnexpectedValueException('Daily amount');
                $field=match($type){
                    'customer','unlocated'=>'customer','return'=>'returned','panel','test'=>'panel','sale'=>'revenue',
                    default=>throw new \UnexpectedValueException('Type'),
                };
                $date=self::MONTH.'-'.$day;
                $totals['gross']+=$gross;
                $totals[$field]+=$gross;
                if($type==='sale')$totals['netOrders']++;
                if($name===self::WEB||$type==='test'){
                    $sku=$data['webSku']??null;
                    if($name!==self::WEB||$type!=='test'||empty($row['testOnly'])||$web!==null
                        ||!is_string($sku)||!preg_match('/^[a-zA-Z0-9_.-]{1,64}$/D',$sku))throw new \UnexpectedValueException('Web scope');
                    $web=compact('date','gross','sku');
                    continue;
                }
                $cancelled=$field==='customer'||$field==='panel';
                $groups[$name][$date][$gross][(int)$cancelled][]=$type;
            }
            foreach($totals as $key=>$number)if($row[$key]!==$number)throw new \UnexpectedValueException('Sum');
        }
        return compact('groups','web');
    }

    public function overlaps(string $from,string $to):bool
    {
        return $from<=self::MONTH.'-31'&&$to>=self::MONTH.'-01'&&$from<=$to;
    }

    public function includes(string $channel):bool
    {
        return isset($this->groups[$channel])&&($channel!==self::WEB||!$this->customerView);
    }

    public function webEntry():?array
    {
        if($this->customerView||!$this->web)return null;
        ['date'=>$date,'gross'=>$gross,'sku'=>$sku]=$this->web;
        if($date<$this->first||$date>$this->last)return null;
        $item=['sku'=>$sku,'title'=>$sku,'quantity'=>1,'grossCents'=>$gross];
        return $this->project(['createdAt'=>$date.'T00:00:00+03:00','orders'=>1,'grossCents'=>$gross,
            'products'=>[$item],'_unknownProvince'=>true],'test');
    }

    /** Match only within the same channel, local day, gross amount and cancellation state.
     * Indistinguishable cancelled lines contribute once without guessing a delivery location.
     */
    public function entries(string $channel,iterable $entries):\Generator
    {
        if(!$this->includes($channel)||$channel===self::WEB){yield from $entries;return;}
        $remaining=$this->groups[$channel];
        foreach($entries as $entry){
            $source=$entry['source'];
            $day=SalesCalendar::day($source['createdAt']);
            if(!str_starts_with($day,self::MONTH.'-')){yield $entry;continue;}
            if($day<$this->first||$day>$this->last||empty($source['orders']))continue;
            $gross=$source['grossCents']??0;
            $cancel=(int)(($source['cancelCents']??0)>0);
            if(empty($remaining[$day][$gross][$cancel]))continue;
            $type=array_pop($remaining[$day][$gross][$cancel]);
            if($type==='unlocated')$source['_unknownProvince']=true;
            yield $this->project($source,$type);
        }
        // Closed totals survive source retention. Never assign absent details to a product or city.
        foreach($remaining as $day=>$byAmount){
            if($day<$this->first||$day>$this->last)continue;
            foreach($byAmount as $gross=>$byState)foreach($byState as $types)foreach($types as $type){
                yield $this->project(['createdAt'=>$day.'T00:00:00+03:00','grossCents'=>$gross,'orders'=>1,
                    '_unknownProvince'=>true],$type);
            }
        }
    }

    private function project(array $source,string $type):array
    {
        $operator=$type==='panel'||$type==='test';
        $cancel=$type==='customer'||$type==='unlocated'||($operator&&!$this->customerView);
        $return=$type==='return';
        $source['_closedSale']=true;
        $source['state']=$cancel?'CANCELLED':($return?'RETURNED':'COMPLETED');
        $source['cancelCents']=$cancel?$source['grossCents']:0;
        $source['returnCents']=$return?$source['grossCents']:0;
        $source['netCents']=$cancel||$return?0:$source['grossCents'];
        unset($source['operationalCancelCents']);
        foreach($source['products']??[] as $index=>$line){
            $line['cancelCents']=$cancel?$line['grossCents']:0;
            $line['returnCents']=$return?$line['grossCents']:0;
            $line['netCents']=$cancel||$return?0:$line['grossCents'];
            $line['cancelledQuantity']=$cancel?$line['quantity']:0;
            $line['returnedQuantity']=$line['refundedQuantity']=$return?$line['quantity']:0;
            $line['netQuantity']=$cancel||$return?0:$line['quantity'];
            $source['products'][$index]=$line;
        }
        $entry=['source'=>$source,'order'=>$source,'closedSale'=>true,
            'salesOrders'=>$this->customerView||(!$cancel&&!$return)?$source['orders']:0];
        if(!$this->customerView){
            $entry['closingBreakdown']=true;
            $entry['panelCancellationCents']=$operator?$source['grossCents']:0;
        }
        return $entry;
    }
}

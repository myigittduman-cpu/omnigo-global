<?php
declare(strict_types=1);
namespace Omnigo;

/** Merchant statements are independent of order revenue and manual bank confirmations. */
final class FiestaPaytrPayouts
{
    private const COMPANY=4;
    private const PROJECT=FiestaWebOrders::PROJECT;
    private const TTL=1800;
    private const ENDPOINT='https://www.paytr.com/rapor/odeme-dokumu';

    public function __construct(private string $storage,private DeliveryCipher $cipher,private ?\Closure $transport=null){}

    public static function local():self
    {
        $storage=dirname(__DIR__).'/storage';
        return new self($storage,new DeliveryCipher($storage.'/backup.key'));
    }

    public static function matches(Database $db,int $company):bool
    {
        return $company===self::COMPANY&&(new UpcomingPayoutStore($db))->fiesta()===$company
            &&(bool)$db->one('SELECT project_key FROM website_projects WHERE company_id=? AND project_key=?',[$company,self::PROJECT]);
    }

    public static function attach(Database $db,array $user,int $company,array $report):array
    {
        if($company!==self::COMPANY||($report['channel']??'')!=='all'||!empty($user['websiteOnly'])
            ||!(($user['role']??'')==='admin'||(($user['role']??'')==='client'&&(int)($user['company_id']??0)===$company)))return $report;
        try{
            if(!self::matches($db,$company)||!(new CustomerPermissions($db,$company))->allows($user,'payments'))return $report;
            $from=$report['from'];$to=$report['to'];
            $service=self::local();
            $result=$service->period($from,$to);
            $today=new \DateTimeImmutable('today',new \DateTimeZone('Europe/Istanbul'));
            $day=$today->format('Y-m-d');
            if($from<=$day&&$day<=$to&&$result['state']==='ready'){
                $next=$service->nextScheduled($today);
                if($next!==null&&$next['date']>$to)$result['next']=$next;
            }
            if($user['role']!=='admin'){
                foreach($result['rows'] as &$row)unset($row['salesCents'],$row['returnCents']);
                unset($row);
            }
        }catch(\Throwable $e){
            error_log('Fiesta PayTR statement unavailable: '.get_class($e));
            $result=['state'=>'unavailable','rows'=>[]];
        }
        if(isset($report['upcoming']))$report['upcoming']['fiestaPaytr']=$result;
        else $report['fiestaPaytr']=$result;
        return $report;
    }

    private function nextScheduled(\DateTimeImmutable $today):?array
    {
        try{
            $period=$this->period($today->format('Y-m-d'),$today->modify('last day of next month')->format('Y-m-d'));
            if($period['state']!=='ready')return null;
            foreach($period['rows'] as $row){
                if($row['kind']==='scheduled'&&$row['currency']==='TRY'&&$row['netCents']>0)
                    return ['date'=>$row['date'],'netCents'=>$row['netCents']];
            }
        }catch(\Throwable){error_log('Fiesta PayTR future period unavailable');}
        return null;
    }

    private static function cents(mixed $value):int
    {
        if(!is_int($value)&&!is_float($value)&&!is_string($value))throw new \UnexpectedValueException('Invalid amount');
        if(is_float($value)){
            if(!is_finite($value)||abs(round($value,2)-$value)>0.0000001)throw new \UnexpectedValueException('Invalid precision');
            $value=number_format($value,2,'.','');
        }
        if(!preg_match('/^(-?)(\d{1,13})(?:\.(\d{1,2}))?$/D',(string)$value,$m))throw new \UnexpectedValueException('Invalid decimal');
        $n=(int)$m[2]*100+(int)str_pad($m[3]??'',2,'0');
        return $m[1]==='-'?-$n:$n;
    }

    private static function day(mixed $date):string
    {
        if(!is_string($date)||!preg_match('/^(\d{4})-(\d\d)-(\d\d)$/D',$date,$m)
            ||!checkdate((int)$m[2],(int)$m[3],(int)$m[1]))throw new \UnexpectedValueException('Invalid day');
        return $date;
    }

    private static function entry(mixed $date,mixed $currency,mixed $net,mixed $sales,mixed $returns,string $state):array
    {
        if(!is_string($currency)||!preg_match('/^[A-Z]{2,3}$/D',$currency))throw new \UnexpectedValueException('Invalid currency');
        return ['date'=>self::day($date),'currency'=>$currency==='TL'?'TRY':$currency,'kind'=>$state,
            'netCents'=>self::cents($net),'salesCents'=>self::cents($sales),'returnCents'=>self::cents($returns)];
    }

    public static function normalize(array $data):array
    {
        if(($data['status']??null)==='failed'&&empty($data['err_no'])
            &&empty($data['paid_list'])&&empty($data['future_payments']))return [];
        if(($data['status']??null)!=='success'||(!isset($data['paid_list'])&&!isset($data['future_payments'])))
            throw new \UnexpectedValueException('Statement unavailable');
        $paid=$data['paid_list']??[];$future=$data['future_payments']??[];
        if(!is_array($paid)||!is_array($future))throw new \UnexpectedValueException('Invalid statement');
        $rows=[];
        foreach($paid as $row){
            $rows[]=self::entry($row['date_paid']??null,$row['currency']??null,$row['net']??null,
                $row['sales']??null,$row['return']??null,'settled');
        }
        foreach(['net_amounts','sale_amounts','return_amounts'] as $field){
            if(isset($future[$field])&&!is_array($future[$field]))throw new \UnexpectedValueException('Invalid scheduled amounts');
        }
        if((!empty($future['sale_amounts'])||!empty($future['return_amounts']))&&empty($future['net_amounts']))
            throw new \UnexpectedValueException('Missing scheduled net amounts');
        foreach($future['net_amounts']??[] as $date=>$amounts){
            if(!is_array($amounts))throw new \UnexpectedValueException('Invalid scheduled currency');
            foreach($amounts as $currency=>$net){
                $rows[]=self::entry($date,$currency,$net,$future['sale_amounts'][$date][$currency]??0,
                    $future['return_amounts'][$date][$currency]??0,'scheduled');
            }
        }
        usort($rows,static fn($a,$b)=>[$a['date'],$a['currency'],$a['kind']]<=>[$b['date'],$b['currency'],$b['kind']]);
        return $rows;
    }

    private function request(array $config,string $from,string $to):array
    {
        if($this->transport)return ($this->transport)($from,$to);
        $id=$config['merchantId'];
        $body=['merchant_id'=>$id,'start_date'=>$from,'end_date'=>$to,
            'paytr_token'=>base64_encode(hash_hmac('sha256',$id.$from.$to.$config['merchantSalt'],$config['merchantKey'],true))];
        $ch=curl_init(self::ENDPOINT);
        if(!$ch)throw new \RuntimeException('PayTR transport unavailable');
        try{
            if(!curl_setopt_array($ch,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>http_build_query($body,'','&',PHP_QUERY_RFC3986),
                CURLOPT_CONNECTTIMEOUT=>3,CURLOPT_TIMEOUT=>8,CURLOPT_RETURNTRANSFER=>true,CURLOPT_FOLLOWLOCATION=>false,
                CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2]))throw new \RuntimeException('PayTR transport setup');
            $raw=curl_exec($ch);
            if(curl_getinfo($ch,CURLINFO_HTTP_CODE)!==200||!is_string($raw)||strlen($raw)>4000000)
                throw new \RuntimeException('PayTR report failed');
            return json_decode($raw,true,24,JSON_THROW_ON_ERROR);
        }finally{curl_close($ch);}
    }

    private function read(string $path,string $scope):array
    {
        $raw=file_get_contents($path);
        if($raw===false)throw new \RuntimeException('Cannot read encrypted data');
        return $this->cipher->open(self::COMPANY,$scope,$raw);
    }

    private function write(string $path,string $scope,array $record):void
    {
        $body=$this->cipher->seal(self::COMPANY,$scope,$record);
        $tmp=$path.'.'.bin2hex(random_bytes(8)).'.tmp';
        try{
            if(file_put_contents($tmp,$body,LOCK_EX)!==strlen($body)||!chmod($tmp,0600)||!rename($tmp,$path))
                throw new \RuntimeException('Cannot save encrypted report');
        }finally{if(is_file($tmp))unlink($tmp);}
    }

    private function month(string $month,array $config,bool $refresh):array
    {
        $key='fiesta-paytr-report-'.self::PROJECT.'-'.$month;
        $scope=$key.':'.$config['merchantId'];
        $path=$this->storage.'/'.$key.'.enc';
        $lock=fopen($path.'.lock','c');
        if(!$lock)throw new \RuntimeException('Report lock unavailable');
        $previous=null;
        try{
            $locked=flock($lock,LOCK_EX|LOCK_NB);
            if(is_file($path)){
                try{$previous=$this->read($path,$scope);}
                catch(\Throwable){error_log('Unreadable Fiesta PayTR snapshot');}
            }
            if(!$locked){
                if(!$previous)return ['state'=>'unavailable','rows'=>[]];
                if(time()-$previous['checkedAt']>=self::TTL)$previous['state']='stale';
                return $previous;
            }
            $now=time();
            if(!$refresh&&$previous&&$now-$previous['checkedAt']<self::TTL)return $previous;
            $start=$month.'-01';
            $end=(new \DateTimeImmutable($start))->format('Y-m-t');
            $all=self::normalize($this->request($config,$start,$end));
            // A provider response can include future dates outside the requested month.
            $rows=array_values(array_filter($all,static fn($row)=>substr($row['date'],0,7)===$month));
            $fresh=['state'=>'ready','checkedAt'=>time(),'rows'=>$rows];
            $this->write($path,$scope,$fresh);
            return $fresh;
        }catch(\Throwable $e){
            error_log('Fiesta PayTR refresh failed: '.get_class($e));
            if(!$previous)return ['state'=>'unavailable','rows'=>[]];
            $previous['state']='stale';
            return $previous;
        }finally{fclose($lock);}
    }

    /** Inspect both statement months without initiating a refresh or exposing financial details. */
    public function scheduleHealth(int $now):array
    {
        if(!is_file($this->storage.'/website-paytr-'.self::PROJECT.'.enc'))return ['state'=>'unavailable'];
        $day=(new \DateTimeImmutable('@'.$now))->setTimezone(new \DateTimeZone('Europe/Istanbul'));
        $config=$this->read($this->storage.'/website-paytr-'.self::PROJECT.'.enc','website-paytr:'.self::PROJECT);
        if(empty($config['directVerified'])||empty($config['merchantId'])||empty($config['merchantKey'])||empty($config['merchantSalt']))
            return ['state'=>'unavailable'];
        $oldest=$now;
        $count=0;
        foreach([$day->format('Y-m'),$day->modify('first day of next month')->format('Y-m')] as $month){
            $key='fiesta-paytr-report-'.self::PROJECT.'-'.$month;
            $path=$this->storage.'/'.$key.'.enc';
            if(!is_file($path))return ['state'=>'unavailable'];
            $data=$this->read($path,$key.':'.$config['merchantId']);
            $stamp=$data['checkedAt']??null;
            if(($data['state']??null)!=='ready'||!is_int($stamp)||$stamp<=0||$stamp>$now+60||
                !is_array($data['rows']??null)||!array_is_list($data['rows']))return ['state'=>'unavailable'];
            $oldest=min($oldest,$stamp);
            foreach($data['rows'] as $row){
                $date=self::day($row['date']??null);
                if(substr($date,0,7)!==$month||!in_array($row['kind']??null,['settled','scheduled'],true)
                    ||!is_int($row['netCents']??null)||empty($row['currency']))return ['state'=>'unavailable'];
                if($row['kind']==='scheduled'&&$date>=$day->format('Y-m-d')&&$row['netCents']>0)++$count;
            }
        }
        return ['state'=>$now-$oldest>=self::TTL?'stale':($count?'ready':'no_records'),
            'checkedAt'=>$oldest,'count'=>$count,'until'=>$day->modify('last day of next month')->format('Y-m-d')];
    }

    public function period(string $from,string $to,bool $refresh=false):array
    {
        $first=self::day($from);$last=self::day($to);
        $cursor=new \DateTimeImmutable(substr($first,0,7).'-01');
        $end=new \DateTimeImmutable(substr($last,0,7).'-01');
        if($first>$last||$cursor->modify('+12 months')<$end)throw new \InvalidArgumentException('Invalid period');
        $config=$this->read($this->storage.'/website-paytr-'.self::PROJECT.'.enc','website-paytr:'.self::PROJECT);
        if(empty($config['directVerified'])||empty($config['merchantId'])||empty($config['merchantKey'])||empty($config['merchantSalt']))
            throw new \RuntimeException('Missing PayTR configuration');
        $result=['state'=>'ready','from'=>$from,'to'=>$to,'checkedAt'=>time(),'rows'=>[]];
        while($cursor<=$end){
            $snapshot=$this->month($cursor->format('Y-m'),$config,$refresh);
            if($snapshot['state']==='unavailable')return ['state'=>'unavailable','rows'=>[]];
            if($snapshot['state']==='stale')$result['state']='stale';
            $result['checkedAt']=min($result['checkedAt'],$snapshot['checkedAt']);
            foreach($snapshot['rows'] as $row)if($row['date']>=$from&&$row['date']<=$to)$result['rows'][]=$row;
            $cursor=$cursor->modify('+1 month');
        }
        return $result;
    }
}

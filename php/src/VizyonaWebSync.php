<?php
declare(strict_types=1);
namespace Omnigo;

/** Independent website snapshots. Never send marketplace or payment commands. */
final class VizyonaWebSync
{
    public function __construct(private Database $db,private string $storage){}

    private function path():string{return $this->storage.'/vizyona-web';}

    public function history(int $company,bool $includeContact=false):array
    {
        $source=$this->path().'/source';
        if($company!==1||!is_file($source))return ['checkedAt'=>0,'rows'=>[]];
        try{
            $cipher=new DeliveryCipher($this->storage.'/backup.key');
            $cfg=$cipher->open(1,'vizyona-web',(string)file_get_contents($source));
            if(!is_array($cfg['excluded']??null))throw new \UnexpectedValueException('Missing exclusion list');
            return (new VizyonaWebStore($this->db))->list($company,$cfg['excluded'],$includeContact?$cipher:null);
        }catch(\Throwable $error){
            throw new \RuntimeException('Web sipariş geçmişi okunamadı.',0,$error);
        }
    }

    public function health():array
    {
        $path=$this->path();
        if(!is_file($path.'/source'))return ['configured'=>false,'sourceState'=>'unavailable','attemptedAt'=>0];
        $at=0;
        try{
            $state=json_decode((string)@file_get_contents($path.'/last.json'),true,4,JSON_THROW_ON_ERROR);
            if(is_int($state['time']??null)&&$state['time']<=time())$at=max(0,$state['time']);
            if($at>time()-7200&&in_array($state['result']??null,['waiting','ready'],true))
                return ['configured'=>true,'sourceState'=>$state['result'],'attemptedAt'=>$at];
        }catch(\Throwable){}
        return ['configured'=>true,'sourceState'=>'unavailable','attemptedAt'=>$at];
    }

    public static function download(string $url):?string
    {
        if(!preg_match('~^https://www\.vizyonagrup\.com/orders-xml-export/[a-zA-Z0-9_-]{40,90}\.xml$~D',$url))
            throw new \UnexpectedValueException('Invalid feed');
        $xml='';
        $ch=curl_init($url);
        if(!$ch||!curl_setopt_array($ch,[CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_FOLLOWLOCATION=>false,
            CURLOPT_CONNECTTIMEOUT=>4,CURLOPT_TIMEOUT=>15,CURLOPT_WRITEFUNCTION=>static function($ch,string $part)use(&$xml):int{
                if(strlen($xml)+strlen($part)>8388608)return 0;
                $xml.=$part;
                return strlen($part);
            }])||!curl_exec($ch))throw new \RuntimeException('Feed unavailable');
        $code=curl_getinfo($ch,CURLINFO_RESPONSE_CODE);
        if($code===302&&curl_getinfo($ch,CURLINFO_REDIRECT_URL)==='https://www.vizyonagrup.com/')return null;
        if($code!==200)throw new \RuntimeException('Unexpected feed response');
        return $xml;
    }

    public function run():string
    {
        $path=$this->path();
        if(!is_file($path.'/source'))return 'disabled';
        if((new UpcomingPayoutStore($this->db))->pilot()!==1)throw new \DomainException('Store mismatch');
        $handle=fopen($path.'/sync.lock','c');
        if(!$handle)throw new \RuntimeException('Cannot lock feed');
        try{
            if(!flock($handle,LOCK_EX|LOCK_NB))return 'busy';
            $now=time();
            if(is_file($path.'/last.json')&&filemtime($path.'/last.json')>$now-3600)return 'recent';
            $result='unavailable';
            try{
                $cipher=new DeliveryCipher($this->storage.'/backup.key');
                $cfg=$cipher->open(1,'vizyona-web',(string)file_get_contents($path.'/source'));
                $xml=self::download($cfg['url']);
                $store=new VizyonaWebStore($this->db,$cipher);
                if($xml===null){
                    if(!$store->list(1)['rows'])$result='waiting';
                }else{
                    $orders=VizyonaWebXml::parse($xml,$cipher);
                    $filtered=array_values(array_filter($orders,static fn($row)=>!in_array($row['externalId'],$cfg['excluded'],true)));
                    $store->save(1,$filtered,$now);
                    $result=$filtered?'ready':'waiting';
                }
            }catch(\Throwable){error_log('Vizyona web XML unavailable');}
            $record=json_encode(['time'=>$now,'result'=>$result],JSON_THROW_ON_ERROR);
            if(file_put_contents($path.'/last.tmp',$record,LOCK_EX)!==strlen($record)||!rename($path.'/last.tmp',$path.'/last.json'))
                throw new \RuntimeException('Feed state unavailable');
            return $result;
        }finally{fclose($handle);}
    }
}

<?php
declare(strict_types=1);
namespace Omnigo;

/** Change signals only. Never calculate stock by replaying movements or partial product lists. */
final class FiestaParasutWatch
{
    public function __construct(private string $file){}

    public static function local():self
    {
        return new self(dirname(__DIR__).'/storage/releases/fiesta-parasut-watch.json');
    }

    private function read():array
    {
        if(!is_file($this->file))return ['signals'=>[],'attempts'=>[]];
        $raw=file_get_contents($this->file);
        if(!is_string($raw))throw new CommerceFailure('Değişiklik kontrolü okunamadı.');
        $state=json_decode($raw,true,12,JSON_THROW_ON_ERROR);
        if(!is_array($state['signals']??null)||!is_array($state['attempts']??null))
            throw new CommerceFailure('Kontrol geçmişi geçersiz.');
        return $state;
    }

    private function save(array $state):void
    {
        $path=$this->file.'.'.bin2hex(random_bytes(8)).'.tmp';
        try{
            $data=json_encode($state,JSON_THROW_ON_ERROR);
            if(file_put_contents($path,$data,LOCK_EX)!==strlen($data)||!chmod($path,0600)||!rename($path,$this->file))
                throw new CommerceFailure('Değişiklik kontrolü kaydedilemedi.');
        }finally{if(is_file($path))unlink($path);}
    }

    public function status(int $now):?array
    {
        if(!is_file($this->file))return null;
        try{
            $state=$this->read();
            $time=$state['checkedAt']??0;
            if(!is_int($time)||$time<1||$time>$now+60)return null;
            $result=$state['result']??'error';
            return ['checkedAt'=>$time,'state'=>match(true){
                $now-$time>2100=>'stale',
                $result==='waiting'=>'waiting',
                in_array($result,['updated','checked'],true)=>'ready',
                default=>'error'
            }];
        }catch(\Throwable){return ['state'=>'error'];}
    }

    /** The inventory worker remains the fallback. Reserve the extra scan budget before requesting it. */
    public function check(int $now,array $snapshot,\Closure $probe,\Closure $refresh):string
    {
        $lock=fopen($this->file.'.lock','c');
        if(!$lock)throw new CommerceFailure('Değişiklik kilidi açılamadı.');
        try{
            if(!flock($lock,LOCK_EX|LOCK_NB))return 'busy';
            $state=$this->read();
            if(($state['checkedAt']??0)>$now-720)return 'recent';
            $stamp=$snapshot['time']??null;
            if(($snapshot['company']??null)!==4||!is_int($stamp)||$stamp>$now+60||empty($snapshot['warehouse'])||
                empty($snapshot['stats']['total']))throw new CommerceFailure('Önce ana depo doğrulanmalı.');
            $state['attempts']=array_values(array_filter($state['attempts'],fn(int $at)=>$at>$now-86400));
            if(isset($state['pending'])&&$state['pending']<$stamp)unset($state['pending']);
            $state['checkedAt']=$now;
            $state['result']='error';
            $this->save($state);
            $resource=($state['last']??null)==='movements'?'products':'movements';
            $page=$probe($resource);
            if(!is_int($page['total']??null)||$page['total']<0||($page['page']??null)!==1||
                !is_array($page['rows']??null)||count($page['rows'])!==min(25,$page['total'])||
                ($resource==='products'&&$page['total']===0))throw new CommerceFailure('Kontrol sayfası eksik.');
            $digest=hash('sha256',json_encode([$snapshot['warehouse'],$page['total'],$page['rows']],JSON_THROW_ON_ERROR));
            $signal=$state['signals'][$resource]??null;
            if(($signal!==null&&$signal!==$digest)||($resource==='products'&&
                $page['total']!==$snapshot['stats']['total']-($snapshot['stats']['archived']??0)))$state['pending']=$now;
            $state['signals'][$resource]=$digest;
            $state['last']=$resource;
            $state['result']=isset($state['pending'])?'waiting':'checked';
            // At the current catalogue size two extra scans and 96 probes/day leave capacity for invoices.
            $pages=2+(int)ceil($snapshot['stats']['total']/25)+(int)ceil(($snapshot['stats']['total']-($snapshot['stats']['archived']??0))/25);
            if(isset($state['pending'])&&$stamp<=$now-720&&count($state['attempts'])<2&&$pages<=50){
                $state['attempts'][]=$now;
                $state['result']='error';
                $this->save($state);
                $refresh($stamp);
                unset($state['pending']);
                $state['result']='updated';
            }
            $this->save($state);
            return $state['result'];
        }finally{fclose($lock);}
    }
}

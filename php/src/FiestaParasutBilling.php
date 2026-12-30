<?php
declare(strict_types=1);
namespace Omnigo;

/** The durable intent is saved before any non-repeatable operation. Only reads may follow a timeout. */
final class FiestaParasutBilling
{
    private const FIELDS=['tax','city','district','scenario','shipping','carrier','carrierTax','shipDate','url','platform','payment','paidOn'];
    public function __construct(private \Closure $document){}

    private function request(array $job,array $payload):array
    {
        $f=$job['fiscal'];
        return $payload+['offer'=>$job['offer'],'actor'=>(string)$f['actor'],'options'=>$f['options'],
            'warehouse'=>$job['order']['warehouse'],'documentType'=>$job['approval']['type']];
    }

    public function prepare(array $job,array $payload,int $actor,array $input,array $reserved):array
    {
        $options=$input['options']??null;
        if(!is_array($options)||($job['approval']['offer']??null)!==$job['offer'])
            throw new CommerceFailure('Teklif ve ön onay doğrulanamadı.');
        $fields=[];
        foreach(self::FIELDS as $name){
            $v=$options[$name]??'';
            if(!is_string($v)||mb_strlen($v)>250||preg_match('/[\x00-\x1F]/',$v))throw new CommerceFailure('Belge alanı geçersiz.');
            $fields[$name]=trim($v);
        }
        $fields['online']=$payload['source']!=='omnigo'||($options['online']??false)===true;
        $buyer=$payload['buyer'];
        if(!preg_match('/^[1-9]\d{9,10}$/D',$fields['tax'])||preg_match('/^(\d)\1+$/D',$fields['tax'])||
           (!empty($buyer['tax'])&&$buyer['tax']!==$fields['tax'])||!$fields['city']||!$fields['district']||
           !in_array($fields['scenario'],['basic','commercial'],true)||!in_array($fields['shipping'],['cargo','pickup'],true))
            throw new CommerceFailure('VKN / TCKN, adres ve teslimat bilgilerini kontrol edin.');
        if($fields['shipping']==='cargo'&&(!$fields['carrier']||!preg_match('/^\d{10}$/D',$fields['carrierTax'])||!$fields['shipDate']))
            throw new CommerceFailure('Kargo firması, VKN ve gönderim tarihi gerekiyor.');
        if($fields['online']&&(!str_starts_with($fields['url'],'https://')||!$fields['paidOn']||!$fields['payment']||!$fields['platform']))
            throw new CommerceFailure('Satış adresi ve ödeme bilgileri gerekiyor.');
        $job['fiscal']=['actor'=>$actor,'options'=>$fields];
        $result=($this->document)('prepareDocument',$this->request($job,$payload));
        if(($result['type']??null)!==$job['approval']['type']||($result['date']??null)!==gmdate('Y-m-d',time()+10800)||
           !is_string($result['proof']??null)||!preg_match('/^[a-zA-Z0-9_-]{40}$/D',$result['proof'])||
           !is_int($result['expires']??null)||$result['expires']<=time()||$result['expires']>time()+330||
           !is_array($result['levels']??null)||count($result['levels'])!==count($job['hold'])||
           !is_string($result['to']??null)||($result['type']==='e_invoice')!==($result['to']!==''))
            throw new CommerceFailure('Alıcı veya belge doğrulanamadı. Bilgileri yenileyin.');
        foreach($job['hold'] as $id=>$qty){
            $amount=$result['levels'][$id]??null;
            if(!is_int($amount)||$amount<max($qty,$reserved[$id]??0))
                throw new CommerceFailure('Ana depo diğer rezervasyonları karşılamıyor.');
        }
        $job['fiscal']+=array_intersect_key($result,array_flip(['proof','expires','date','levels','to']));
        $job['reason']='';
        return $job;
    }

    public function issue(array $job,array $payload,int $user,array $input,array $reserved,\Closure $save):array
    {
        $f=$job['fiscal']??[];
        if(($input['irreversible']??false)!==true||($input['reference']??null)!==$payload['reference']||
           ($f['actor']??null)!==$user||($f['expires']??0)<=time()||!isset($f['proof'])||
           $f['date']!==gmdate('Y-m-d',time()+10800)||$job['approval']['offer']!==$job['offer'])
            throw new CommerceFailure('Sipariş numarasını yazın ve güncel ön izlemeyi onaylayın.');
        foreach($job['hold'] as $id=>$qty)if(($f['levels'][$id]??-1)<max($qty,$reserved[$id]??0))
            throw new CommerceFailure('Rezervasyonlar değişti. Yenileyin.');
        $request=$this->request($job,$payload)+['dateOfIssue'=>$f['date'],'proof'=>$f['proof'],'consent'=>'ISSUE_OFFICIAL'];
        unset($job['fiscal']['proof']);
        $job['issueAttempt']=time();$job['state']='document_pending';
        $job['reason']='Paraşüt sonucu bekleniyor. Yeniden kesim engellendi.';
        $job=$save($job);
        try{
            $r=($this->document)('issueDocument',$request);
            if(($r['state']??null)==='waiting'&&is_string($r['invoice']??null)&&ctype_digit($r['invoice']))
                $job['fiscal']['invoice']=$r['invoice'];
        }catch(\Throwable){
            $job['reason']='Yanıt alınamadı. Paraşüt’te kontrol edin. Yalnız durum sorgulanacak.';
        }
        $job['next']=time()+20;
        return $job;
    }

    public function poll(array $job,array $payload):array
    {
        $f=$job['fiscal'];
        $job['next']=time()+120;
        try{
            $r=($this->document)('checkDocument',$this->request($job,$payload)+['dateOfIssue'=>$f['date']]);
            if(isset($f['invoice'])&&($r['invoice']??null)!==$f['invoice'])throw new \UnexpectedValueException();
            $state=$r['state']??'';
            if(in_array($state,['failed','uncertain'],true)){
                $job['state']='document_review';
                $job['reason']='Belge sonucu doğrulanamadı. Paraşüt’te kontrol edin. Tekrar gönderim kapalı.';
                return $job;
            }
            if($state==='waiting')return $job;
            if(!in_array($state,['issued','stock_pending'],true)||!is_string($r['invoice']??null)||!ctype_digit($r['invoice'])||
               !is_string($r['document']??null)||!ctype_digit($r['document'])||!is_string($r['number']??null)||!$r['number']||
               $r['type']!==$job['approval']['type']||$r['date']!==$f['date'])throw new \UnexpectedValueException();
            $job['fiscal']+=array_intersect_key($r,array_flip(['invoice','document','number']));
            if($state==='stock_pending'){
                $job['reason']='Belge doğrulandı. Ana depo hareketi bekleniyor.';
                return $job;
            }
            if($r['warehouse']!==$job['order']['warehouse']||!is_array($r['movements'])||!is_array($r['balances'])||
               count($r['movements'])!==count($job['hold'])||count($r['balances'])!==count($job['hold']))throw new \UnexpectedValueException();
            foreach($job['hold'] as $id=>$qty){
                if(($r['movements'][$id]??null)!==$qty||($r['balances'][$id]??null)!==$f['levels'][$id]-$qty){
                    $job['state']='document_review';$job['reason']='Depo hareketi veya kalan adet uyuşmuyor. Eşitleme durduruldu.';
                    return $job;
                }
            }
            $job['fiscal']['balances']=$r['balances'];
            $job['fiscal']['movements']=$r['movements'];
            $job['state']='stock_waiting';
            $job['reason']='Belge ve hareket doğrulandı. Omnigo ana depo yenilemesi bekleniyor.';
        }catch(\Throwable){
            $job['reason']='Belge durumu okunamadı. Yeniden kesim yapılmayacak.';
        }
        if(time()-$job['issueAttempt']>3600&&$job['state']==='document_pending')$job['state']='document_review';
        return $job;
    }
}

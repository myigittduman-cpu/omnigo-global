<?php
declare(strict_types=1);
namespace Omnigo;

/** Shared case notes are separate from private administrator evidence and marketplace data. */
final class MarketplaceCases
{
    private CustomerPermissions $policy;
    private const STATES=['open','waiting','closed'];

    public function __construct(private Database $db,private int $company,private DeliveryCipher $cipher)
    {
        $this->policy=new CustomerPermissions($db,$company);
    }

    private function kinds(array $user):array
    {
        $this->policy->require($user,'support');
        $types=['support'];
        if($this->policy->allows($user,'returns')){
            $flags=$user['role']==='admin'?CustomerTableVisibility::ALL:CustomerTableVisibility::fromAccess($this->policy->access($user),'returns');
            if($flags['returns'])$types[]='return';
            if($flags['cancellations'])$types[]='cancellation';
        }
        return $types;
    }

    private function prefix(string $kind):string
    {
        return "mc:{$this->company}:{$kind[0]}:";
    }

    private function imported(array $user,array $kinds,string $provider):array
    {
        if(count($kinds)===1)return [];
        $items=(new ReturnRequestList($this->db,null,$this->cipher))->listing($user,$this->company,['provider'=>$provider],true,true)['items'];
        $result=[];
        foreach($items as $item){
            $kind=$item['type'];
            if(!in_array($kind,$kinds,true))continue;
            $ref=substr(OperationTargets::returnRef($item),0,36);
            $result[$this->prefix($kind).$ref]=[
                'kind'=>$kind,'ref'=>$ref,'provider'=>$item['providerKey'],'orderNumber'=>$item['orderNumber'],
                'ticket'=>(string)($item['claimId']??$item['id']),'subject'=>($item['product']??'')?:($kind==='return'?'İade':'İptal'),
                'date'=>substr((string)($item['createdAt']??''),0,10),'sourceStatus'=>$item['statusLabel'],'reason'=>$item['reason']??'',
                'status'=>match($item['group']){'refunded','rejected','cancelled'=>'closed',default=>'open'},'version'=>0,'history'=>[]
            ];
        }
        return $result;
    }

    public function listing(array $user):array
    {
        $kinds=$this->kinds($user);
        $cases=$this->imported($user,$kinds,'all');
        foreach($kinds as $kind){
            $rows=$this->db->run('SELECT preference_key,preference_value FROM application_preferences WHERE preference_key LIKE ?',[$this->prefix($kind).'%']);
            foreach($rows as $row){
                $key=$row['preference_key'];
                $saved=$this->cipher->open($this->company,$key,$row['preference_value']);
                $cases[$key]=isset($cases[$key])?array_replace($saved,array_intersect_key($cases[$key],array_flip(['sourceStatus','reason','subject']))):$saved;
            }
        }
        $items=array_values($cases);
        foreach($items as &$case)$case['attachments']??=[];
        unset($case);
        usort($items,static fn($a,$b)=>strcmp($b['updated']??$b['date'],$a['updated']??$a['date']));
        $providers=ReturnRequestList::PROVIDERS;
        unset($providers['shopify']);
        return ['items'=>$items,'providers'=>$providers,'create'=>$this->policy->allows($user,'support','create'),
            'reply'=>$this->policy->allows($user,'support','reply'),'status'=>$this->canSetTracking($user),'allowWaiting'=>$user['role']==='admin'];
    }

    public function file(array $user,array $query):array
    {
        $kind=Validation::choice($query['kind']??null,$this->kinds($user));
        $ref=$query['ref']??null;
        $id=$query['id']??null;
        if(!is_string($ref)||!preg_match('/^[a-f0-9]{36}$/D',$ref)
            ||!is_string($id)||!preg_match('/^[a-f0-9]{32}$/D',$id))Http::fail(404,'Dosya bulunamadı.');
        return (new MarketplaceCaseFiles($this->db,$this->company,$this->cipher))->read($this->prefix($kind).$ref,$id);
    }

    private function canSetTracking(array $user):bool
    {
        if($user['role']==='admin')return $this->policy->allows($user,'support','status');
        return $user['role']==='client'&&(int)($user['company_id']??0)===$this->company
            &&$this->policy->allows($user,'support','reply');
    }

    private function removeFile(array $user,string $kind,int $version,array $data):array
    {
        $ref=$data['ref']??null;
        $id=$data['deleteAttachment'];
        if($version<1||array_diff(array_keys($data),['kind','ref','version','deleteAttachment'])
            ||!is_string($ref)||!preg_match('/^[a-f0-9]{36}$/D',$ref)
            ||!is_string($id)||!preg_match('/^[a-f0-9]{32}$/D',$id))Http::fail(400,'Dosya seçimini kontrol edin.');
        $key=$this->prefix($kind).$ref;
        return TransactionRetry::run($this->db,function()use($user,$key,$id,$version){
            $this->db->one('SELECT id FROM companies WHERE id=?'.$this->db->lock(),[$this->company]);
            $row=$this->db->one('SELECT preference_value,version FROM application_preferences WHERE preference_key=?'.$this->db->lock(),[$key]);
            if(!$row)Http::fail(404,'Talep bulunamadı.');
            if((int)$row['version']!==$version)Http::fail(409,'Talep güncellenmiş. Listeyi yenileyin.');
            $item=$this->cipher->open($this->company,$key,$row['preference_value']);
            $index=array_search($id,array_column($item['attachments']??[],'id'),true);
            if($index===false)Http::fail(404,'Dosya bulunamadı.');
            $name=$item['attachments'][$index]['name'];
            array_splice($item['attachments'],$index,1);
            $removed=$this->db->run('DELETE FROM application_preferences WHERE preference_key=?',["mcf:{$this->company}:$id"]);
            if($removed->rowCount()!==1)Http::fail(404,'Dosya bulunamadı.');
            $item['updated']=gmdate('c');
            $item['version']=$version+1;
            $item['history'][]=['attachmentIds'=>[],'date'=>$item['updated'],'note'=>'Dosya silindi · '.$name,
                'event'=>'note','status'=>$item['status'],'author'=>$user['name']??'Omnigo'];
            $payload=$this->cipher->seal($this->company,$key,$item);
            $updated=$this->db->run('UPDATE application_preferences SET preference_value=?,version=?,updated=? WHERE preference_key=? AND version=?',
                [$payload,$item['version'],time(),$key,$version]);
            if($updated->rowCount()!==1)Http::fail(409,'Talep güncellenmiş. Listeyi yenileyin.');
            return $item;
        });
    }

    public function save(array $user,array $data,bool $reply):array
    {
        $kind=Validation::choice($data['kind']??null,$this->kinds($user));
        $this->policy->require($user,'support',$reply?'reply':'create');
        $version=$data['version']??null;
        if(!is_int($version)||$version<0||($version>0)!==$reply)Http::fail(400,'Kayıt sürümü geçersiz.');
        if(array_key_exists('deleteAttachment',$data))return $this->removeFile($user,$kind,$version,$data);
        $status=Validation::choice($data['status']??null,self::STATES);
        $note=Validation::text($data['note']??null,'Not',2400);
        $fields=[];
        if($kind!=='support'){
            foreach(['damage'=>'Hasar','report'=>'Tutanak','claim'=>'Tazmin başvurusu','outcome'=>'Sonuç'] as $name=>$label){
                $fields[$name]=Validation::text($data[$name]??null,$label,500,true);
            }
        }
        $ref=$data['ref']??'';
        $base=[];
        if(!$reply&&$kind==='support'){
            $provider=Validation::choice($data['provider']??null,array_diff(array_keys(ReturnRequestList::PROVIDERS),['shopify']));
            $name=ReturnRequestList::PROVIDERS[$provider];
            if(!MarketplaceVisibility::visible($name)||!in_array($name,CustomerMarketplaces::activeNames($this->db,$this->company),true)){
                Http::fail(403,'Bu pazaryeri mağazada etkin değil.');
            }
            $ticket=Validation::text($data['ticket']??null,'Talep numarası',100);
            $ref=substr(hash('sha256',$provider.':'.$ticket),0,36);
            $base=compact('kind','ref','provider','ticket')+['orderNumber'=>Validation::text($data['orderNumber']??null,'Sipariş numarası',100,true),
                'subject'=>Validation::text($data['subject']??null,'Konu',200),'date'=>Validation::date($data['date']??null),'history'=>[]];
        }
        if(!is_string($ref)||!preg_match('/^[a-f0-9]{36}$/D',$ref))Http::fail(400,'Talep kodu geçersiz.');
        $key=$this->prefix($kind).$ref;
        if(!$reply&&$kind!=='support'){
            $provider=Validation::choice($data['provider']??null,array_diff(array_keys(ReturnRequestList::PROVIDERS),['shopify']));
            $base=$this->imported($user,[$kind,'support'],$provider)[$key]??null;
            if(!$base)Http::fail(404,'Talep bulunamadı. Listeyi yenileyin.');
        }
        $canChange=$this->canSetTracking($user);
        $event=Validation::choice($data['event']??'note',['note','response']);
        $files=MarketplaceCaseFiles::prepare(array_key_exists('attachments',$data)?$data['attachments']:[]);
        return TransactionRetry::run($this->db,function()use($user,$version,$key,$base,$status,$fields,$note,$event,$canChange,$files){
            $this->db->one('SELECT id FROM companies WHERE id=?'.$this->db->lock(),[$this->company]);
            $row=$this->db->one('SELECT preference_value,version FROM application_preferences WHERE preference_key=?'.$this->db->lock(),[$key]);
            if((int)($row['version']??0)!==$version)Http::fail(409,'Talep zaten kaydedilmiş veya güncellenmiş. Listeyi yenileyin.');
            $item=$row?$this->cipher->open($this->company,$key,$row['preference_value']):$base;
            if($status!==($item['status']??'open')&&(!$canChange||($status==='waiting'&&$user['role']!=='admin')))Http::fail(403,'Durum değiştirme yetkiniz yok.');
            $now=gmdate('c');
            $item=array_replace($item,$fields,['version'=>$version+1,'updated'=>$now,'status'=>$status]);
            $storage=new MarketplaceCaseFiles($this->db,$this->company,$this->cipher);
            $item['attachments']=$storage->append($key,$item['attachments']??[],$files);
            $ids=array_column(array_column($files,'meta'),'id');
            $item['history'][]=['attachmentIds'=>$ids,'date'=>$now,'note'=>$note,'event'=>$event,'status'=>$status,'author'=>$user['name']??'Omnigo'];
            $payload=$this->cipher->seal($this->company,$key,$item);
            if($row)$this->db->run('UPDATE application_preferences SET preference_value=?,version=?,updated=? WHERE preference_key=?',[$payload,$version+1,time(),$key]);
            else $this->db->run('INSERT INTO application_preferences(preference_key,preference_value,version,updated) VALUES(?,?,1,?)',[$key,$payload,time()]);
            return $item;
        });
    }
}

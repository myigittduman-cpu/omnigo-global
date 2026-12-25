<?php
declare(strict_types=1);
namespace Omnigo;

/** Personal discovery markers never grant access to the underlying feature. */
final class FeatureVisits
{
    private const LIMIT=128;

    public function __construct(private Database $db,private Security $security){}

    private static function valid(mixed $feature):bool
    {
        return is_string($feature)&&strlen($feature)<=48&&preg_match('/^[a-z][a-z0-9]*(?:-[a-z0-9]+)*$/D',$feature)===1;
    }

    /** @return list<string> */
    private function read(string $key,bool $lock=false):array
    {
        $row=$this->db->one('SELECT preference_value FROM application_preferences WHERE preference_key=?'.($lock?$this->db->lock():''),[$key]);
        $seen=json_decode($row['preference_value']??'[]',true,4,JSON_THROW_ON_ERROR);
        if(!is_array($seen)||!array_is_list($seen)||count($seen)>self::LIMIT||array_filter($seen,self::valid(...))!==$seen)
            throw new \UnexpectedValueException('Invalid feature visit data');
        return $seen;
    }

    /** @return array{seen:list<string>} */
    public function request(array $user,string $method,array $data):array
    {
        $id=(int)($user['id']??0);
        if($id<1||!in_array($user['role']??null,['admin','client'],true)||!empty($user['websiteOnly']))
            Http::fail(403,'Bu hesaba erişilemiyor.');
        if(!in_array($method,['GET','POST'],true))Http::fail(405,'İşlem desteklenmiyor.');
        $requested=$data['company']??null;
        if((!is_int($requested)&&!is_string($requested))||!preg_match('/^[1-9][0-9]{0,9}$/D',(string)$requested))
            Http::fail(400,'Mağaza seçin.');
        $company=$this->security->company($user,$requested);
        $key="feature-visits:$company:$id";
        if($method==='GET')return ['seen'=>$this->read($key)];
        $feature=$data['feature']??null;
        if(!self::valid($feature)||array_diff_key($data,['company'=>true,'feature'=>true]))
            Http::fail(422,'Özellik bilgisi geçersiz.');

        return TransactionRetry::run($this->db,function()use($key,$feature){
            // Acquire the row even on simultaneous first visits from two devices.
            $suffix=$this->db->mysql()?' ON DUPLICATE KEY UPDATE preference_key=preference_key':' ON CONFLICT(preference_key) DO NOTHING';
            $this->db->run('INSERT INTO application_preferences(preference_key,preference_value,version,updated) VALUES(?,?,0,?)'.$suffix,[$key,'[]',time()]);
            $seen=$this->read($key,true);
            if(!in_array($feature,$seen,true)){
                if(count($seen)>=self::LIMIT)Http::fail(409,'Görüntülenen özellik sınırına ulaşıldı.');
                $seen[]=$feature;
                $this->db->run('UPDATE application_preferences SET preference_value=?,version=version+1,updated=? WHERE preference_key=?',
                    [json_encode($seen,JSON_THROW_ON_ERROR),time(),$key]);
            }
            return ['seen'=>$seen];
        });
    }
}

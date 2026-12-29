<?php
declare(strict_types=1);
namespace Omnigo;

/** Inbound website snapshots never enter checkout, stock reservation or marketplace queues. */
final class VizyonaWebStore
{
    private const KEY='vizyona_web_orders:1';

    public function __construct(private Database $db,private ?DeliveryCipher $cipher=null){}

    private function allowed(int $company,bool $lock=false):bool
    {
        if($company!==1)return false;
        $row=$this->db->one('SELECT name FROM companies WHERE id=?'.($lock?$this->db->lock():''),[$company]);
        return $row && CustomerPermissions::isVizyonaName($row['name']);
    }

    private static function field(mixed $value,int $limit,bool $optional=false):string
    {
        if(!is_string($value)||(!$optional&&trim($value)==='')||mb_strlen($value,'UTF-8')>$limit||
           preg_match('/[\x00-\x1F\x7F]/',$value))throw new \InvalidArgumentException('Geçersiz web siparişi alanı.');
        return trim($value);
    }

    /** Only retain the fields used by the order list, including inside product lines. */
    private static function order(array $row):array
    {
        $date=self::field($row['date']??null,40);
        if(!preg_match('/^(\d{4})-(\d{2})-(\d{2})T(?:[01]\d|2[0-3]):[0-5]\d:[0-5]\d(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})$/D',$date,$parts)||
           !checkdate((int)$parts[2],(int)$parts[3],(int)$parts[1])||
           !is_int($row['totalCents']??null)||$row['totalCents']<0||
           !in_array($row['status']??null,['pending','approved','unknown','completed','cancelled','returned'],true)||
           !is_array($row['items']??null)||!array_is_list($row['items']))throw new \InvalidArgumentException('Geçersiz web siparişi.');
        $items=[];
        foreach($row['items'] as $item){
            if(!is_int($item['quantity']??null)||$item['quantity']<1)throw new \InvalidArgumentException('Geçersiz ürün adedi.');
            $items[]=['sku'=>self::field($item['sku']??'',180,true),'name'=>self::field($item['name']??'',512,true),'quantity'=>$item['quantity']];
        }
        $result=['externalId'=>self::field($row['externalId']??null,128),'orderNo'=>self::field($row['orderNo']??'',128,true),
            'date'=>$date,'totalCents'=>$row['totalCents'],'status'=>$row['status'],'items'=>$items];
        if(isset($row['contactCipher'])){
            $payload=self::field($row['contactCipher'],131072);
            $packet=json_decode($payload,true,4,JSON_THROW_ON_ERROR);
            if(!is_array($packet)||count($packet)!==3)throw new \InvalidArgumentException('Geçersiz iletişim bilgisi.');
            foreach(['cipher'=>null,'nonce'=>12,'tag'=>16] as $field=>$size){
                $raw=is_string($packet[$field]??null)?base64_decode($packet[$field],true):false;
                if($raw===false||$raw===''||($size!==null&&strlen($raw)!==$size))throw new \InvalidArgumentException('Geçersiz iletişim bilgisi.');
            }
            $result['contactCipher']=$payload;
        }
        return $result;
    }

    private function read(bool $lock):array
    {
        $record=$this->db->one('SELECT preference_value,updated FROM application_preferences WHERE preference_key=?'.($lock?$this->db->lock():''),[self::KEY]);
        if(!$record)return [0,[],[]];
        $data=json_decode($record['preference_value'],true,16,JSON_THROW_ON_ERROR);
        if(!is_array($data['orders']??null)||!is_array($data['visible']??null)||!array_is_list($data['visible'])||
           array_diff_key(array_flip($data['visible']),$data['orders']))throw new \UnexpectedValueException('Web siparişleri okunamadı.');
        return [(int)$record['updated'],$data['orders'],$data['visible']];
    }

    public function save(int $company,array $rows,int $now):array
    {
        if($now<1)throw new \InvalidArgumentException('Geçersiz tarama zamanı.');
        $batch=[];
        foreach($rows as $row){
            $order=self::order($row);
            $key='id:'.$order['externalId'];
            if(isset($batch[$key])&&$batch[$key]!==$order)throw new \InvalidArgumentException('Çakışan web siparişi.');
            $batch[$key]=$order;
        }
        try{
            return $this->db->transaction(function()use($company,$batch,$now):array{
                if(!$this->allowed($company,true))throw new \DomainException('Web siparişi mağaza kapsamı geçersiz.');
                [$checkedAt,$orders,$previous]=$this->read(true);
                $counts=['inserted'=>0,'updated'=>0,'unchanged'=>0];
                foreach($batch as $key=>$order){
                    $previousCipher=$orders[$key]['contactCipher']??null;
                    if($previousCipher!==null){
                        // Retain an unchanged encrypted contact despite a fresh random nonce on each import.
                        if(!isset($order['contactCipher'])||($this->cipher&&
                            $this->cipher->open(1,'vizyona-web-contact',$previousCipher)===$this->cipher->open(1,'vizyona-web-contact',$order['contactCipher'])))
                            $order['contactCipher']=$previousCipher;
                    }
                    $counts[!isset($orders[$key])?'inserted':($orders[$key]===$order?'unchanged':'updated')]++;
                    $orders[$key]=$order;
                }
                // Absence in a rolling feed is not evidence of cancellation or refund.
                $visible=array_keys($batch);
                if($now<=$checkedAt){
                    if($now===$checkedAt&&$visible===$previous&&!$counts['inserted']&&!$counts['updated'])return $counts;
                    throw new \DomainException('Web siparişi taraması güncel değil.');
                }
                if(!$counts['inserted']&&!$counts['updated']&&$checkedAt&&$visible===$previous){
                    $this->db->run('UPDATE application_preferences SET updated=? WHERE preference_key=?',[$now,self::KEY]);
                    return $counts;
                }
                $payload=json_encode(compact('orders','visible'),JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
                if($checkedAt)$this->db->run('UPDATE application_preferences SET preference_value=?,version=version+1,updated=? WHERE preference_key=?',[$payload,$now,self::KEY]);
                else $this->db->run('INSERT INTO application_preferences(preference_key,preference_value,version,updated) VALUES(?,?,1,?)',[self::KEY,$payload,$now]);
                return $counts;
            });
        }catch(\PDOException|\JsonException $error){
            throw new \RuntimeException('Web siparişleri kaydedilemedi.',0,$error);
        }
    }

    public static function summary(array $data,string $day,bool $amounts):array
    {
        $count=$total=$monthCount=$monthTotal=0;
        $start=substr($day,0,7).'-01';
        foreach($data['rows'] as $row){
            $date=substr($row['date'],0,10);
            if($date<$start||$date>$day||!in_array($row['status'],['approved','completed'],true))continue;
            $monthCount++;
            $monthTotal+=$row['totalCents'];
            if($date===$day){
                $count++;
                $total+=$row['totalCents'];
            }
        }
        return ['day'=>$day,'count'=>$count,'monthCount'=>$monthCount,'checkedAt'=>$data['checkedAt'],
            'archivedAt'=>$data['archivedAt']??0,'totalCents'=>$amounts?$total:null,'monthTotalCents'=>$amounts?$monthTotal:null];
    }

    public function list(int $company,?array $archiveExclusions=null,?DeliveryCipher $contactReader=null):array
    {
        try{
            if(!$this->allowed($company))return ['checkedAt'=>0,'rows'=>[]];
            [$checkedAt,$orders,$visible]=$this->read(false);
            if($archiveExclusions!==null){
                // Seed orders are separate from the rolling feed and never affect its freshness.
                $seed=$this->db->one('SELECT preference_value,updated FROM application_preferences WHERE preference_key=?',['vizyona_web_history:1']);
                if($seed){
                    $archive=json_decode($seed['preference_value'],true,16,JSON_THROW_ON_ERROR);
                    if(!is_array($archive)||!array_is_list($archive))throw new \UnexpectedValueException('Invalid order archive');
                    foreach($archive as $raw){
                        $order=self::order($raw);
                        $key='id:'.$order['externalId'];
                        $orders[$key]??=$order;
                        if(isset($order['contactCipher']))$orders[$key]['contactCipher']??=$order['contactCipher'];
                    }
                }
                $latest=array_fill_keys($visible,true);
                $excluded=array_fill_keys($archiveExclusions,true);
                $rows=[];
                foreach($orders as $key=>$raw){
                    $row=self::order($raw);
                    if(isset($excluded[$row['externalId']]))continue;
                    if($contactReader&&isset($row['contactCipher'])){
                        try{$row['contact']=$contactReader->open(1,'vizyona-web-contact',$row['contactCipher']);}
                        catch(\Throwable){error_log('Vizyona web order contact unavailable');}
                    }
                    unset($row['contactCipher']);
                    $rows[]=$row+['archived'=>!isset($latest[$key])];
                }
                usort($rows,static fn($a,$b)=>strcmp($b['date'],$a['date']));
                return ['checkedAt'=>$checkedAt,'rows'=>$rows,'archivedAt'=>(int)($seed['updated']??0)];
            }
            return ['checkedAt'=>$checkedAt,'rows'=>array_map(static fn(string $key)=>array_diff_key(self::order($orders[$key]),['contactCipher'=>true]),$visible)];
        }catch(\PDOException|\JsonException $error){
            throw new \RuntimeException('Web siparişleri okunamadı.',0,$error);
        }
    }
}

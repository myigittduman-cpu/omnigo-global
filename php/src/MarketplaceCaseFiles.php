<?php
declare(strict_types=1);
namespace Omnigo;

/** The case owns the metadata. Payloads are independently authenticated and never listed. */
final class MarketplaceCaseFiles
{
    private const TYPES=['pdf'=>'application/pdf','jpeg'=>'image/jpeg','jpg'=>'image/jpeg','png'=>'image/png','webp'=>'image/webp'];
    private const LIMIT=4194304;

    public function __construct(private Database $db,private int $company,private DeliveryCipher $cipher){}

    public static function prepare(mixed $files): array
    {
        if(!is_array($files)||!array_is_list($files))Http::fail(400,'Dosya listesini kontrol edin.');
        if(count($files)>5)Http::fail(413,'Bir işlemde en fazla beş dosya ekleyin.');
        $prepared=[];
        $total=0;
        foreach($files as $file){
            if(!is_array($file)||!is_string($file['data']??null))Http::fail(400,'Dosya içeriği eksik.');
            $name=Validation::text($file['name']??null,'Dosya adı',150);
            if(strpbrk($name,"/\\")!==false||preg_match('/[\p{Cc}\p{Cf}]/u',$name))Http::fail(400,'Dosya adı geçersiz.');
            $type=self::TYPES[strtolower(pathinfo($name,PATHINFO_EXTENSION))]??null;
            if(!$type)Http::fail(415,'PDF, JPEG, PNG veya WebP dosyası seçin.');
            $bytes=base64_decode($file['data'],true);
            if(!$bytes||base64_encode($bytes)!==$file['data'])Http::fail(400,'Dosya okunamadı.');
            $size=strlen($bytes);
            $total+=$size;
            if($total>self::LIMIT)Http::fail(413,'Dosyalar toplam 4 MB sınırını aşıyor.');
            if($type==='application/pdf'){
                if(!class_exists(\finfo::class))Http::fail(503,'PDF doğrulaması şu anda kullanılamıyor.');
                ShipmentPdf::validate($bytes);
            }else{
                $info=@getimagesizefromstring($bytes);
                if(!$info||$info['mime']!==$type||max($info[0],$info[1])>4096)Http::fail(415,'Geçerli, en fazla 4096 × 4096 piksel bir görsel seçin.');
                if(!function_exists('imagecreatefromstring'))Http::fail(503,'Görsel doğrulaması şu anda kullanılamıyor.');
                $image=@imagecreatefromstring($bytes);
                if(!$image)Http::fail(415,'Görsel okunamadı.');
                unset($image);
            }
            $id=bin2hex(random_bytes(16));
            $prepared[]=['meta'=>compact('id','name','type','size'),'data'=>$file['data']];
        }
        return $prepared;
    }

    public function append(string $caseKey,array $existing,array $files): array
    {
        if(count($existing)+count($files)>30)Http::fail(413,'Bir talepte en fazla 30 dosya bulunabilir.');
        foreach($files as $file){
            $id=$file['meta']['id'];
            $payload=$this->cipher->seal($this->company,$caseKey.':'.$id,['data'=>$file['data']],JSON_UNESCAPED_SLASHES);
            $this->db->run('INSERT INTO application_preferences(preference_key,preference_value,version,updated) VALUES(?,?,1,?)',
                ["mcf:{$this->company}:$id",$payload,time()]);
            $existing[]=$file['meta'];
        }
        return $existing;
    }

    public function read(string $caseKey,string $id): array
    {
        $row=$this->db->one('SELECT preference_value FROM application_preferences WHERE preference_key=?',[$caseKey]);
        if(!$row)Http::fail(404,'Dosya bulunamadı.');
        $case=$this->cipher->open($this->company,$caseKey,$row['preference_value']);
        foreach($case['attachments']??[] as $meta){
            if($meta['id']!==$id)continue;
            $blob=$this->db->one('SELECT preference_value FROM application_preferences WHERE preference_key=?',["mcf:{$this->company}:$id"]);
            if(!$blob)break;
            $value=$this->cipher->open($this->company,$caseKey.':'.$id,$blob['preference_value']);
            $bytes=base64_decode($value['data'],true);
            if($bytes===false||strlen($bytes)!==$meta['size'])break;
            return [...$meta,'bytes'=>$bytes];
        }
        Http::fail(404,'Dosya bulunamadı.');
    }

    public static function send(array $file,bool $download): never
    {
        $disposition=$download?'attachment':'inline';
        header('Content-Type: '.$file['type']);
        header('Cache-Control: private, no-store');
        header('X-Content-Type-Options: nosniff');
        header('Cross-Origin-Resource-Policy: same-origin');
        header("Content-Disposition: $disposition; filename*=UTF-8''".rawurlencode($file['name']));
        echo $file['bytes'];
        exit;
    }
}

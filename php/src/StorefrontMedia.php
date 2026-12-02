<?php
declare(strict_types=1);
namespace Omnigo;

/** Yalnız site pilotunun özel görselleri; stok kartları ve mağaza logosu değişmez. */
final class StorefrontMedia
{
    public function __construct(private Database $db){}
    public static function prepare(string $bytes):array
    {
        if(strlen($bytes)>5242880)Http::fail(413,'Görsel en fazla 5 MB olabilir.');
        $info=@getimagesizefromstring($bytes);
        if(!$info||!in_array($info['mime'],['image/jpeg','image/png','image/webp'],true)||$info[0]>4096||$info[1]>4096||$info[0]*$info[1]>16000000)Http::fail(415,'En fazla 4096 × 4096 piksel JPEG, PNG veya WebP seçin.');
        if(!function_exists('imagecreatefromstring')||!function_exists('imagewebp'))Http::fail(503,'Site görsel işleme şu anda hazır değil.');
        $source=@imagecreatefromstring($bytes);if(!$source)Http::fail(415,'Görsel okunamadı.');
        $ratio=min(1,1920/$info[0],1920/$info[1]);$width=max(1,(int)round($info[0]*$ratio));$height=max(1,(int)round($info[1]*$ratio));
        $image=imagecreatetruecolor($width,$height);imagealphablending($image,false);imagesavealpha($image,true);
        imagefill($image,0,0,imagecolorallocatealpha($image,0,0,0,127));imagecopyresampled($image,$source,0,0,0,0,$width,$height,$info[0],$info[1]);
        try{ob_start();imagewebp($image,null,85);$safe=ob_get_clean();}finally{imagedestroy($source);imagedestroy($image);}
        if(!is_string($safe)||$safe===''||strlen($safe)>1048576)Http::fail(413,'Görsel hazırlanamadı veya çok ayrıntılı. Daha küçük bir görsel seçin.');
        return ['mime'=>'image/webp','bytes'=>base64_encode($safe),'width'=>$width,'height'=>$height];
    }
    public static function references(array $site):array
    {
        $images=$site['images']??[];
        return array_values(array_unique(array_filter([$images['banner']??null,$images['logo']??null,...($images['gallery']??[]),...array_column($site['products'],'imageKey'),...StorefrontShopDesign::assetsFor($site['shop']??[])])));
    }
    public static function prepareVideo(string $bytes):array
    {
        $length=strlen($bytes);if($length>2097152)Http::fail(413,'Pilot banner videosu en fazla 2 MB olabilir.');
        $at=0;$atoms=[];
        while($at+8<=$length){$size=unpack('N',substr($bytes,$at,4))[1];$type=substr($bytes,$at+4,4);if($size===0)$size=$length-$at;if($size<8||$at+$size>$length)Http::fail(415,'Standart MP4 biçiminde bir video seçin.');$atoms[]=$type;$at+=$size;}
        if($at!==$length||($atoms[0]??'')!=='ftyp'||!in_array('moov',$atoms,true)||!in_array('mdat',$atoms,true))Http::fail(415,'Geçerli bir MP4 video seçin.');
        return ['mime'=>'video/mp4','bytes'=>base64_encode($bytes),'width'=>0,'height'=>0];
    }
    public static function url(int $company,string $key):string{return '/api/storefront/media?company='.$company.'&key='.$key;}
    public function urls(int $company,array $site,bool $required=false):array
    {
        $urls=[];
        foreach(self::references($site) as $key){
            if($row=$this->db->one('SELECT payload FROM storefront_media WHERE company_id=? AND asset_key=?',[$company,$key])){
                $mime=json_decode($row['payload'],true,8,JSON_THROW_ON_ERROR)['mime']??'';$video=$key===($site['shop']['heroVideoKey']??null);
                $imageRefs=[...($site['images']['gallery']??[]),$site['images']['banner']??null,$site['images']['logo']??null,...array_column($site['products'],'imageKey'),...StorefrontShopDesign::assetsFor($site['shop']??[],false)];
                if(($video&&($mime!=='video/mp4'||in_array($key,$imageRefs,true)))||(!$video&&$mime!=='image/webp')){if($required)Http::fail(400,'Görsel ve video alanlarının dosya türlerini kontrol edin.');continue;}
                $urls[$key]=self::url($company,$key);
            }
            elseif($required)Http::fail(400,'Site görseli bulunamadı. Görseli yeniden yükleyin.');
        }
        return $urls;
    }
    public function upload(array $user,int $company,array $input):array
    {
        StorefrontPilot::require($this->db,$user,$company);$encoded=$input['bytes']??null;
        if(!is_string($encoded)||strlen($encoded)>6990508||($bytes=base64_decode($encoded,true))===false)Http::fail(400,'Görsel dosyasını kontrol edin.');
        $kind=$input['kind']??'image';if(!in_array($kind,['image','video'],true))Http::fail(400,'Dosya türünü kontrol edin.');
        $file=$kind==='video'?self::prepareVideo($bytes):self::prepare($bytes);$key=hash('sha256',$file['bytes']);$payload=json_encode($file,JSON_THROW_ON_ERROR);
        return $this->db->transaction(function()use($company,$key,$payload,$file){
            $this->db->one('SELECT id FROM companies WHERE id=?'.$this->db->lock(),[$company]);
            if(!$this->db->one('SELECT asset_key FROM storefront_media WHERE company_id=? AND asset_key=?',[$company,$key])){
                // Kaydedilmemiş eski denemeler, açık taslaklara zaman tanınarak temizlenir.
                $row=$this->db->one('SELECT payload FROM storefront_sites WHERE company_id=?',[$company]);$site=$row?json_decode($row['payload'],true,32,JSON_THROW_ON_ERROR):['products'=>[]];$keep=self::references($site);
                foreach($this->db->all('SELECT asset_key FROM storefront_media WHERE company_id=? AND created<?',[$company,gmdate('c',time()-604800)]) as $old)if(!in_array($old['asset_key'],$keep,true))$this->db->run('DELETE FROM storefront_media WHERE company_id=? AND asset_key=?',[$company,$old['asset_key']]);
                $size=(int)($this->db->one('SELECT SUM(LENGTH(payload)) AS total FROM storefront_media WHERE company_id=?',[$company])['total']??0);
                if($size+strlen($payload)>8388608)Http::fail(413,'Pilot görsel alanı doldu. Daha küçük veya daha önce yüklenmiş bir görsel seçin.');
                $this->db->run('INSERT INTO storefront_media(company_id,asset_key,payload,created) VALUES(?,?,?,?)',[$company,$key,$payload,gmdate('c')]);
            }
            return ['key'=>$key,'url'=>self::url($company,$key),'width'=>$file['width'],'height'=>$file['height'],'kind'=>$file['mime']==='video/mp4'?'video':'image'];
        });
    }
    public function show(array $user,int $company,mixed $key):never
    {
        StorefrontPilot::require($this->db,$user,$company);
        if(!is_string($key)||!preg_match('/^[a-f0-9]{64}$/D',$key))Http::fail(404,'Görsel bulunamadı.');
        $row=$this->db->one('SELECT payload FROM storefront_media WHERE company_id=? AND asset_key=?',[$company,$key]);if(!$row)Http::fail(404,'Görsel bulunamadı.');
        $file=json_decode($row['payload'],true,8,JSON_THROW_ON_ERROR);$mime=in_array($file['mime'],['image/webp','video/mp4'],true)?$file['mime']:'application/octet-stream';
        header('Content-Type: '.$mime);header('Cache-Control: private, no-store');$bytes=base64_decode($file['bytes'],true);$total=strlen($bytes);header('Accept-Ranges: bytes');
        if(isset($_SERVER['HTTP_RANGE'])){
            if(!preg_match('/^bytes=(\d*)-(\d*)$/D',$_SERVER['HTTP_RANGE'],$m)||($m[1]===''&&$m[2]==='')){http_response_code(416);header('Content-Range: bytes */'.$total);exit;}
            $start=$m[1]===''?max(0,$total-(int)$m[2]):(int)$m[1];$end=$m[1]===''||$m[2]===''?$total-1:min($total-1,(int)$m[2]);
            if($start>$end||$start>=$total){http_response_code(416);header('Content-Range: bytes */'.$total);exit;}
            http_response_code(206);header('Content-Range: bytes '.$start.'-'.$end.'/'.$total);$bytes=substr($bytes,$start,$end-$start+1);
        }
        header('Content-Length: '.strlen($bytes));echo $bytes;exit;
    }
}

<?php
declare(strict_types=1);
namespace Omnigo;

final class WebsiteMedia
{
    public function __construct(private Database $db){}
    public function upload(string $project,array $input):array
    {
        $bytes=$input['bytes']??null;if(!is_string($bytes)||strlen($bytes)>7000000||!($raw=base64_decode($bytes,true)))Http::fail(400,'Görsel dosyasını kontrol edin.');
        $file=StorefrontMedia::prepare($raw);$key=hash('sha256',$file['bytes']);$payload=json_encode($file,JSON_THROW_ON_ERROR);
        return $this->db->transaction(function()use($project,$key,$payload){
            $this->db->one('SELECT project_key FROM website_projects WHERE project_key=?'.$this->db->lock(),[$project]);
            if(!$this->db->one('SELECT asset_key FROM website_media WHERE project_key=? AND asset_key=?',[$project,$key])){
                $total=(int)($this->db->one('SELECT SUM(LENGTH(payload)) total FROM website_media WHERE project_key=?',[$project])['total']??0);if($total+strlen($payload)>20000000)Http::fail(413,'Bu sitenin görsel alanı doldu.');
                $this->db->run('INSERT INTO website_media(project_key,asset_key,payload,created) VALUES(?,?,?,?)',[$project,$key,$payload,gmdate('c')]);
            }$company=(int)$this->db->one('SELECT company_id FROM website_projects WHERE project_key=?',[$project])['company_id'];return ['key'=>$key,'url'=>self::managementUrl($company,$project,$key)];
        });
    }
    public function urls(string $project,array $site,bool $public,bool $strict=false):array
    {
        $company=$public?null:(int)$this->db->one('SELECT company_id FROM website_projects WHERE project_key=?',[$project])['company_id'];$urls=[];foreach(WebsiteModel::references($site) as $key){
            if(!$this->db->one('SELECT asset_key FROM website_media WHERE project_key=? AND asset_key=?',[$project,$key])){if($strict)Http::fail(400,'Bir görsel bu siteye ait değil.');continue;}
            $urls[$key]=$public?'/api/website-public/media?site='.$project.'&key='.$key:self::managementUrl($company,$project,$key);
        }return $urls;
    }

    private static function managementUrl(int $company,string $project,string $key):string
    {
        $route=WebsiteSession::required($company)?'/api/website-session/manage/media':'/api/websites/media';
        return $route.'?company='.$company.'&site='.$project.'&key='.$key;
    }
    public function show(string $project,string $key,?array $published=null):never
    {
        if(!preg_match('/^[a-f0-9]{64}$/D',$key)||($published!==null&&!in_array($key,WebsiteModel::references($published),true)))Http::fail(404,'Görsel bulunamadı.');
        $r=$this->db->one('SELECT payload FROM website_media WHERE project_key=? AND asset_key=?',[$project,$key]);if(!$r)Http::fail(404,'Görsel bulunamadı.');
        $file=json_decode($r['payload'],true,8,JSON_THROW_ON_ERROR);header('Content-Type: image/webp');header('Cache-Control: no-store');echo base64_decode($file['bytes'],true);exit;
    }
}

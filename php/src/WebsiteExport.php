<?php
declare(strict_types=1);
namespace Omnigo;

/** Yalnız yayımlanmış site dosyaları; portal kodu, oturum ve müşteri kaydı içermez. */
final class WebsiteExport
{
    public function __construct(private Database $db){}
    public function files(string $key):array
    {
        $data=(new WebsiteProjects($this->db))->publicData($key);$files=[];$root=dirname(__DIR__).'/public';if(!is_file($root.'/website-live.js'))$root=dirname(__DIR__,2).'/public';
        foreach(['website-live.js','website-site-view.js','website-format.js','website-rich-text.js','storefront-payment-methods.js','website-checkout.js','website-site.css'] as $name){$bytes=file_get_contents($root.'/'.$name);if($bytes===false)throw new \RuntimeException('Site yayın dosyaları okunamadı.');$files[$name]=$bytes;}
        unset($data['site']['checkout'],$data['checkoutMethods']);
        $data['media']=[];foreach(WebsiteModel::references($data['site']) as $asset){$r=$this->db->one('SELECT payload FROM website_media WHERE project_key=? AND asset_key=?',[$key,$asset]);if(!$r)Http::fail(409,'Yayımlanmış bir site görseli bulunamadı.');$file=json_decode($r['payload'],true,8,JSON_THROW_ON_ERROR);$files['media/'.$asset.'.webp']=base64_decode($file['bytes'],true);$data['media'][$asset]='./media/'.$asset.'.webp';}
        $files['website-data.json']=json_encode($data,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
        $title=htmlspecialchars($data['site']['brand'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        $files['index.html']='<!doctype html><html lang="tr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>'.$title.'</title><link rel="stylesheet" href="./website-site.css"></head><body data-website-export><div data-website-root>Site hazırlanıyor…</div><script type="module" src="./website-live.js"></script></body></html>';
        $files['.htaccess']='Options -Indexes' . "\n".'DirectoryIndex index.html'."\n".'<IfModule mod_headers.c>'."\n".'Header always set X-Content-Type-Options "nosniff"'."\n".'Header always set Referrer-Policy "strict-origin-when-cross-origin"'."\n".'Header always set Content-Security-Policy "default-src \'self\'; script-src \'self\'; style-src \'self\'; style-src-attr \'unsafe-inline\'; img-src \'self\'; frame-ancestors \'none\'; base-uri \'none\'; form-action \'self\'"'."\n".'</IfModule>'."\n";
        return $files;
    }
    public function download(string $key):never
    {
        if(!class_exists(\ZipArchive::class))Http::fail(503,'Yayın paketi arşivleme servisi hazır değil.');$file=tempnam(sys_get_temp_dir(),'omnigo-website-');
        try{$zip=new \ZipArchive();if($zip->open($file,\ZipArchive::OVERWRITE)!==true)throw new \RuntimeException('Yayın paketi hazırlanamadı.');foreach($this->files($key) as $name=>$bytes)$zip->addFromString($name,$bytes);$zip->close();header('Content-Type: application/zip');header('Content-Disposition: attachment; filename="web-sitesi-'.$key.'.zip"');header('Content-Length: '.filesize($file));readfile($file);}
        finally{@unlink($file);}exit;
    }
}

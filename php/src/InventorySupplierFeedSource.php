<?php
declare(strict_types=1);
namespace Omnigo;

final class InventorySupplierFeedSource
{
    public function __construct(private string $incoming){}

    public function read(array $profile):string
    {
        if(isset($profile['file']))return $this->file($profile['file']);
        $url=$profile['url']??null;$host=$profile['host']??null;
        if(!InventoryImageCandidates::valid($url)||!is_string($host)||strtolower((string)parse_url($url,PHP_URL_HOST))!==$host||parse_url($url,PHP_URL_FRAGMENT)!==null)
            throw new \DomainException('XML kaynak adresi onaylı HTTPS sunucusunda olmalı.');
        $addresses=gethostbynamel($host)?:[];
        if(!$addresses||array_filter($addresses,static fn($ip)=>!InventoryImageHttp::publicAddress($ip)))
            throw new \DomainException('XML kaynak adresi doğrulanamadı.');
        $body='';$handle=curl_init($url);
        if(!$handle)throw new \RuntimeException('XML HTTP istemcisi başlatılamadı.');
        curl_setopt_array($handle,[CURLOPT_HTTPGET=>true,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_PROXY=>'',CURLOPT_IPRESOLVE=>CURL_IPRESOLVE_V4,
            CURLOPT_RESOLVE=>[$host.':443:'.$addresses[0]],CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>15,
            CURLOPT_HTTPHEADER=>['Accept: application/xml, text/xml;q=0.9'],
            CURLOPT_WRITEFUNCTION=>static function($handle,string $chunk)use(&$body):int{
                if(strlen($body)+strlen($chunk)>InventorySupplierFeed::MAX_BYTES)return 0;
                $body.=$chunk;return strlen($chunk);
            }
        ]);
        try{$ok=curl_exec($handle);$status=(int)curl_getinfo($handle,CURLINFO_RESPONSE_CODE);}
        finally{curl_close($handle);}
        if($ok===false||$status!==200)throw new \RuntimeException('XML kaynağına ulaşılamadı veya yanıt sınırı aşıldı.');
        return $body;
    }

    private function file(mixed $name):string
    {
        if(!is_string($name)||!preg_match('/^[a-zA-Z0-9][a-zA-Z0-9._-]{0,100}\.xml$/D',$name))throw new \DomainException('XML dosya adı geçersiz.');
        $base=realpath($this->incoming);$file=$this->incoming.DIRECTORY_SEPARATOR.$name;
        if(!$base||is_link($this->incoming)||is_link($file)||!is_file($file)||dirname((string)realpath($file))!==$base)throw new \DomainException('XML dosyası bulunamadı.');
        $bytes=file_get_contents($file,false,null,0,InventorySupplierFeed::MAX_BYTES+1);
        if(!is_string($bytes)||strlen($bytes)>InventorySupplierFeed::MAX_BYTES)throw new \DomainException('XML dosyası okunamadı veya boyut sınırı aşıldı.');
        return $bytes;
    }
}

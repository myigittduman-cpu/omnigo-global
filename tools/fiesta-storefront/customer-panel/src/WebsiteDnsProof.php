<?php
declare(strict_types=1);
namespace Omnigo;

/** Never follow a submitted URL or send credentials. Pin probes to public IPv4 answers. */
final class WebsiteDnsProof
{
    private static function addresses(string $host):array
    {
        $addresses=[];
        foreach(@dns_get_record($host,DNS_A)?:[] as $row){
            $ip=$row['ip']??null;
            if(is_string($ip)&&filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4|FILTER_FLAG_GLOBAL_RANGE))$addresses[]=$ip;
        }
        return $addresses;
    }

    private static function probe(string $host,string $ip,string $proof):bool
    {
        $curl=curl_init();
        if(!$curl)return false;
        $body='';
        try{
            curl_setopt_array($curl,[
                CURLOPT_URL=>'https://'.$host.'/.well-known/omnigo-site',CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,
                CURLOPT_RESOLVE=>[$host.':443:'.$ip],CURLOPT_PROXY=>'',CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,
                CURLOPT_FOLLOWLOCATION=>false,CURLOPT_MAXREDIRS=>0,CURLOPT_CONNECTTIMEOUT=>4,CURLOPT_TIMEOUT=>8,
                CURLOPT_HTTPHEADER=>['Accept: text/plain','Cache-Control: no-cache'],
                CURLOPT_WRITEFUNCTION=>static function($handle,string $chunk)use(&$body):int{
                    if(strlen($body)+strlen($chunk)>128)return 0;
                    $body.=$chunk;return strlen($chunk);
                }
            ]);
            return curl_exec($curl)!==false&&curl_getinfo($curl,CURLINFO_RESPONSE_CODE)===200&&hash_equals($proof,$body);
        }finally{curl_close($curl);}
    }

    public static function check(array $row):array
    {
        $host=WebsiteDomains::hostname($row['host']);
        if(!preg_match('/^[a-z0-9-]{1,58}\.pages\.dev$/D',$row['target']))Http::fail(400,'Geçersiz barındırma adresi.');
        $txt=false;$https=false;$route=false;
        foreach(@dns_get_record('_omnigo.'.$host,DNS_TXT)?:[] as $item)
            if(hash_equals('omnigo-site='.$row['token'],$item['txt']??''))$txt=true;
        $cnames=[];
        foreach(@dns_get_record($host,DNS_CNAME)?:[] as $item)
            if(isset($item['target']))$cnames[]=strtolower(rtrim($item['target'],'.'));
        $route=in_array($row['target'],$cnames,true);
        if($txt){
            $ips=self::addresses($host);
            $edges=self::addresses($row['target']);
            if($ips&&$edges&&($route||!$cnames)){
                // Cloudflare can flatten a CNAME. In that case require the same package at the Pages edge as well.
                $https=self::probe($host,$ips[0],$row['proof']);
                if(!$route&&$https)$route=self::probe($host,$edges[0],$row['proof']);
            }
        }
        return compact('txt','route','https');
    }
}

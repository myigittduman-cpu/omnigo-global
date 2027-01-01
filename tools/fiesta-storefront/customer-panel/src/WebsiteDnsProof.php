<?php
declare(strict_types=1);
namespace Omnigo;

/** Never follow a submitted URL or send credentials. Pin probes to public IPv4 answers. */
final class WebsiteDnsProof
{
    private static function addresses(string $host,?bool &$missing=null):array
    {
        $addresses=[];
        $records=@dns_get_record($host,DNS_A)?:[];
        $missing=!array_column($records,'ip');
        foreach($records as $row){
            $ip=$row['ip']??null;
            if(is_string($ip)&&filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4|FILTER_FLAG_GLOBAL_RANGE))$addresses[]=$ip;
        }
        return $addresses;
    }

    /** Only for an owned custom hostname with an active deployment and no local A answer. */
    private static function publishedAddress(string $host,string $target):?string
    {
        $curl=curl_init();
        if(!$curl)return null;
        $body='';
        try{
            if(!curl_setopt_array($curl,[
                CURLOPT_URL=>'https://cloudflare-dns.com/dns-query?name='.rawurlencode($host).'&type=A',
                CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_PROXY=>'',CURLOPT_FOLLOWLOCATION=>false,
                CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_CONNECTTIMEOUT=>3,CURLOPT_TIMEOUT=>5,
                CURLOPT_HTTPHEADER=>['Accept: application/dns-json'],
                CURLOPT_WRITEFUNCTION=>static function($handle,string $part)use(&$body):int{
                    if(strlen($body)+strlen($part)>16384)return 0;
                    $body.=$part;
                    return strlen($part);
                }
            ])||curl_exec($curl)===false||curl_getinfo($curl,CURLINFO_RESPONSE_CODE)!==200)return null;
            $reply=json_decode($body,true,12);
            if(($reply['Status']??null)!==0||!empty($reply['TC'])||!is_array($reply['Answer']??null))return null;
            $alias=false;$addresses=[];
            foreach($reply['Answer'] as $record){
                if(!is_string($record['name']??null)||!is_string($record['data']??null))return null;
                $owner=strtolower(rtrim($record['name'],'.'));
                if(($record['type']??null)===5){
                    if($owner!==$host||strtolower(rtrim($record['data'],'.'))!==$target)return null;
                    $alias=true;
                }elseif(($record['type']??null)===1){
                    $ip=$record['data'];
                    if(!filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4|FILTER_FLAG_GLOBAL_RANGE))return null;
                    $addresses[$owner]=$ip;
                }
            }
            return $addresses[$alias?$target:$host]??null;
        }finally{curl_close($curl);}
    }

    private static function probe(string $host,string $ip,string $proof):bool
    {
        $curl=curl_init();
        if(!$curl)return false;
        $body='';
        try{
            if(!curl_setopt_array($curl,[
                CURLOPT_URL=>'https://'.$host.'/.well-known/omnigo-site',CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,
                CURLOPT_RESOLVE=>[$host.':443:'.$ip],CURLOPT_PROXY=>'',CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,
                CURLOPT_FOLLOWLOCATION=>false,CURLOPT_MAXREDIRS=>0,CURLOPT_CONNECTTIMEOUT=>4,CURLOPT_TIMEOUT=>8,
                CURLOPT_HTTPHEADER=>['Accept: text/plain','Cache-Control: no-cache'],
                CURLOPT_WRITEFUNCTION=>static function($handle,string $chunk)use(&$body):int{
                    if(strlen($body)+strlen($chunk)>128)return 0;
                    $body.=$chunk;return strlen($chunk);
                }
            ]))return false;
            return curl_exec($curl)!==false&&curl_getinfo($curl,CURLINFO_RESPONSE_CODE)===200&&hash_equals($proof,$body);
        }finally{curl_close($curl);}
    }

    public static function check(array $row,?\Closure $confirmPages=null):array
    {
        $host=WebsiteDomains::hostname($row['host']);
        if(!preg_match('/^[a-z0-9-]{1,58}\.pages\.dev$/D',$row['target']))Http::fail(400,'Geçersiz barındırma adresi.');
        $txt=false;$https=false;$route=false;
        foreach(@dns_get_record('_omnigo.'.$host,DNS_TXT)?:[] as $item)
            if(hash_equals('omnigo-site='.$row['token'],$item['txt']??''))$txt=true;
        $cnames=[];
        foreach(@dns_get_record($host,DNS_CNAME)?:[] as $item)
            if(isset($item['target']))$cnames[]=strtolower(rtrim($item['target'],'.'));
        $route=array_unique($cnames)===[$row['target']];
        if($txt&&($route||!$cnames)){
            $ips=self::addresses($host,$missing);
            if($missing&&$confirmPages!==null){
                // A cached negative answer must not prevent an active custom domain from being verified.
                $route=$confirmPages()===true;
                $ip=$route?self::publishedAddress($host,$row['target']):null;
                $https=$ip!==null&&self::probe($host,$ip,$row['proof']);
                return compact('txt','route','https');
            }
            $https=$ips&&self::probe($host,$ips[0],$row['proof']);
            if($https&&$confirmPages!==null){
                // Confirm the exact deployment without depending on public DNS for pages.dev.
                $route=$confirmPages()===true;
            }elseif($https&&!$route){
                // A flattened manual CNAME still needs independent proof at the Pages edge.
                $edges=self::addresses($row['target']);
                $route=$edges&&self::probe($host,$edges[0],$row['proof']);
            }
        }
        return compact('txt','route','https');
    }
}

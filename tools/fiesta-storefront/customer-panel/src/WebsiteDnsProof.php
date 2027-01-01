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

    /** @param 'A'|'CNAME'|'TXT' $type */
    private static function publicDns(string $host,string $type):?array
    {
        $curl=curl_init();
        if(!$curl)return null;
        $body='';
        try{
            if(!curl_setopt_array($curl,[
                CURLOPT_URL=>'https://cloudflare-dns.com/dns-query?name='.rawurlencode($host).'&type='.$type,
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
            return $reply;
        }finally{curl_close($curl);}
    }

    /** Accept exactly one authenticated record at its original owner, with no alias chain. */
    private static function signedValue(string $host,string $type):?string
    {
        $number=match($type){'TXT'=>16,'CNAME'=>5};
        $reply=self::publicDns($host,$type);
        if(($reply['AD']??null)!==true||!empty($reply['CD'])||!is_array($reply['Question']??null)||count($reply['Question'])!==1||
            count($reply['Answer'])!==1)return null;
        $question=$reply['Question'][0]??null;
        $answer=$reply['Answer'][0]??null;
        foreach([$question,$answer] as $item){
            if(($item['type']??null)!==$number||!is_string($item['name']??null)||
                strtolower(rtrim($item['name'],'.'))!==$host)return null;
        }
        return is_string($answer['data']??null)?$answer['data']:null;
    }

    /** Only for an owned custom hostname with an active deployment and no local A answer. */
    private static function publishedAddress(string $host,string $target,bool $requireAlias=false):?string
    {
        $reply=self::publicDns($host,'A');
        $alias=false;$addresses=[];
        foreach($reply['Answer']??[] as $record){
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
        if($requireAlias&&!$alias)return null;
        return $addresses[$alias?$target:$host]??null;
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
        $localTxt=@dns_get_record('_omnigo.'.$host,DNS_TXT)?:[];
        foreach($localTxt as $item)
            if(hash_equals('omnigo-site='.$row['token'],$item['txt']??''))$txt=true;
        $cnames=[];
        $localAliases=@dns_get_record($host,DNS_CNAME)?:[];
        foreach($localAliases as $item)
            if(isset($item['target']))$cnames[]=strtolower(rtrim($item['target'],'.'));
        $route=array_unique($cnames)===[$row['target']];
        // A previous delegation can leave a negative answer on the hosting resolver.
        // Never override an existing record, even if it points at a private address.
        if(!$localTxt&&!$localAliases&&$confirmPages!==null){
            self::addresses($host,$missing);
            if(!$missing||$confirmPages()!==true)return compact('txt','route','https');
            $proof=self::signedValue('_omnigo.'.$host,'TXT');
            $expected='omnigo-site='.$row['token'];
            $txt=$proof!==null&&(hash_equals($expected,$proof)||hash_equals('"'.$expected.'"',$proof));
            if($txt){
                $alias=self::signedValue($host,'CNAME');
                $route=$alias!==null&&strtolower(rtrim($alias,'.'))===$row['target'];
                $ip=$route?self::publishedAddress($host,$row['target'],true):null;
                $https=$ip!==null&&self::probe($host,$ip,$row['proof']);
            }
            return compact('txt','route','https');
        }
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

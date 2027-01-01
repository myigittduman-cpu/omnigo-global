<?php
declare(strict_types=1);
namespace Omnigo;

if(PHP_SAPI!=='cli')exit(1);

/** Network doubles for the real DNS and HTTPS proof checks. */
final class PagesNetwork
{
    public static string $host='';
    public static string $txt='';
    public static string $body='';
    public static array $aliases=[];
    public static array $reply=[];
    public static array $signedReplies=[];
    public static bool $noTxt=false;
    public static int $dnsQueries=0;
    public static bool $missing=false;
    public static string $address='1.1.1.1';
    public static ?string $edge=null;
    public static int $edgeLookups=0;
    public static int $status=200;
    public static int $probes=0;
}

function dns_get_record(string $host,int $type):array
{
    if($type===DNS_TXT&&$host==='_omnigo.'.PagesNetwork::$host)return PagesNetwork::$noTxt?[]:[['txt'=>PagesNetwork::$txt]];
    if($type===DNS_CNAME&&$host===PagesNetwork::$host)
        return array_map(static fn(string $alias):array=>['target'=>$alias],PagesNetwork::$aliases);
    if($type===DNS_A&&$host===PagesNetwork::$host)return PagesNetwork::$missing?[]:[['ip'=>PagesNetwork::$address]];
    if($type===DNS_A&&str_ends_with($host,'.pages.dev')){
        PagesNetwork::$edgeLookups++;
        return PagesNetwork::$edge===null?[]:[['ip'=>PagesNetwork::$edge]];
    }
    throw new \RuntimeException('Unexpected DNS query');
}

function curl_init():\stdClass{return new \stdClass();}
function curl_setopt_array(\stdClass $handle,array $options):bool
{
    $host=PagesNetwork::$host;
    $base='https://cloudflare-dns.com/dns-query?name=';
    $queries=[$base.$host.'&type=A'=>'A',$base.$host.'&type=CNAME'=>'CNAME',$base.'_omnigo.'.$host.'&type=TXT'=>'TXT'];
    if(isset($queries[$options[CURLOPT_URL]])){
        must($options[CURLOPT_SSL_VERIFYHOST]===2&&$options[CURLOPT_SSL_VERIFYPEER]===true&&
            $options[CURLOPT_FOLLOWLOCATION]===false&&$options[CURLOPT_HTTPHEADER]===['Accept: application/dns-json'],'safe DNS lookup');
        $handle->write=$options[CURLOPT_WRITEFUNCTION];
        $handle->dns=$queries[$options[CURLOPT_URL]];
        return true;
    }
    must($options[CURLOPT_URL]==='https://'.$host.'/.well-known/omnigo-site'&&
        $options[CURLOPT_SSL_VERIFYPEER]===true&&$options[CURLOPT_SSL_VERIFYHOST]===2&&
        $options[CURLOPT_FOLLOWLOCATION]===false&&$options[CURLOPT_PROXY]===''&&
        in_array($options[CURLOPT_RESOLVE], [[$host.':443:'.PagesNetwork::$address],[$host.':443:'.PagesNetwork::$edge]],true),
        'Expected pinned HTTPS verification');
    $handle->write=$options[CURLOPT_WRITEFUNCTION];
    return true;
}
function curl_exec(\stdClass $handle):bool
{
    if(!empty($handle->dns)){
        PagesNetwork::$dnsQueries++;
        $raw=json_encode($handle->dns==='A'?PagesNetwork::$reply:(PagesNetwork::$signedReplies[$handle->dns]??[]),JSON_THROW_ON_ERROR);
        return ($handle->write)($handle,$raw)===strlen($raw);
    }
    PagesNetwork::$probes++;
    return ($handle->write)($handle,PagesNetwork::$body)===strlen(PagesNetwork::$body);
}
function curl_getinfo(\stdClass $handle,int $option):int{return PagesNetwork::$status;}
function curl_close(\stdClass $handle):void{}

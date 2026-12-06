<?php
declare(strict_types=1);
namespace Omnigo;

final class CiceksepetiRateLimit
{
    public static function retryAfter(string $url,int $status,string $body):?int
    {
        if($status!==400||!in_array(parse_url($url,PHP_URL_HOST),['apis.ciceksepeti.com','sandbox-apis.ciceksepeti.com'],true))return null;
        $data=json_decode($body,true,16);
        $message=$data['Message']??$data['message']??null;
        if(!is_string($message)||!str_starts_with($message,'Limit aşımı!'))return null;
        if(preg_match('/Kalan Süre:\s*(\d{1,4})\s+saniye/u',$message,$match))return (int)$match[1]+3;
        return 600;
    }
}

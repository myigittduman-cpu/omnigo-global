<?php
declare(strict_types=1);
namespace Omnigo;

final class SyncFreshness
{
    public const TARGET_SECONDS=120;
    public const ALERT_SECONDS=300;
    public static function fast(string $provider): bool{return in_array($provider,['n11','idefix','pazarama','koctas','hepsiburada','pttavm','trendyol'],true);}
    public static function age(?string $last,int $now): ?int
    {
        $stamp=$last?strtotime($last):false;return $stamp===false?null:max(0,$now-$stamp);
    }
    public static function recentOrderSuccess(array $state,?string $fallback):?string
    {
        $recent=$state['recentOrders']??[];
        $completed=strtotime($recent['lastSuccessAt']??'')?:0;
        $through=$recent['watermark']??null;
        // A completed historical catch-up page is not evidence of current coverage.
        if(!is_int($through)||$through<=0||!$completed)return $fallback;
        $verified=min($completed,$through);
        return $verified>(strtotime($fallback??'')?:0)?gmdate(DATE_ATOM,$verified):$fallback;
    }
}

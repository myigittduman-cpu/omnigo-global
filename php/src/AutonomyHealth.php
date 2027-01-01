<?php
declare(strict_types=1);
namespace Omnigo;

/** Reduce two or more audit samples without exposing provider messages or customer data. */
final class AutonomyHealth
{
    private const LABELS = [
        'orders'=>'sipariş', 'catalog'=>'katalog', 'questions'=>'soru',
        'requests'=>'iptal ve iade', 'payouts'=>'hakediş', 'updates'=>'stok ve fiyat',
    ];
    private const OFF = ['disabled','inactive','not_configured','not_supported','unsupported','manual','external'];
    private const ERRORS = ['missing_queue','retry','error','stale','blocked','failed','uncertain','unavailable','delayed'];
    private const LOGIN = ['login_required','reauth_required','reauth','session_expired','seller_login_required'];
    private const AGE = 1200;

    /** Pass the previous return value as $previous, never a different tenant's history. */
    public static function inspect(array $snapshot, array $previous, int $now): array
    {
        $date = $snapshot['capturedAt'] ?? null;
        $at = is_int($date) ? $date : (is_string($date) && preg_match('/^\d{4}-\d{2}-\d{2}T/', $date) ? strtotime($date) : 0);
        if (!$at || $at < 0 || $at > $now + 60) $at = 0;
        $prior = (int)($previous['capturedAt'] ?? 0);
        $old = is_array($previous['stores'] ?? null) ? $previous['stores'] : [];
        $current = is_array($snapshot['stores'] ?? null) ? $snapshot['stores'] : [];
        $result = ['capturedAt'=>$at, 'stores'=>[]];
        $incomplete = !$at || ($snapshot['complete'] ?? false) !== true || !$current;
        foreach ($current + ($incomplete ? $old : []) as $id=>$_) {
            if (!is_int($id) || $id <= 0) continue;
            $before = $old[$id]['pending'] ?? [];
            $store = $current[$id] ?? null;
            $channels = is_array($store['channels'] ?? null) ? $store['channels'] : [];
            $issues = $pending = $alerts = $delays = [];
            $missing = !$at || !is_array($store['channels'] ?? null);
            $stale = $at && $now - $at >= self::AGE;
            if ($missing || $stale || $incomplete) {
                $start = $missing ? ($prior > 0 && $prior <= $now ? $prior : $now) : $at;
                $since = $pending['snapshot'] = min($start, (int)($before['snapshot'] ?? $start));
                if ($now - $since >= self::AGE) {
                    $issues[] = $missing || $stale ? 'Aktarım kontrolü 20 dakikadır güncellenmedi.' : 'Aktarım kontrolü 20 dakikadır eksik.';
                }
            }
            if (!$missing && !$stale) {
                foreach (self::errors($channels, $store['queueErrors'] ?? [],$at) as $key=>$message) {
                    $start = $before[$key] ?? null;
                    $since = is_int($start) && $start > 0 && $start <= $prior && $prior <= $at ? $start : $at;
                    // A completed poll between samples separates two incidents. A queue
                    // failure or a login problem still has its own independent lifetime.
                    if (str_ends_with($key,'.orders') && substr_count($key,'.')===1) {
                        $market = explode('.',$key,2)[0];
                        $sample = $channels[$market]['orders'] ?? null;
                        $last = is_array($sample) ? ($sample['lastSuccessAt'] ?? null) : null;
                        $success = is_string($last) && preg_match('/^\d{4}-\d{2}-\d{2}T/', $last) ? strtotime($last) : false;
                        $previousDelay = $old[$id]['delays'][$key] ?? null;
                        $delays[$key] = is_int($previousDelay) && $previousDelay > 0 && $previousDelay <= $since ? $previousDelay : $since;
                        if ($success && $success > $prior && $success <= $at && $since < $at
                            && in_array($sample['status'] ?? '', ['error','retry','stale','delayed'], true)) {
                            $since = $at;
                        }
                        // Keep persistent latency visible even if occasional polls succeed.
                        if ($at - $delays[$key] >= 900 && $since > $delays[$key] && $at - $since <= 300) {
                            $alerts[$key] = $issues[] = MarketplaceCatalog::LABELS[$market].' sipariş aktarımında 15 dakikadır tekrarlayan gecikmeler var.';
                        }
                    }
                    $pending[$key] = $since;
                    // Re-reading the same snapshot cannot turn a transient failure into an alert.
                    if ($at - $since > 300) {
                        $issues[] = $message;
                        $alerts[$key] = $message;
                    }
                }
            }
            if (isset($pending['snapshot']) && $now - $pending['snapshot'] >= self::AGE) $alerts['snapshot'] = $issues[0];
            $result['stores'][$id] = ['alerts'=>$alerts, 'issues'=>array_values(array_unique($issues)), 'pending'=>$pending,
                'channels'=>$missing ? (int)($old[$id]['channels'] ?? 0) : count($channels)];
            if ($delays) $result['stores'][$id]['delays']=$delays;
        }
        return $result;
    }

    /** A narrowing incident is not a new failure. Require two distinct healthy audits before closing. */
    public static function notification(array $store, array $old, array $sample, bool $complete, int $at, bool $muteStock): array
    {
        $alerts = $store['alerts'] ?? [];
        $active = $old['active'] ?? [];
        $new = [];
        foreach ($alerts as $key=>$message) {
            if ($muteStock && str_contains($key,'.updates')) continue;
            if (!isset($active[$key]) && !in_array($message,$old['legacy'] ?? [],true)) $new[] = $message;
            $active[$key] = true;
        }
        $open = !empty($old['open']);
        if (!$active && !$open) return [null,[]];
        $valid = $complete && $at > 0 && !empty($sample['channels']) && !isset($store['pending']['snapshot']);
        $confirmed = [];
        $recovered = false;
        if (!$active && $open) $active['snapshot'] = true;
        foreach ($active as $key=>$_) {
            if ($muteStock && str_contains($key,'.updates')) {
                unset($active[$key]);
                continue;
            }
            if (!$valid || isset($alerts[$key]) || !self::resolved($key,$store,$sample)) continue;
            $first = (int)($old['clearAt'][$key] ?? $at);
            if ($at > $first) { unset($active[$key]); $recovered = true; }
            else $confirmed[$key] = $at;
        }
        if (!$active) return [$open && $recovered ? '' : null,[]];
        $state = ['active'=>$active,'open'=>true];
        if ($confirmed) $state['clearAt']=$confirmed;
        return [$new ? implode(' ',array_unique($new)) : null,$state];
    }

    private static function resolved(string $key,array $store,array $sample): bool
    {
        if (isset($store['pending'][$key])) return false;
        if ($key === 'snapshot') return true;
        [$market,$service] = explode('.',$key,3);
        foreach ($sample['queueErrors'] ?? [] as $job) {
            if (($job['provider'] ?? '') !== $market) continue;
            if ($service === 'queue' || ($job['service'] ?? null) === $service) return false;
        }
        if ($service === 'queue') return true;
        $item = $sample['channels'][$market][$service] ?? null;
        $status = is_array($item) ? ($item['status'] ?? null) : $item;
        return in_array($status,['ready','succeeded','complete','no_records','probe',...self::OFF],true)
            && !isset($store['pending']["$market.$service"]) && !isset($store['pending']["$market.$service.login"]);
    }

    private static function errors(array $channels, mixed $queue,int $at): array
    {
        $errors = $active = [];
        foreach ($channels as $slug=>$channel) {
            $label = MarketplaceCatalog::LABELS[$slug] ?? null;
            if (!$label || !is_array($channel) || ($channel['enabled'] ?? true) === false) continue;
            foreach (self::LABELS as $service=>$name) {
                $item = $channel[$service] ?? null;
                $status = is_string($item) ? $item : ($item['status'] ?? null);
                if (!$status || in_array($status, self::OFF, true) || ($item['enabled'] ?? true) === false) continue;
                $active[$slug][$service] = true;
                $key = "$slug.$service";
                if (in_array($status, self::LOGIN, true) || ($item['loginRequired'] ?? false) === true) {
                    $errors[$key.'.login'] = "$label $name aktarımı için satıcı oturumunu yenileyin.";
                } elseif ($service==='payouts' && $status==='probe' && in_array($slug,['idefix','pttavm','ciceksepeti'],true)
                    && ($last=strtotime($item['panelLastSuccessAt']??$item['lastSuccessAt']??'')) && $at-$last>=2700) {
                    $errors[$key]="$label hakediş kaynağı en az 45 dakikadır güncellenmedi. Satıcı oturumunu kontrol edin.";
                } elseif ($service === 'payouts' && !empty($channel['mer2'])) {
                    $errors[$key] = "$label hakediş aktarımı başarısız (MER-2).";
                } elseif (in_array($status, self::ERRORS, true) || ($service === 'catalog' && !empty($channel['catalogFailure']))) {
                    $errors[$key] = "$label $name aktarımı tamamlanamadı.";
                }
            }
        }
        foreach (is_array($queue) ? $queue : [] as $job) {
            $slug = $job['provider'] ?? null;
            $scope = $job['service'] ?? null;
            if (!is_string($slug) || empty($active[$slug]) || ($job['enabled'] ?? true) === false
                || ($scope !== null && (!is_string($scope) || empty($active[$slug][$scope])))
                || !in_array($job['state'] ?? null, ['blocked','failed','pending','running'], true)) continue;
            if (!empty($job['mer2']) || isset($errors["$slug.$scope"], $active[$slug][$scope])) continue;
            $errors[$slug.'.queue.'.($scope ?? '')] = MarketplaceCatalog::LABELS[$slug].' aktarım kuyruğunda sorun var.';
        }
        return $errors;
    }
}

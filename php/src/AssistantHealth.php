<?php
declare(strict_types=1);

namespace Omnigo;

final class AssistantHealth
{
    private const SERVICES = [
        'orders'=>'sipariş', 'catalog'=>'katalog', 'requests'=>'iptal/iade',
        'questions'=>'soru', 'payouts'=>'hakediş', 'updates'=>'stok/fiyat',
    ];

    public static function answer(array $user, int $company, bool $summary): string
    {
        if (($user['role'] ?? '') !== 'admin' || empty($user['id']) || $company < 1
            || !empty($user['websiteOnly']) || (!empty($user['company_id']) && (int)$user['company_id'] !== $company)) return '';
        return self::report(dirname(__DIR__).'/storage/marketplace-audit', $company, $summary, time());
    }

    private static function report(string $dir, int $company, bool $summary, int $now): string
    {
        $clock = (new \DateTimeImmutable('@'.$now))->setTimezone(new \DateTimeZone('Europe/Istanbul'));
        $latest = self::read($dir.'/latest.json', $company, $now);
        if ($summary) {
            if (!$latest || !$latest['outages'] || $now-$latest['at']>900) return '';
            $bucket=intdiv($latest['at'],300)-1;
            $prior=self::read($dir.'/slot-'.($bucket%2016).'.json',$company,$now);
            if (!$prior || intdiv($prior['at'],300)!==$bucket) return '';
            $confirmed=[];
            foreach ($latest['outages'] as $key=>[$label,$success]) {
                if (!isset($prior['outages'][$key]) || $prior['outages'][$key][1]!==$success) continue;
                if ($success && $success>=$prior['at']) continue;
                $confirmed[]=$label;
            }
            return $confirmed ? 'Aktarım kesintisi · '.implode(', ',$confirmed).' ('.$clock->setTimestamp($latest['at'])->format('d/m/Y H:i').')' : '';
        }
        $lines = [];
        if (!$latest) {
            $lines[] = 'Seçili mağazanın son aktarım kontrolü bulunamadı veya okunamadı.';
        } else {
            $stamp = $clock->setTimestamp($latest['at'])->format('d/m/Y H:i');
            $text = 'Son aktarım kontrolü '.$stamp.'.';
            if ($now - $latest['at'] > 900) $text .= ' Veri güncel değil.';
            if (!$latest['complete']) $text .= ' Kontrol eksik.';
            if (!$latest['channels']) $text .= ' İzlenen bağlantı bulunamadı.';
            $lines[] = $text;
            foreach (['error'=>'Hata', 'delay'=>'Gecikme', 'mer2'=>'MER-2'] as $type=>$label) {
                $items = $latest[$type];
                if ($items) $lines[] = $label.' ('.count($items).') — '.implode(', ', array_slice($items,0,8)).'.';
            }
            if ($latest['channels'] && !$latest['error'] && !$latest['delay'] && !$latest['mer2']) {
                $lines[] = 'İncelenen bağlantılarda hata veya gecikme işareti yok.';
            }
        }

        $start = intdiv($clock->setTime(0,0)->getTimestamp(), 300);
        $end = intdiv($now, 300);
        $counts = ['error'=>[], 'delay'=>[], 'mer2'=>[]];
        $valid = $partial = 0;
        for ($bucket=$end; $bucket >= $start; --$bucket) {
            $sample = self::read($dir.'/slot-'.($bucket % 2016).'.json', $company, $now);
            if (!$sample || intdiv($sample['at'], 300) !== $bucket) continue;
            ++$valid;
            if (!$sample['complete'] || !$sample['channels']) ++$partial;
            foreach ($counts as $type=>$_) {
                if ($sample[$type]) $counts[$type][] = $clock->setTimestamp($sample['at'])->format('H:i');
            }
        }
        $missing = $end - $start + 1 - $valid;
        $lines[] = "Bugün İstanbul saatiyle $valid kontrol örneği, $missing eksik, $partial kısmi.";
        if ($valid) {
            foreach (['error'=>'Hata', 'delay'=>'Gecikme', 'mer2'=>'MER-2'] as $type=>$label) {
                $times = $counts[$type];
                $lines[] = $label.' görülen örnek sayısı '.count($times).($times ? ' (son saatler '.implode(', ',array_slice($times,0,5)).')' : '').'.';
            }
            $lines[] = 'Aynı sorun birden fazla örnekte görülebilir.';
        }
        return implode("\n",$lines);
    }

    private static function read(string $path, int $company, int $now): ?array
    {
        try {
            if (is_link(dirname($path)) || is_link($path) || !is_file($path)) return null;
            $json = @file_get_contents($path, false, null, 0, 2097153);
            if (!$json || strlen($json) > 2097152) return null;
            $data = json_decode($json,true,32,JSON_THROW_ON_ERROR);
            $store = $data['stores'][$company] ?? null;
            $stamp = $data['capturedAt'] ?? '';
            if (!is_array($store['channels'] ?? null) || !is_array($store['queueErrors'] ?? null)
                || !is_string($stamp) || !preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(Z|[+-]\d\d:\d\d)$/D',$stamp)) return null;
            $at = strtotime($stamp);
            if (!$at || $at > $now) return null;
            $complete = ($data['complete'] ?? false) === true;
            $channels = $error = $delay = $mer2 = $outages = [];
            foreach ($store['channels'] as $provider=>$channel) {
                $name = MarketplaceCatalog::LABELS[$provider] ?? null;
                if (!$name || !is_array($channel)) { $complete = false; continue; }
                $channels[] = $name;
                if ($provider === 'pazarama' && ($channel['mer2'] ?? false) === true) $mer2[] = $name;
                foreach (self::SERVICES as $key=>$label) {
                    $status = $key === 'updates' ? ($channel[$key] ?? null) : ($channel[$key]['status'] ?? null);
                    if ($key === 'updates' && $status === null) continue;
                    if (in_array($status,['error','failed','blocked','missing_queue'],true)) {
                        $last=$channel[$key]['lastSuccessAt']??null;
                        $outages[$provider.':'.$key]=["$name $label",$last===null?null:strtotime($last)];
                    }
                    if (($key === 'catalog' && !empty($channel['catalogFailure']))
                        || in_array($status, ['error','failed','blocked','retry','missing_queue'],true)) {
                        $error[] = "$name $label";
                    } elseif (in_array($status,['stale','delayed'],true)) {
                        $delay[] = "$name $label";
                    } elseif (!is_string($status) || in_array($status,['unknown','partial','unverified','uncertain','unavailable'],true)) {
                        $complete = false;
                    }
                }
            }
            foreach ($store['queueErrors'] as $job) {
                $name = MarketplaceCatalog::LABELS[$job['provider'] ?? ''] ?? 'Diğer';
                if (($job['provider'] ?? '') === 'pazarama' && ($job['mer2'] ?? false) === true) $mer2[] = $name;
                if (in_array($job['state'] ?? '', ['failed','blocked'],true) || ($job['attempts'] ?? 0) > 0) $error[] = "$name görev kuyruğu";
                elseif (($job['state'] ?? '') === 'running') $delay[] = "$name görev kuyruğu";
                elseif (($job['state'] ?? '') === 'pending') continue; // First poll can be waiting for an empty statement.
                else $complete = false;
            }
            $mer2 = array_unique($mer2);
            return compact('at','complete','channels','error','delay','mer2','outages');
        } catch (\Throwable) {
            return null;
        }
    }
}

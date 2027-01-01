<?php
declare(strict_types=1);
namespace Omnigo;

/** One incident or one proven renewal. No seller, customer or payout data leaves Omnigo. */
final class FiestaRenewalWatch
{
    private const STORES = [
        'fiesta'=>['company'=>4, 'start'=>1798839588, 'tag'=>'OGW270102F6B'],
        'vizyona'=>['company'=>1, 'start'=>1798840997, 'tag'=>'OGW270102V7C'],
        'terzioglu'=>['company'=>2, 'start'=>1798840990, 'tag'=>'OGW270102T9D'],
    ];
    private const CODES = [
        'waiting'=>'00', 'renewed'=>'01', 'verification'=>'11', 'login'=>'12',
        'profile'=>'13', 'report'=>'14', 'receipt'=>'15', 'interrupted'=>'16',
        'stale'=>'17', 'observer'=>'18',
    ];
    private const MAILBOX = 'admin@omnigoglobal.com';

    public function __construct(private readonly string $directory, private readonly string $store = 'fiesta')
    {
        if (!isset(self::STORES[$store])) throw new \InvalidArgumentException('Unsupported watch scope');
    }

    private function locked(callable $action): array
    {
        $path = $this->directory.'/'.$this->store.'-renewal-watch.json';
        if (is_link($path) || is_link($path.'.lock')) throw new \RuntimeException('Watch path');
        $lock = fopen($path.'.lock', 'c');
        if (!$lock) throw new \RuntimeException('Watch lock');
        try {
            if (!flock($lock, LOCK_EX)) throw new \RuntimeException('Watch busy');
            $state = is_file($path)
                ? json_decode((string)file_get_contents($path), true, 6, JSON_THROW_ON_ERROR)
                : ['last'=>0,'code'=>'waiting','at'=>0,'armed'=>false,'done'=>false];
            if (!is_array($state) || !isset(self::CODES[$state['code'] ?? ''])
                || !is_int($state['last'] ?? null) || !is_int($state['at'] ?? null)
                || !is_bool($state['armed'] ?? null) || !is_bool($state['done'] ?? null)) {
                throw new \UnexpectedValueException('Watch state');
            }
            $next = $action($state);
            if ($next !== $state) {
                $bytes = json_encode($next, JSON_THROW_ON_ERROR);
                $tmp = $path.'.tmp';
                if (is_link($tmp) || file_put_contents($tmp, $bytes, LOCK_EX) !== strlen($bytes)
                    || !chmod($tmp, 0600) || !rename($tmp, $path)) throw new \RuntimeException('Watch write');
            }
            return $next;
        } finally {
            fclose($lock);
        }
    }

    public function receive(Database $db, array $scope, array $input, int $now): array
    {
        $target = self::STORES[$this->store];
        $code = $input['outcome'] ?? null;
        $at = $input['at'] ?? null;
        if (($scope['store'] ?? '') !== $this->store || ($scope['companyId'] ?? null) !== $target['company']
            || ($input['mode'] ?? null) !== $this->store.'-renewal' || count($input) !== 3
            || !is_string($code) || !isset(self::CODES[$code]) || !is_int($at)
            || $at <= $target['start'] || $at > $now + 30 || ($code === 'waiting' && $at < $now - 180)) {
            Http::fail(400, 'İzleme kaydı doğrulanamadı.');
        }
        if ($code === 'renewed') {
            $record = (new FinanceStore($db))->state($target['company'], UpcomingPayoutAdapter::stateKey('idefix'));
            $pub = json_decode($record['payload'] ?? '{}', true, 32, JSON_THROW_ON_ERROR)['published'] ?? [];
            $checked = $pub['checkedAt'] ?? null;
            if (($pub['connection'] ?? null) !== $scope['connection'] || !is_int($checked)
                || $checked <= $target['start'] || abs($at - $checked) > 180 || empty($pub['days'])) {
                $code = 'receipt';
            }
        }
        $state = $this->locked(static function(array $state) use ($now, $at, $code): array {
            if ($state['code'] === 'waiting') {
                $state['last'] = $now;
                $state['at'] = $at;
                $state['code'] = $code;
            }
            return $state;
        });
        return ['observed'=>true, 'closed'=>$state['code'] !== 'waiting'];
    }

    /** Add one opaque, read, archived marker in the linked mailbox. Never send email. */
    private function signal(\Closure $api, string $code, int $time): void
    {
        $tag = self::STORES[$this->store]['tag'];
        $stage = $code === 'waiting' ? 'armed' : 'end';
        $id = strtolower($tag).'-'.$stage.'@omnigoglobal.com';
        $query = http_build_query(['q'=>'in:anywhere rfc822msgid:'.$id,
            'fields'=>'messages(id),resultSizeEstimate,nextPageToken','maxResults'=>1]);
        $prior = $api('GET', 'messages?'.$query);
        if (!empty($prior['messages'][0]['id'])) return;
        if (($prior['resultSizeEstimate'] ?? null) !== 0 || isset($prior['nextPageToken'])) {
            throw new \UnexpectedValueException('Signal lookup');
        }
        $raw = implode("\r\n", [
            'From: Omnigo <'.self::MAILBOX.'>', 'To: '.self::MAILBOX, 'Message-ID: <'.$id.'>',
            'Date: '.gmdate('r'), 'Subject: '.$tag.' '.$stage.' '.self::CODES[$code],
            'MIME-Version: 1.0', 'Content-Type: text/plain; charset=UTF-8', '',
            $tag.' '.self::CODES[$code].' '.gmdate('Y-m-d H:i:s', $time+10800).' TSİ',
        ]);
        $response = $api('POST', 'messages?internalDateSource=receivedTime', ['raw'=>GmailWorkspace::encode($raw)]);
        if (!preg_match('/^[a-f0-9]+$/D', $response['id'] ?? '')) throw new \UnexpectedValueException('Signal');
    }

    public function tick(int $now, \Closure $mailbox): array
    {
        $state = $this->locked(static function(array $state) use ($now): array {
            if ($state['code'] === 'waiting' && $state['last'] && $now - $state['last'] > 1200) {
                $state['code'] = 'observer';
                $state['at'] = $now;
            }
            return $state;
        });
        if (!$state['last'] || $state['done'] || ($state['armed'] && $state['code'] === 'waiting')) return $state;
        $this->signal($mailbox(), $state['code'], $state['at']);
        return $this->locked(static function(array $next) use ($state): array {
            if ($state['code'] === 'waiting') $next['armed'] = true;
            else $next['done'] = true;
            return $next;
        });
    }
}

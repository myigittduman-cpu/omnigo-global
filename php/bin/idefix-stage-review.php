<?php
declare(strict_types=1);

use Omnigo\{Database, DeliveryCipher, GmailWorkspace};

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/** Isolated STAGE lookup. No seller or production permissions are inferred here. */
final class IdefixStageReview
{
    private const MAILBOX = 'admin@omnigoglobal.com';
    private const BARCODE = '2095427010105';
    private const SKU = 'OG954-QA-270101';
    private const RECEIPT = '954b-6b37a5a9ebd96';
    private const QUERY = '?barcode='.self::BARCODE.'&page=1&limit=100';
    private const ROOT = 'https://ide-pimapi.idefiks.net/api/connector/';
    private const DECISIONS = [
        'ready_for_sale' => 'Ürün satışa hazır olarak onaylandı.',
        'decline' => 'Ürün reddedildi.',
        'platform_declined' => 'İdefix ürünü reddetti.',
        'vendor_declined' => 'Satıcı eşleşmeyi reddetti.',
    ];

    public static function mailbox(string $root): Closure
    {
        $config = require $root.'/config.php';
        if (!empty($config['store_review'])) throw new RuntimeException();
        $options = $config['gmail'] ?? [];
        $file = $root.'/storage/gmail.config.php';
        if (is_file($file)) $options = array_replace($options, require $file);
        $workspace = new GmailWorkspace(new Database($config['database']), $options, $config['origin'],
            new DeliveryCipher($root.'/storage/backup.key'));
        if (($workspace->status(0, 0)['email'] ?? '') !== self::MAILBOX) throw new RuntimeException();
        $api = $workspace->gmail(0, 0);
        if (($api('GET', 'profile?fields=emailAddress')['emailAddress'] ?? '') !== self::MAILBOX) throw new RuntimeException();
        return $api;
    }

    private static function token(array $part, int $depth = 0): ?string
    {
        if ($depth > 5 || isset($part['body']['attachmentId'])) return null;
        if (in_array($part['mimeType'] ?? '', ['text/plain','text/html'], true)) {
            $data = base64_decode(strtr($part['body']['data'] ?? '', '-_', '+/'), true);
            if (!is_string($data) || strlen($data) > 262144) return null;
            $text = preg_replace('~\s+~u', ' ', html_entity_decode(preg_replace('~<[^>]*>~',' ', $data)));
            if (preg_match('~Omnigo Global[^<>]{0,85}954 Token ([a-f0-9-]{36}) Secret ([a-f0-9-]{36}) G~iu', $text, $m)) {
                return base64_encode($m[1].':'.$m[2]);
            }
        }
        foreach ($part['parts'] ?? [] as $child) {
            $result = self::token($child, $depth + 1);
            if ($result !== null) return $result;
        }
        return null;
    }

    public static function client(Closure $api, string $source): Closure
    {
        if (!preg_match('/^[a-f0-9]{16}$/D', $source)) throw new InvalidArgumentException();
        $message = $api('GET', 'messages/'.$source.'?format=full&fields=id,payload');
        if (($message['id'] ?? '') !== $source) throw new UnexpectedValueException();
        $headers = [];
        foreach ($message['payload']['headers'] ?? [] as $h) {
            $name = strtolower($h['name']);
            if (!in_array($name, ['from','to'], true)) continue;
            if (isset($headers[$name])) throw new UnexpectedValueException();
            $value = trim($h['value']);
            $headers[$name] = strtolower(preg_match('/<([^<>]+)>$/D', $value, $m) ? $m[1] : $value);
        }
        if (($headers['from'] ?? '') !== 'noreply@info.idefix.com' || ($headers['to'] ?? '') !== self::MAILBOX) {
            throw new UnexpectedValueException();
        }
        $token = self::token($message['payload']);
        if (!$token) throw new UnexpectedValueException();
        return static function(string $path) use ($token): array {
            $ch = curl_init(self::ROOT.$path);
            $body = '';
            try {
                curl_setopt_array($ch, [
                    CURLOPT_HTTPGET=>true, CURLOPT_FOLLOWLOCATION=>false, CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,
                    CURLOPT_SSL_VERIFYHOST=>2, CURLOPT_SSL_VERIFYPEER=>true, CURLOPT_TIMEOUT=>15, CURLOPT_CONNECTTIMEOUT=>5,
                    CURLOPT_HTTPHEADER=>['Accept: application/json','Content-Type: application/json',
                        'User-Agent: omnigo_dev/1.0','X-API-KEY: '.$token],
                    CURLOPT_WRITEFUNCTION=>static function($ch, string $chunk) use (&$body): int {
                        if (strlen($body)+strlen($chunk) > 2097152) return 0;
                        $body .= $chunk;
                        return strlen($chunk);
                    },
                ]);
                if (curl_exec($ch) === false || curl_getinfo($ch, CURLINFO_HTTP_CODE) !== 200) {
                    throw new RuntimeException('Stage GET failed', curl_getinfo($ch, CURLINFO_HTTP_CODE));
                }
                return json_decode($body, true, 32, JSON_THROW_ON_ERROR);
            } finally { curl_close($ch); }
        };
    }

    private static function product(array $list, string $field): ?array
    {
        if (!array_is_list($list) || count($list)>1) throw new UnexpectedValueException();
        if (!$list) return null;
        $row = $list[0];
        if (($row['barcode'] ?? '') !== self::BARCODE || ($row[$field] ?? '') !== self::SKU
            || (string)($row['vendorId'] ?? '954') !== '954') throw new UnexpectedValueException();
        return $row;
    }

    public static function read(Closure $get): array
    {
        $pool = $get('pool/954/list'.self::QUERY);
        $row = self::product($pool['products'] ?? null, 'vendorStockCode');
        $code = $row === null ? 'absent' : strtolower($row['status'] ?? '');
        if (!preg_match('/^[a-z_]{1,42}$/D', $code)) throw new UnexpectedValueException();
        $stock = $get('catalog/954/inventory/list'.self::QUERY);
        $inventory = self::product($stock['items'] ?? null, 'stockCode') !== null;
        if (($stock['totalCount'] ?? -1) !== (int)$inventory) throw new UnexpectedValueException();
        if (!$row && !$inventory) throw new UnexpectedValueException();
        $batch = 'unavailable';
        try {
            $receipt = $get('pool/954/batch-result/'.self::RECEIPT);
            $item = self::product($receipt['products'] ?? null, 'vendorStockCode');
            if ($item && ($receipt['batchRequestId'] ?? '') === self::RECEIPT) {
                $batch = !empty($item['failureReasons']) ? 'error' :
                    (strtolower($receipt['status'] ?? '') === 'completed' ? 'completed' : 'pending');
            }
        } catch (Throwable) {
            // Batch history can expire independently of the two current product records.
        }
        return compact('code','inventory','batch');
    }

    public static function initial(): array
    {
        return ['observed'=>['code'=>'not_matched','inventory'=>false,'batch'=>'completed'],
            'failures'=>0,'checked'=>0,'done'=>false,'sequence'=>0,'notice'=>null];
    }

    public static function advance(array $state, ?array $current, int $time): array
    {
        if ($state['done'] || $state['notice'] !== null) return $state;
        $state['checked'] = $time;
        $notes = [];
        if ($current === null) {
            if (++$state['failures'] === 2) $notes[] = 'Ürün iki kontrolde doğrulanamadı. Bu bir ret kararı değildir.';
        } else {
            if ($state['failures'] >= 2) $notes[] = 'Ürün bilgisi tekrar okunabiliyor.';
            $state['failures'] = 0;
            $last = $state['observed'];
            $code = $current['code'];
            $inventory = $current['inventory'];
            $state['observed'] = $current;
            $state['done'] = isset(self::DECISIONS[$code]) && ($code !== 'ready_for_sale' || $inventory);
            if ($last['code'] !== $code || $inventory !== $last['inventory'] || $notes) {
                $notes[] = self::DECISIONS[$code] ?? match ($code) {
                    'not_matched' => 'Ürün henüz eşleşmedi. İdefix incelemesi bekleniyor.',
                    'waiting_vendor_approve' => 'Eşleşme için satıcı onayı bekleniyor.',
                    'missing_info' => 'İdefix ürün bilgilerinde düzeltme bekliyor.',
                    'absent' => 'Ürün havuzda görünmüyor. Onay kararı doğrulanamadı.',
                    default => 'İnceleme durumu değişti. Kod '.$code.'.',
                };
                $notes[] = $inventory ? 'Ürün test envanterinde görünüyor.' : 'Ürün test envanterinde henüz görünmüyor.';
            }
            if ($current['batch'] === 'error' && $last['batch'] !== 'error') {
                $notes[] = 'Gönderim kaydında hata var.';
            }
            if ($current['batch'] === 'completed' && $last['batch'] === 'error') {
                $notes[] = 'Gönderim hatası artık görünmüyor.';
            }
        }
        if ($notes) {
            $state['sequence']++;
            $state['notice'] = implode(' ', $notes);
        }
        return $state;
    }

    /** Append a private status record to this mailbox only. Never deliver external mail. */
    public static function deliver(Closure $api, array $state): array
    {
        if ($state['notice'] === null) return $state;
        $id = 'og954-review-'.$state['sequence'].'-'.$state['checked'].'@omnigoglobal.com';
        $query = http_build_query(['q'=>'in:anywhere rfc822msgid:'.$id,'fields'=>'messages(id),resultSizeEstimate','maxResults'=>1]);
        $found = $api('GET', 'messages?'.$query);
        if (empty($found['messages'][0]['id'])) {
            if (($found['resultSizeEstimate'] ?? 0) !== 0 || isset($found['nextPageToken'])) throw new UnexpectedValueException();
            $body = "Omnigo Global · İdefix 954 test mağazası\r\n".self::BARCODE.' · '.self::SKU."\r\n".
                $state['notice']."\r\n".($state['done'] ? 'Ürün takibi tamamlandı.' : 'Ürün takibi sürüyor.').
                "\r\nKontrol zamanı ".gmdate('d.m.Y H:i', $state['checked']+10800).' TSİ';
            $raw = implode("\r\n", [
                'From: Omnigo Takip <'.self::MAILBOX.'>', 'To: '.self::MAILBOX, 'Message-ID: <'.$id.'>',
                'Subject: Omnigo Idefix 954 | OG954-QA-270101 | #'.$state['sequence'],
                'Date: '.gmdate('r', $state['checked']), 'MIME-Version: 1.0', 'Content-Type: text/plain; charset=UTF-8',
                'Content-Transfer-Encoding: base64', '', chunk_split(base64_encode($body)),
            ]);
            $result = $api('POST', 'messages?internalDateSource=receivedTime', [
                'labelIds'=>['INBOX','UNREAD'], 'raw'=>GmailWorkspace::encode($raw),
            ]);
            if (!preg_match('/^[a-f0-9]+$/D', $result['id'] ?? '')) throw new UnexpectedValueException();
        }
        $state['notice'] = null;
        return $state;
    }

    private static function persist(string $path, array $state): void
    {
        $json = json_encode($state, JSON_THROW_ON_ERROR);
        $tmp = $path.'.tmp';
        if (is_link($tmp) || file_put_contents($tmp, $json, LOCK_EX) !== strlen($json) || !rename($tmp, $path)) {
            throw new RuntimeException();
        }
    }

    public static function run(string $root, string $source): void
    {
        $path = $root.'/storage/idefix-stage-review.json';
        $lock = fopen($root.'/storage/idefix-stage-review.lock', 'c');
        if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) throw new RuntimeException();
        try {
            $state = is_file($path) ? json_decode(file_get_contents($path), true, 8, JSON_THROW_ON_ERROR) : self::initial();
            if ($state['notice'] !== null) {
                $state = self::deliver(self::mailbox($root), $state);
                self::persist($path, $state);
            }
            if ($state['done'] || $state['checked'] > time()-3500) return;
            $api = null;
            try {
                $api = self::mailbox($root);
                $data = self::read(self::client($api, $source));
            } catch (Throwable) {
                $data = null;
            }
            $state = self::advance($state, $data, time());
            self::persist($path, $state);
            if ($state['notice'] !== null && $api) self::persist($path, self::deliver($api, $state));
        } finally { fclose($lock); }
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') !== __FILE__) return;
umask(0077);
ini_set('display_errors', '0');
ini_set('zend.exception_ignore_args', '1');
try {
    $root = dirname(__DIR__);
    require $root.'/bootstrap.php';
    IdefixStageReview::run($root, $argv[1] ?? '');
} catch (Throwable) {
    error_log('Idefix stage review failed');
    exit(1);
}

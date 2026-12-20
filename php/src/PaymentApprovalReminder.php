<?php
declare(strict_types=1);
namespace Omnigo;

/** Reminds each enabled audience once per store, marketplace and expected payment day. */
final class PaymentApprovalReminder
{
    public const OPERATION = 'approval_overdue';

    public function __construct(private Database $db) {}

    public static function message(string $channel): string
    {
        $source = match(mb_strtolower($channel)) {
            'shopify' => 'Pazaryerinden',
            'hepsiburada','pazarama','trendyol','amazon','amazon türkiye','teknosa' => $channel.'’dan',
            'n11','ptt avm','mediamarkt','çiçeksepeti' => $channel.'’den',
            'idefix','i̇defix' => 'İdefix’ten',
            'koçtaş' => $channel.'’tan',
            default => $channel !== '' ? $channel.' için' : 'Pazaryerinden',
        };
        return $source.' beklediğiniz ödeme hâlâ yatmadı mı?';
    }

    public function run(?\DateTimeImmutable $now = null): int
    {
        $local = ($now ?? new \DateTimeImmutable())->setTimezone(new \DateTimeZone('Europe/Istanbul'));
        if ((int)$local->format('G') < 16) return 0;
        $day = $local->format('Y-m-d');
        $created = $local->setTimezone(new \DateTimeZone('UTC'))->format(DATE_ATOM);
        $expectedDate = $this->db->mysql() ? "JSON_UNQUOTE(JSON_EXTRACT(payload,'$.expectedDate'))" : "JSON_EXTRACT(payload,'$.expectedDate')";
        $reviewAvailable = UpcomingPayoutReviewStore::available($this->db);
        $source = "SELECT company_id FROM records WHERE kind='payments' AND $expectedDate=?";
        $parameters = [$day];
        if ($reviewAvailable) {
            $source .= ' UNION SELECT company_id FROM upcoming_payout_reviews WHERE payment_date=? AND settled=0';
            $parameters[] = $day;
        }
        $sent = 0;
        foreach ($this->db->all("SELECT DISTINCT company_id FROM ($source) due_companies", $parameters) as $row) {
            $company = (int)$row['company_id'];
            try {
                $sent += $this->publish($company,$day,$created,$expectedDate,$reviewAvailable);
            } catch (\Throwable $error) {
                error_log('Omnigo hakediş hatırlatması mağaza '.$company.': '.get_class($error));
            }
        }
        return $sent;
    }

    private static function eligible(array $payment): bool
    {
        $channel = (string)($payment['channel'] ?? '');
        return $channel !== '' && MarketplaceVisibility::visible($channel)
            && empty($payment['archivedAt']) && empty($payment['integration'])
            && empty($payment['paymentStateUnknown']) && empty($payment['excludedFromTotals']);
    }

    private function publish(int $company,string $day,string $created,string $expectedDate,bool $reviewAvailable): int
    {
        return TransactionRetry::run($this->db,function()use($company,$day,$created,$expectedDate,$reviewAvailable): int {
            if (!$this->db->one('SELECT id FROM companies WHERE id=?'.$this->db->lock(),[$company])) return 0;
            $rows = $this->db->all("SELECT id,payload FROM records WHERE company_id=? AND kind='payments' AND $expectedDate=? ORDER BY id",
                [$company,$day]);
            $pending = $settled = [];
            foreach ($rows as $row) {
                $payment = json_decode($row['payload'],true,32,JSON_THROW_ON_ERROR);
                if (!self::eligible($payment)) continue;
                $channel = $payment['channel'];
                if (PaymentApproval::isApproved($payment)) {
                    $settled[$channel] = true;
                    continue;
                }
                $amount = ($payment['status'] ?? '') === 'paid'
                    ? ($payment['actualCents'] ?? 0) : ($payment['expectedCents'] ?? 0);
                if (in_array($payment['status'] ?? '', ['pending','sent','paid'],true) && is_int($amount) && $amount > 0) {
                    $pending[$channel] ??= (int)$row['id'];
                }
            }
            if ($reviewAvailable) {
                $review = (new UpcomingPayoutReviewStore($this->db))->report($company,$day,dueOnly:true);
                foreach ($review['items'] as $item) {
                    $channel = $item['channel'];
                    if (isset($settled[$channel]) || !self::eligible($item) || !empty($item['sourceUnavailable'])) continue;
                    if (!array_key_exists($channel,$pending)) $pending[$channel] = null;
                }
            }
            $sent = 0;
            foreach ($pending as $channel => $record) {
                $added = false;
                foreach (['admin','client'] as $audience) {
                    $key = hash('sha256',implode(':',['payment-approval',$day,$channel,$audience]));
                    $payload = ['audience'=>$audience,'events'=>['payment_updated'],'operation'=>self::OPERATION,
                        'view'=>'payments','payoutDate'=>$day,'payoutChannel'=>$channel];
                    if ($record !== null) $payload['targetId'] = $record;
                    $insert = $this->db->mysql() ? 'INSERT IGNORE' : 'INSERT OR IGNORE';
                    $result = $this->db->run("$insert INTO order_notifications(company_id,provider,order_key,event_type,payload,created) VALUES(?,?,?,?,?,?)",
                        [$company,'portal',$key,'operation',json_encode($payload,JSON_THROW_ON_ERROR),$created]);
                    if ($result->rowCount() !== 1) continue;
                    PushRoutes::devices($this->db)->enqueue($this->db->insertId());
                    $added = true;
                }
                $sent += (int)$added;
            }
            return $sent;
        });
    }
}

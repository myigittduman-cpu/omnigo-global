<?php
declare(strict_types=1);
namespace Omnigo;

/** Compare the automatic publication to the read-only calendar, without recording any amounts in monitoring. */
final class PazaramaFirstPayout
{
    public function __construct(private Database $db) {}

    public function inspect(int $company, int $now): array
    {
        $store = new UpcomingPayoutStore($this->db);
        $connection = $store->connection($company, 'pazarama');
        if (!$connection) return ['state'=>'disconnected'];
        $raw = (new FinanceStore($this->db))->state($company, UpcomingPayoutAdapter::stateKey('pazarama'));
        $payload = json_decode($raw['payload'] ?? '{}', true, 64, JSON_THROW_ON_ERROR);
        $published = $payload['published'] ?? [];
        $at = (int)($published['checkedAt'] ?? 0);
        $today = (new \DateTimeImmutable('@'.$now))->setTimezone(new \DateTimeZone('Europe/Istanbul'))->format('Y-m-d');
        $days = array_filter($published['days'] ?? [], static fn($amount,$date) =>
            is_int($amount) && $amount > 0 && $date >= $today, ARRAY_FILTER_USE_BOTH);
        if (!$days || ($published['connection'] ?? null) !== $connection) {
            return ['state'=>empty($payload['scan']['days']) ? 'waiting' : 'scanning'];
        }
        if ($at < $now-3600 || $at > $now+30) return ['state'=>'stale'];
        $rows = array_column($store->rows($company,['Pazarama'],$today,$now),null,'id');
        $calendar = (new PaymentCalendar($this->db))->report(['role'=>'admin'],$company,$today,$today,'Pazarama',true,false);
        $visible = array_column($calendar['upcoming']['periodItems'] ?? [],null,'id');
        foreach ($days as $day=>$amount) {
            $id = 'pazarama:'.$day;
            if (($rows[$id]['observedAt'] ?? null) !== $at) return ['state'=>'review'];
            foreach ([$rows[$id],$visible[$id] ?? []] as $item) {
                if (($item['source'] ?? null) !== 'marketplace' || ($item['channel'] ?? null) !== 'Pazarama'
                    || ($item['date'] ?? null) !== $day || ($item['amountCents'] ?? null) !== $amount) {
                    return ['state'=>'review'];
                }
            }
        }
        return ['state'=>'verified','verifiedAt'=>gmdate('c',$now),'sourceAt'=>gmdate('c',$at),'dates'=>count($days)];
    }
}

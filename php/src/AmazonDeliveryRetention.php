<?php
declare(strict_types=1);
namespace Omnigo;

/** A delivered snapshot proves only a minimum age. Never infer delivery from purchase or dispatch. */
final class AmazonDeliveryRetention
{
    public static function summarize(Database $db, DeliveryCipher $cipher, int $company): array
    {
        if (!AmazonOrderDelivery::enabled($db,$company)) throw new \InvalidArgumentException('Mağaza eşleşmedi.');
        $repo=new DeliveryRepository($db,$cipher);
        $counts=['delivered'=>0,'observedAtLeast30Days'=>0,'ageUnconfirmed'=>0,'contactStillPresentAfter30Days'=>0];
        $cursor=0;
        $cutoff=time()-30*86400;
        do {
            $rows=$db->all('SELECT id,company_id,provider,external_id,payload,version,document_id,updated FROM delivery_orders WHERE company_id=? AND provider=? AND id>? ORDER BY id LIMIT 100',
                [$company,AmazonOrderDelivery::PROVIDER,$cursor]);
            foreach ($rows as $row) {
                $cursor=(int)$row['id'];
                $order=$repo->decode($row);
                if (($order['shippingState']??'')!=='delivered') continue;
                $counts['delivered']++;
                $date=\DateTimeImmutable::createFromFormat(DATE_ATOM,$row['updated']??'');
                if (!$date || $date->format(DATE_ATOM)!==$row['updated'] || $date->getTimestamp()>$cutoff) {
                    $counts['ageUnconfirmed']++;
                    continue;
                }
                $counts['observedAtLeast30Days']++;
                if (!empty($order['details']['recipientName']) || !empty($order['buyerName'])
                    || !empty($order['address']) || !empty($order['phone'])) $counts['contactStillPresentAfter30Days']++;
            }
        } while (count($rows)===100);
        return $counts;
    }
}

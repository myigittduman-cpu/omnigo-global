<?php
declare(strict_types=1);
namespace Omnigo;

/** Caller holds an exclusive lock and must atomically persist each checkpoint or throw. */
final class IdefixStageAcceptance
{
    public static function hasQuantityChange(array $state): bool
    {
        try {
            return StockGatewayReceipt::quantity($state['initialQuantity'] ?? null)
                !== StockGatewayReceipt::quantity($state['quantity'] ?? null);
        } catch (\DomainException) {
            return false;
        }
    }

    public static function run(array $config, array $state, \Closure $persist, ?IdefixStockGateway $gateway = null): array
    {
        if (($config['environment'] ?? null) !== 'stage' || ($config['vendorId'] ?? null) !== '954'
            || (array_key_exists('enabled', $config) && $config['enabled'] !== true)) {
            throw new \DomainException('Yalnızca etkin İdefix 954 test hesabı kullanılabilir.');
        }
        foreach (['apiKey', 'apiSecret'] as $field) {
            if (!is_string($config[$field] ?? null) || trim($config[$field]) === '' || preg_match('/[\r\n]/', $config[$field])) {
                throw new \DomainException('İdefix test hesabının bağlantı bilgileri eksik.');
            }
        }
        $config['enabled'] = true;
        $identity = [
            'environment'=>'stage', 'vendorId'=>'954',
            'sku'=>StockGatewayReceipt::code($config['sku'] ?? null),
            'barcode'=>StockGatewayReceipt::code($config['barcode'] ?? null),
            'quantity'=>StockGatewayReceipt::quantity($config['quantity'] ?? null),
            'clientFingerprint'=>hash('sha256', $config['apiKey']),
        ];
        $save = static function(array $next) use ($persist): array {
            if ($persist($next) === false) throw new \RuntimeException('İdefix test ilerlemesi kaydedilemedi.');
            return $next;
        };
        $gateway ??= new IdefixStockGateway();
        $deadline = time() + 45;
        $read = static fn() => $gateway->read($config, $identity['sku'], $deadline, $identity['barcode']);
        if ($state === []) {
            $listing = $read();
            if ($listing['quantity'] === $identity['quantity']) {
                throw new \DomainException('İdefix testi için mevcut stoktan farklı bir hedef adet seçin.');
            }
            // No resubmission on crash, timeout, invalid receipt, or failure to persist the receipt.
            $state = $save($identity + [
                'state'=>'submitting', 'startedAt'=>time(),
                'salePriceCents'=>$listing['salePriceCents'], 'initialQuantity'=>$listing['quantity'],
            ]);
            $state['receipt'] = $gateway->submit($config, $listing, $identity['quantity'], $deadline);
            $state['state'] = 'polling';
            $save($state);
        }
        foreach ($identity as $key=>$value) {
            if (($state[$key] ?? null) !== $value) throw new \DomainException('İdefix test hedefi değişti.');
        }
        if (!self::hasQuantityChange($state)
            || !in_array($state['state'] ?? null, ['submitting','polling','readback','failed','verified'], true)
            || !is_int($state['salePriceCents'] ?? null) || $state['salePriceCents'] <= 0
            || !is_int($state['startedAt'] ?? null) || $state['startedAt'] <= 0 || $state['startedAt'] > time()) {
            throw new \DomainException('İdefix test kaydı geçersiz.');
        }
        if (in_array($state['state'], ['submitting','failed'], true)) return $state;
        [$id, $quantity, $tag] = StockGatewayReceipt::split($state['receipt'] ?? '');
        if ($quantity !== $identity['quantity'] || !hash_equals(StockGatewayReceipt::tag('954', $identity['barcode']), $tag)) {
            throw new \DomainException('İdefix test işlem kimliği uyuşmuyor.');
        }
        if ($state['state'] === 'polling') {
            $status = $gateway->status($config, $state['receipt'], $deadline);
            if ($status === 'failed') return $save(array_replace($state, ['state'=>'failed','reason'=>'rejected']));
            if ($status !== 'done') return $state;
            $state['state'] = 'readback';
            $state['completedAt'] = time();
            $save($state);
        }
        if ($state['state'] === 'verified') return $state;
        $actual = $read();
        if ($actual['salePriceCents'] !== $state['salePriceCents']) {
            return $save(array_replace($state, ['state'=>'failed','reason'=>'price_changed']));
        }
        if ($actual['quantity'] !== $quantity) return $state;
        $state['state'] = 'verified';
        $state['verifiedAt'] = time();
        return $save($state);
    }
}

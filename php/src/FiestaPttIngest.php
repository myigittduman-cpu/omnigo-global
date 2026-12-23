<?php
declare(strict_types=1);
namespace Omnigo;

/** Restricted to one provider and one unambiguously identified company. */
final class FiestaPttIngest
{
    private const IDENTITY = 'Fiesta Ankastre';
    private UpcomingPayoutSource $source;

    public function __construct(private Database $db, IntegrationVault $vault)
    {
        $this->source = new UpcomingPayoutSource($db, $vault);
    }

    private function company(): int
    {
        $company = (new UpcomingPayoutStore($this->db))->fiesta();
        if ($company === null || !PazaramaCommissionStore::available($this->db)) {
            Http::fail(503, 'Hakediş aktarımı kullanılamıyor.');
        }
        return $company;
    }

    /** @return array{identity:string, connection:string} */
    public function config(): array
    {
        $settings = $this->source->configured($this->company())['pttavm'] ?? null;
        if (($settings['identity'] ?? null) !== self::IDENTITY || empty($settings['connection'])) {
            Http::fail(403, 'Mağaza bağlantısı doğrulanamadı.');
        }
        return ['identity'=>self::IDENTITY, 'connection'=>$settings['connection']];
    }

    /** @return array{accepted:bool, count:int} */
    public function receive(array $data): array
    {
        if (count($data) !== 6 || ($data['store'] ?? null) !== 'fiesta'
            || ($data['provider'] ?? null) !== 'pttavm' || ($data['identity'] ?? null) !== self::IDENTITY
            || !is_string($data['connection'] ?? null) || strlen($data['connection']) > 50
            || !is_int($data['observedAt'] ?? null) || !is_array($data['rows'] ?? null)
            || count($data['rows']) > 120) Http::fail(400, 'Hakediş bildirimi geçersiz.');
        foreach ($data['rows'] as $row) {
            if (!$row instanceof \stdClass || count((array)$row) !== 2
                || !is_string($row->date ?? null) || !is_int($row->amountCents ?? null)) {
                Http::fail(400, 'Hakediş satırı geçersiz.');
            }
        }
        return $this->source->receive($this->company(), 'pttavm', self::IDENTITY,
            $data['connection'], $data['rows'], $data['observedAt']);
    }
}

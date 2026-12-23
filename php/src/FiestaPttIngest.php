<?php
declare(strict_types=1);
namespace Omnigo;

/** Each worker is restricted to one provider and one server-selected store. */
final class FiestaPttIngest
{
    private const STORES = [
        'fiesta'=>['name'=>'FIESTA ANKASTRE','identity'=>'Fiesta Ankastre'],
        'terzioglu'=>['name'=>'TERZİOĞLU SHOP','identity'=>'Terzioğlu Shop'],
        'vizyona'=>['name'=>'VİZYONA','identity'=>'Vizyona'],
    ];
    private UpcomingPayoutSource $source;
    private readonly string $store;

    public static function supports(string $store): bool
    {
        return isset(self::STORES[$store]);
    }

    /** @param array{store:string,companyId:int,connection:string}|null $scope Null is for the existing Fiesta CLI only. */
    public function __construct(private Database $db, IntegrationVault $vault, private readonly ?array $scope = null)
    {
        if ($scope !== null && (!is_string($scope['store'] ?? null) || !self::supports($scope['store'])
            || !is_int($scope['companyId'] ?? null) || $scope['companyId'] < 1
            || !is_string($scope['connection'] ?? null) || $scope['connection'] === '')) {
            Http::fail(403, 'Mağaza kapsamı doğrulanamadı.');
        }
        $this->store = $scope['store'] ?? 'fiesta';
        $this->source = new UpcomingPayoutSource($db, $vault);
    }

    private function company(): int
    {
        $name = self::STORES[$this->store]['name'];
        $matches = $this->db->all('SELECT id,name FROM companies WHERE name=? LIMIT 2', [$name]);
        if (count($matches) !== 1 || $matches[0]['name'] !== $name
            || !PazaramaCommissionStore::available($this->db)) {
            Http::fail(503, 'Hakediş aktarımı kullanılamıyor.');
        }
        $company = (int)$matches[0]['id'];
        if ($this->scope !== null && $company !== $this->scope['companyId']) {
            Http::fail(403, 'Mağaza kapsamı doğrulanamadı.');
        }
        $channels = (new Repository($this->db))->records($company,'channels',['role'=>'system']);
        $ptt = array_values(array_filter($channels, static fn(array $row): bool => ($row['name'] ?? null) === 'PTT AVM'));
        $links = $this->db->all("SELECT id,version FROM records WHERE company_id=? AND kind='integration_pttavm' LIMIT 2", [$company]);
        if (count($ptt) !== 1 || ($ptt[0]['status'] ?? null) !== 'active' || !CustomerMarketplaces::shown($ptt[0])
            || ($ptt[0]['selected'] ?? true) !== true || count($links) !== 1
            || ($this->scope !== null && $this->scope['connection'] !== $links[0]['id'].':'.$links[0]['version'])) {
            Http::fail(403, 'Mağaza bağlantısı doğrulanamadı.');
        }
        return $company;
    }

    /** @return array{identity:string, connection:string} */
    public function config(): array
    {
        $settings = $this->source->configured($this->company())['pttavm'] ?? null;
        if (($settings['identity'] ?? null) !== self::STORES[$this->store]['identity'] || empty($settings['connection'])
            || ($this->scope !== null && $settings['connection'] !== $this->scope['connection'])) {
            Http::fail(403, 'Mağaza bağlantısı doğrulanamadı.');
        }
        return ['identity'=>$settings['identity'], 'connection'=>$settings['connection']];
    }

    /** @return array{accepted:bool, count:int} */
    public function receive(array $data): array
    {
        $identity = self::STORES[$this->store]['identity'];
        // Only an explicit list from the authenticated double-identity reader may be empty.
        if (count($data) !== 6 || ($data['store'] ?? null) !== $this->store
            || ($data['provider'] ?? null) !== 'pttavm' || ($data['identity'] ?? null) !== $identity
            || !is_string($data['connection'] ?? null) || strlen($data['connection']) > 50
            || ($this->scope !== null && $this->scope['connection'] !== $data['connection'])
            || !is_int($data['observedAt'] ?? null) || !is_array($data['rows'] ?? null)
            || !array_is_list($data['rows']) || count($data['rows']) > 120) Http::fail(400, 'Hakediş bildirimi geçersiz.');
        foreach ($data['rows'] as $row) {
            if (!$row instanceof \stdClass || count((array)$row) !== 2
                || !is_string($row->date ?? null) || !is_int($row->amountCents ?? null)) {
                Http::fail(400, 'Hakediş satırı geçersiz.');
            }
        }
        return $this->source->receive($this->company(), 'pttavm', $identity,
            $data['connection'], $data['rows'], $data['observedAt']);
    }
}

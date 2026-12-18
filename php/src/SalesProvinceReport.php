<?php
declare(strict_types=1);

namespace Omnigo;

/** Aggregate the sales already eligible for reporting, using verified delivery provinces. */
final class SalesProvinceReport
{
    private const UNKNOWN = 'unknown';
    private array $destinations = [];
    private array $totals = [];
    private array $cities = [];

    public function __construct(private Database $db, private int $company) {}

    public function report(array $user, string $from, string $to, string $channel, bool $overview = false): array
    {
        $clock = new \DateTimeImmutable('now', new \DateTimeZone('Europe/Istanbul'));
        $today = $clock->format('Y-m-d');
        if ($from > $to || $to > $today) Http::fail(400,'Geçerli bir satış dönemi seçin.');
        $history = $from === ReportPeriod::HISTORY_START && $to === $today;
        ReportPeriod::range($from,$to,$history);
        $page = 'analytics';
        if ($user['role'] === 'client') {
            $permissions = new CustomerPermissions($this->db,$this->company);
            if ($overview) {
                $permissions->require($user,'overview','view');
                if ($permissions->allows($user,'overviewSales')) $page = 'overviewSales';
            }
            $permissions->require($user,$page,'view');
        }

        return $this->db->transaction(function () use ($user,$from,$to,$channel,$clock,$history,$page): array {
            $repo = new Repository($this->db);
            $sources = CustomerMarketplaces::reportingChannels($this->db,$this->company,$repo->records($this->company,'channels',$user));
            $channels = array_values(array_filter($sources,static fn (array $row): bool =>
                MarketplaceVisibility::visible($row['name']) && ($channel === 'all' || $channel === $row['name'])
                && ($user['role'] === 'admin' || $row['status'] === 'active' || !empty($row['historical']))));
            if ($channel !== 'all' && !$channels) Http::fail(404,'Pazaryeri bulunamadı.');
            $this->cities = [];
            $this->destinations = [];
            $this->totals = [...TurnoverAmounts::ZERO,'orders'=>0,'salesOrders'=>0,'units'=>0];
            $partial = [];
            $missing = [];
            $analytics = new SalesAnalytics($this->db,archive:new HistoricalSalesArchive($this->db));
            foreach ($channels as $market) {
                $name = $market['name'];
                if (isset(MarketplaceSalesSummary::PROVIDERS[$name])) $this->loadDestinations($name);
                $result = $analytics->report($user,$this->company,$name,$from,$to,0,1,$clock,$history,$this);
                if (!$result['available']) $missing[] = $name;
                elseif ($result['partialHistory'] || (new \DateTimeImmutable($result['asOf']))->setTimezone($clock->getTimezone())->format('Y-m-d') < $to) $partial[] = $name;
                $this->destinations = [];
            }
            $unknown = $this->cities[self::UNKNOWN] ?? null;
            unset($this->cities[self::UNKNOWN]);
            ksort($this->cities);
            return CustomerSensitiveVisibility::financial($this->db,$user,$this->company,[
                'from'=>$from,'to'=>$to,'channel'=>$channel,'cities'=>$this->cities,'unlocated'=>$unknown,
                'totals'=>$this->totals,'unavailableChannels'=>$missing,'partialChannels'=>$partial,
            ],salesAmounts:true,page:$page);
        });
    }

    private function loadDestinations(string $channel): void
    {
        if (!IntegrationImportSchema::tableAvailable($this->db,'delivery_orders','city')) return;
        $rows = $this->db->run('SELECT external_id,city FROM delivery_orders WHERE company_id=? AND provider=?',[$this->company,$channel]);
        while ($row = $rows->fetch()) {
            $id = (string)$row['external_id'];
            $city = $row['city'];
            if ($channel === 'n11') $id = explode(':',$id,2)[0];
            if ($id === '' || !in_array($city,TurkeyCities::ALL,true)) continue;
            if (!array_key_exists($id,$this->destinations)) $this->destinations[$id] = $city;
            elseif ($this->destinations[$id] !== $city) $this->destinations[$id] = null;
        }
    }

    public function add(string $channel,string $provider,array $source,array $order,bool $customerView): void
    {
        $ref = (string)($source['externalId'] ?? '');
        $city = $this->destinations[$ref] ?? self::UNKNOWN;
        if ($city === self::UNKNOWN && !array_key_exists($ref,$this->destinations)) {
            $sourceCity = DeliveryMapper::city($source['shippingProvince'] ?? $source['province'] ?? $source['city'] ?? '');
            if (in_array($sourceCity,TurkeyCities::ALL,true)) $city = $sourceCity;
        }
        $zero = [...TurnoverAmounts::ZERO,'orders'=>0,'salesOrders'=>0,'units'=>0];
        $this->cities[$city] ??= $zero+['channels'=>[]];
        $this->cities[$city]['channels'][$channel] ??= $zero;
        $amount = TurnoverAmounts::order($provider,$source);
        $orders = (int)$order['orders'];
        $active = TurnoverAmounts::activeOrders($source);
        $units = $customerView ? SalesUnitTotals::activeOrder($source) : SalesUnitTotals::quantity($source,'quantity');
        $totals = [&$this->totals,&$this->cities[$city],&$this->cities[$city]['channels'][$channel]];
        foreach ($totals as &$total) {
            TurnoverAmounts::add($total,$amount);
            $total['orders'] += $orders;
            $total['salesOrders'] += $active;
            $total['units'] = SalesUnitTotals::add($total['units'],$units);
        }
        unset($total);
    }
}

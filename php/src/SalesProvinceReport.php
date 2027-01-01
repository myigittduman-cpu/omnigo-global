<?php
declare(strict_types=1);

namespace Omnigo;

/** Aggregate the sales already eligible for reporting, using verified delivery provinces. */
final class SalesProvinceReport
{
    private const UNKNOWN = 'unknown';
    public const HISTORY_START = '0001-01-01';
    private ?string $earliestOrderDate = null;
    private array $destinations = [];
    private ?array $shipmentDestinations = null;
    private string $firstMonth;
    private string $lastMonth;
    private array $totals = [];
    private array $cities = [];

    public function __construct(private Database $db, private int $company, private ?DeliveryCipher $cipher = null) {}

    public function report(array $user, string $from, string $to, string $channel, bool $allHistory = false): array
    {
        $clock = new \DateTimeImmutable('now', new \DateTimeZone('Europe/Istanbul'));
        $today = $clock->format('Y-m-d');
        if ($from > $to || $to > $today) Http::fail(400,'Geçerli bir satış dönemi seçin.');
        if($allHistory)$from=self::HISTORY_START;
        $history=$allHistory||ReportPeriod::isHistory($from,$to,$this->db,$this->company,$user,$channel);
        if(!$allHistory)ReportPeriod::range($from,$to,$history);
        if ($user['role'] === 'client') (new CustomerPermissions($this->db,$this->company))->require($user,'analytics');

        return $this->db->transaction(function () use ($user,$from,$to,$channel,$clock,$history,$allHistory): array {
            $sources = CustomerMarketplaces::pageChannels($this->db,$this->company,$user,$channel);
            $channels = array_values(array_filter($sources,static fn (array $row): bool =>
                MarketplaceVisibility::visible($row['name']) && ($channel === 'all' || $channel === $row['name'])
                && ($user['role'] === 'admin' || $row['status'] === 'active' || !empty($row['historical']))));
            if ($channel !== 'all' && !$channels) Http::fail(404,'Pazaryeri bulunamadı.');
            if($channel==='all'&&$user['role']==='admin'&&!in_array(ClosingSales::WEB,array_column($channels,'name'),true)){
                $start=new \DateTimeImmutable($from,$clock->getTimezone());
                $end=min($clock,new \DateTimeImmutable($to.' 23:59:59.999999',$clock->getTimezone()));
                if(ClosingSales::open($this->db,$this->company,$start,$end,false)?->webEntry()!==null){
                    $channels[]=['name'=>ClosingSales::WEB];
                }
            }
            $this->cities = [];
            $this->earliestOrderDate = null;
            $this->firstMonth=substr($from,0,7);
            $this->lastMonth=substr($to,0,7);
            $this->destinations = [];
            $this->totals = [...TurnoverAmounts::ZERO,'orders'=>0,'salesOrders'=>0,'units'=>0];
            $partial = [];
            $missing = [];
            $analytics = new SalesAnalytics($this->db,archive:new HistoricalSalesArchive($this->db));
            foreach ($channels as $market) {
                $name = $market['name'];
                $this->shipmentDestinations=null;
                $this->loadDestinations($name);
                $result = $analytics->report($user,$this->company,$name,$from,$to,0,1,$clock,$history,$this);
                if (!$result['available']) $missing[] = $name;
                elseif ($result['partialHistory'] || (new \DateTimeImmutable($result['asOf']))->setTimezone($clock->getTimezone())->format('Y-m-d') < $to) $partial[] = $name;
                $this->destinations = [];
            }
            $unknown = $this->cities[self::UNKNOWN] ?? null;
            unset($this->cities[self::UNKNOWN]);
            ksort($this->cities);
            return CustomerSensitiveVisibility::financial($this->db,$user,$this->company,[
                'from'=>$allHistory?($this->earliestOrderDate??substr($to,0,7).'-01'):$from,
                'to'=>$to,'channel'=>$channel,'cities'=>$this->cities,'unlocated'=>$unknown,
                'totals'=>$this->totals,'unavailableChannels'=>$missing,'partialChannels'=>$partial,
            ],salesAmounts:true,page:'analytics');
        });
    }

    private function loadDestinations(string $channel): void
    {
        if (!IntegrationImportSchema::tableAvailable($this->db,'delivery_orders','city')) return;
        $rows = $this->db->run("SELECT external_id,city,CASE WHEN city IN ('','Diğer / Kontrol') THEN payload END AS payload
            FROM delivery_orders WHERE company_id=? AND provider=?",[$this->company,$channel]);
        $cipher = null;
        while ($row = $rows->fetch()) {
            $id = (string)$row['external_id'];
            if ($id === '') continue;
            $city = DeliveryMapper::city($row['city']);
            if ($city === 'Diğer / Kontrol' && is_string($row['payload'])) {
                try {
                    $cipher ??= $this->cipher??new DeliveryCipher(dirname(__DIR__).'/storage/backup.key');
                    $delivery = $cipher->open($this->company,'order:'.$channel.':'.$id,$row['payload']);
                    $city = DeliveryMapper::city($delivery['city'] ?? null);
                } catch (\JsonException|\RuntimeException|\TypeError) {
                    continue;
                }
            }
            if (!in_array($city,TurkeyCities::ALL,true)) continue;
            $refs=[$id];
            // Match the same package identity rules as the order details view.
            if(in_array($channel,['Hepsiburada','n11','idefix'],true)&&str_contains($id,':'))$refs[]=explode(':',$id,2)[0];
            foreach($refs as $reference){
                if (!array_key_exists($reference,$this->destinations)) $this->destinations[$reference] = $city;
                elseif ($this->destinations[$reference] !== $city) $this->destinations[$reference] = null;
            }
        }
    }

    private static function shippingProvince(array $source): string
    {
        $provinces = [$source['shippingProvince']??null,$source['deliveryProvince']??null,$source['shippingCity']??null];
        foreach (['shippingAddress','shipmentAddress','deliveryAddress','shipping_address'] as $field) {
            $address = $source[$field]??null;
            if (!is_array($address)) continue;
            array_push($provinces,$address['province']??null,$address['stateOrRegion']??$address['state']??null,
                $address['cityName']??$address['city']??null);
        }
        foreach ($provinces as $value) {
            $city = DeliveryMapper::city($value);
            if (in_array($city,TurkeyCities::ALL,true)) return $city;
        }
        return self::UNKNOWN;
    }

    /** A marketplace-linked shipment may outlive the original delivery record. */
    private function loadShipmentDestinations(string $channel): array
    {
        if(!IntegrationImportSchema::tableAvailable($this->db,'shipment_entries','source_key'))return [];
        $cipher=$this->cipher??new DeliveryCipher(dirname(__DIR__).'/storage/backup.key');
        $rows=$this->db->run('SELECT id,city,payload FROM shipment_entries
            WHERE company_id=? AND provider=? AND month BETWEEN ? AND ? AND source_key IS NOT NULL AND removed_at IS NULL',
            [$this->company,$channel,$this->firstMonth,$this->lastMonth]);
        $destinations=[];$unreadable=false;
        while($row=$rows->fetch()){
            if(!in_array($row['city'],TurkeyCities::ALL,true))continue;
            try{$payload=$cipher->open($this->company,'shipment:'.$row['id'],$row['payload']);}
            catch(\JsonException|\RuntimeException|\TypeError){$unreadable=true;continue;}
            foreach(['orderNumber','sourceDeliveryId'] as $field){
                $reference=$payload[$field]??null;
                if((!is_string($reference)&&!is_int($reference))||(string)$reference==='')continue;
                if(!array_key_exists($reference,$destinations))$destinations[$reference]=$row['city'];
                elseif($destinations[$reference]!==$row['city'])$destinations[$reference]=null;
            }
        }
        if($unreadable)error_log('Satış haritası için bazı eski sevkiyat kayıtları okunamadı.');
        return $destinations;
    }

    public function add(string $channel,string $provider,array $source,array $order,bool $customerView): void
    {
        $day=SalesCalendar::day($order['createdAt']);
        if($this->earliestOrderDate===null||$day<$this->earliestOrderDate)$this->earliestOrderDate=$day;
        $ref = (string)($source['externalId'] ?? '');
        $unknownProvince=($source['_unknownProvince']??false)===true;
        $city = $unknownProvince?self::UNKNOWN:($this->destinations[$ref] ?? self::UNKNOWN);
        if (!$unknownProvince && $city === self::UNKNOWN && !array_key_exists($ref,$this->destinations)) {
            $city = self::shippingProvince($source);
            if($city===self::UNKNOWN){
                $this->shipmentDestinations??=$this->loadShipmentDestinations($channel);
                $city=$this->shipmentDestinations[$ref]??self::UNKNOWN;
            }
        }
        $zero = [...TurnoverAmounts::ZERO,'orders'=>0,'salesOrders'=>0,'units'=>0];
        $this->cities[$city] ??= $zero+['channels'=>[]];
        $this->cities[$city]['channels'][$channel] ??= $zero;
        $amount = TurnoverAmounts::order($provider,$source);
        $orders = (int)$order['orders'];
        $active = TurnoverAmounts::activeOrders($source);
        if(($source['_closedSale']??false)===true){
            // The map presents a single revenue measure per destination, including the unlocated bucket.
            $sales=$amount['salesTurnoverCents'];
            $returned=$source['returnCents']??null;
            $amount['turnoverCents']=$amount['salesTurnoverCents']=is_int($sales)&&is_int($returned)
                &&$returned>=0&&$returned<=$sales?$sales-$returned:null;
            $active=$customerView?$orders:($returned>0?0:$active);
        }
        $units = $customerView?SalesUnitTotals::activeOrder($source) : SalesUnitTotals::quantity($source,'quantity');
        if($customerView&&!empty($source['_closedSale']))$units=SalesUnitTotals::quantity($source,'netQuantity');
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

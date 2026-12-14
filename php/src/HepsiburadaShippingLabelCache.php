<?php
declare(strict_types=1);
namespace Omnigo;

/** Keeps package feed evidence until the existing order queue consumes it. */
final class HepsiburadaShippingLabelCache
{
    private array $entries = [];
    private array $carriers = [];
    private bool $changed = false;

    public function __construct(
        private int $company,
        private string $merchant,
        private ?DeliveryCipher $cipher = null,
        array $saved = [],
    ) {
        if ($cipher && ($saved['merchant'] ?? '') === $merchant && isset($saved['envelope'])) {
            $assets = $cipher->open($company, 'hb-shipping-labels:'.$merchant, $saved['envelope']);
            $this->entries = $assets['barcodes'] ?? $assets;
            $this->carriers = $assets['carriers'] ?? [];
        }
    }

    public function rememberFeed(array $items, bool $fullPackage=true): void
    {
        $observed = [];
        $carriers = [];
        foreach ($items as $item) {
            $hasBarcode=$fullPackage||array_key_exists('barcode',$item)||array_key_exists('Barcode',$item);
            $carrier=DeliveryShippingLabels::carrier($item['cargoCompany']??$item['CargoCompany']??'');
            if(!$hasBarcode&&$carrier==='')continue;
            $package = (string)($item['packageNumber'] ?? $item['PackageNumber'] ?? '');
            if (!preg_match('/^[0-9]{1,30}$/D', $package)) continue;
            $orders = HepsiburadaOrderDiscovery::numbers([$item], $this->merchant);
            $code = DeliveryShippingLabels::code($item['barcode'] ?? $item['Barcode'] ?? null);
            foreach ($orders as $order) {
                $key = $order.':'.$package;
                if($carrier!=='')$carriers[$key][$carrier]=true;
                if(!$hasBarcode)continue;
                if (array_key_exists($key,$observed) && $observed[$key] !== $code) {
                    $observed[$key] = null;
                } else {
                    $observed[$key] = $code;
                }
            }
        }
        foreach ($observed as $key=>$code) {
            [$order,$package] = explode(':',$key,2);
            $this->put($order,$package,$code);
        }
        foreach($carriers as $key=>$names){
            [$order,$package]=explode(':',$key,2);
            $this->putCarrier($order,$package,count($names)===1?array_key_first($names):null);
        }
    }

    public function put(string $order, string $package, ?string $value): void
    {
        $key = $order.':'.$package;
        if ($value === null && !isset($this->entries[$key])) return;
        if (isset($this->entries[$key]) && $this->entries[$key] === $value) return;
        unset($this->entries[$key]);
        if ($value !== null) $this->entries[$key] = $value;
        if (count($this->entries) > 10000) array_shift($this->entries);
        $this->changed = true;
    }

    public function read(string $order, string $package): ?string
    {
        return $this->entries[$order.':'.$package] ?? null;
    }

    public function putCarrier(string $order,string $package,?string $name): void
    {
        $key=$order.':'.$package;
        if(($this->carriers[$key]??null)===$name)return;
        unset($this->carriers[$key]);
        if($name!==null)$this->carriers[$key]=$name;
        if(count($this->carriers)>10000)array_shift($this->carriers);
        $this->changed=true;
    }

    public function readCarrier(string $order,string $package): string
    {
        return $this->carriers[$order.':'.$package]??'';
    }

    public function save(array &$state): void
    {
        if ($this->changed && $this->cipher) {
            $state['packageLabels'] = ['merchant'=>$this->merchant,
                'envelope'=>$this->cipher->seal($this->company, 'hb-shipping-labels:'.$this->merchant, ['barcodes'=>$this->entries,'carriers'=>$this->carriers])];
        }
    }
}

<?php
declare(strict_types=1);
namespace Omnigo;

/** Called inside the catalog writer's tenant-locked transaction. */
final class MarketplaceCatalogChanges
{
    public function __construct(private Database $db) {}

    public static function previous(?array $row): array
    {
        if (!$row) return [];
        $e = json_decode($row['evidence'], true, 64, JSON_THROW_ON_ERROR);
        return [
            ...$e, 'title'=>$e['sourceTitle'] ?? null, 'sku'=>$row['sku'],
            'barcode'=>$e['sourceBarcode'] ?? $e['barcode'] ?? '',
            'quantity'=>$row['source_quantity'] === null ? null : (int)$row['source_quantity'],
        ];
    }

    private static function fields(array $data): array
    {
        $fields = ['title','sku','barcode','quantity','offerPriceCents','saleActive','saleState','brand','model',
            'imageCandidates','imageBrand','invoiceCatalogId','invoiceModel','sourceCatalogId','stockBarcode',
            'stockHasVariants','stockWriteEligible','sourceContent','pttGtin','pttEan'];
        $values = array_intersect_key($data, array_flip($fields));
        foreach (['saleActive','stockHasVariants','stockWriteEligible'] as $key)
            if (isset($values[$key])) $values[$key] = (bool)$values[$key];
        if (isset($values['imageCandidates'])) {
            $values['imageCandidates'] = array_map(static fn(string $url):string => explode('?',explode('#',$url)[0])[0],$values['imageCandidates']);
        }
        if(!empty($values['sourceContent'])){
            $values['sourceContent']=array_keys($values['sourceContent']);
            foreach($values['sourceContent'] as $field)$values['content.'.$field]=hash('sha256',json_encode($data['sourceContent'][$field],JSON_THROW_ON_ERROR));
            unset($values['sourceContent']);
        }
        return $values;
    }

    public function record(int $company,string $provider,array $item,?array $old,?string $reason): void
    {
        $previous = self::fields(self::previous($old));
        $next = self::fields($item);
        $changes = [];
        foreach ($next as $field=>$value) {
            $before = $previous[$field] ?? null;
            if ($before !== $value && !(($before === null || $before === '') && ($value === null || $value === '' || $value === [])))
                $changes[$field] = ['before'=>$before,'after'=>$value];
        }
        $key = hash('sha256',"catalog-review\0".$provider."\0".$item['id']);
        $pending = $this->db->one("SELECT payload FROM inventory_change_events WHERE company_id=? AND event_key=? AND state='catalog_review'",[$company,$key]);
        if (!$reason && !$changes && !$pending) return;
        $entry = ['provider'=>$provider,'listing'=>$item['id'],'sku'=>$item['sku'],'title'=>$item['title'],
            'status'=>$reason ? 'review' : ($pending ? 'resolved' : ($old ? 'changed' : 'added')),
            'reason'=>$reason,'changes'=>$changes];
        $payload = json_encode($entry,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
        if ($pending && json_decode($pending['payload'],true,64,JSON_THROW_ON_ERROR) == $entry) return;
        $now = gmdate('c');
        if ($pending) $this->db->run('DELETE FROM inventory_change_events WHERE company_id=? AND event_key=?',[$company,$key]);
        if ($reason) {
            $product = $old['product_key'] ?? InventoryLiveSkuIdentity::pendingKey($provider,hash('sha256',$item['id']));
            $this->db->run("INSERT INTO inventory_change_events(company_id,event_key,product_key,actor_id,payload,state,created) VALUES(?,?,?,0,?,'catalog_review',?)",[$company,$key,$product,$payload,$now]);
        }
        $this->db->run('INSERT INTO audit(company_id,action,after_value,created) VALUES(?,?,?,?)',[$company,'catalog_observed:'.$provider,$payload,$now]);
    }

    public function feed(int $company,string $provider): array
    {
        if($provider==='Shopify')return ['open'=>[],'recent'=>[]];
        $recent = $this->db->all('SELECT after_value AS payload,created FROM audit WHERE company_id=? AND action=? ORDER BY id DESC LIMIT 30',[$company,'catalog_observed:'.$provider]);
        $providerColumn=$this->db->mysql()?"JSON_UNQUOTE(JSON_EXTRACT(payload,'$.provider'))":"JSON_EXTRACT(payload,'$.provider')";
        $open = $this->db->all("SELECT payload,created FROM inventory_change_events WHERE company_id=? AND state='catalog_review' AND $providerColumn=? ORDER BY created DESC",[$company,$provider]);
        $decode = static fn(array $row):array => [...json_decode($row['payload'],true,64,JSON_THROW_ON_ERROR),'at'=>$row['created']];
        return ['open'=>array_map($decode,$open),'recent'=>array_map($decode,$recent)];
    }
}


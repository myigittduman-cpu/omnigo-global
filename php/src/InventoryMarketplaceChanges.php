<?php
declare(strict_types=1);
namespace Omnigo;

/** Read only already recorded catalogue observations for this store's connected sellers. */
final class InventoryMarketplaceChanges
{
    private const ACTIONS=['catalog_observed:','catalog_readback:'];

    public function __construct(private Database $db,private ?DirectMarketplaceStore $directStore=null){}

    public function listing(int $company,array $input,bool $showPrices):array
    {
        $key=InventoryMarketplaceStatus::selectedKey($input['key']??'');
        $pageSize=TablePageSize::resolve($input['pageSize']??null,10);
        $page=filter_var($input['page']??0,FILTER_VALIDATE_INT,['options'=>['min_range'=>0,'max_range'=>10000]]);
        $provider=$input['provider']??'';
        $query=$input['query']??'';
        if($page===false||!is_string($provider)||!is_string($query)||mb_strlen($query)>120)
            throw new \InvalidArgumentException('Pazaryeri, arama veya sayfa bilgisini kontrol edin.');
        $provider=trim($provider);
        $auditId=null;
        if(array_key_exists('auditId',$input)){
            $auditId=filter_var($input['auditId'],FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            if($auditId===false||$provider===''||$key===null||trim($query)!=='')
                throw new \InvalidArgumentException('Değişikliğin ürün ve pazaryeri bilgisini kontrol edin.');
        }
        $labels=(new InventoryStatusCoverage($this->db,$this->directStore))->homeConnected($company);
        if($provider!==''&&!in_array($provider,$labels,true))throw new \InvalidArgumentException('Bağlı ve görünür bir pazaryeri seçin.');
        if($provider!=='')$labels=[$provider];
        // Catalogue observations belong to the retired import, never to the ERP ledger.
        if(FiestaParasutCards::protectedStock($this->db,$company))return ['items'=>[],'page'=>0,'hasMore'=>false];
        $ids=$key===null?null:$this->identifiers($company,$key);
        $actions=[];
        foreach($labels as $label){
            if($ids!==null&&!isset($ids[$label]))continue;
            foreach(self::ACTIONS as $prefix)$actions[$prefix.$label]=$label;
        }
        $items=[];$skip=$page*$pageSize;
        // Pin the exact event once, even when subsequent imports pushed it off the first page.
        if($auditId!==null&&$page===0&&$actions){
            $event=$this->db->one('SELECT action,created,after_value FROM audit WHERE company_id=? AND id=?',[$company,$auditId]);
            if(isset($actions[$event['action']??''])){
                $payload=json_decode($event['after_value'],true,64);
                if(in_array($payload['listing']??null,$ids[$provider],true)){
                    $pinned=InventoryMarketplaceChangeView::item($event,$provider,$showPrices);
                    if($pinned!==null)$items[]=['highlighted'=>true]+$pinned;
                }
            }
        }
        $size=$pageSize+count($items);
        if($actions){
            $before=null;
            do{
                $limit=min(256,max($before===null?24:128,$skip+$pageSize+1));
                $rows=$this->batch($company,$actions,$ids,trim($query),$before,$limit,$auditId);
                foreach($rows as $row){
                    $before=(int)$row['id'];
                    $name=$actions[$row['action']]??null;
                    if($name===null)continue;
                    $item=InventoryMarketplaceChangeView::item($row,$name,$showPrices);
                    if($item===null)continue;
                    if($skip>0){--$skip;continue;}
                    if(count($items)===$size)return ['items'=>$items,'page'=>$page,'hasMore'=>true];
                    $items[]=$item;
                }
            }while(count($rows)===$limit);
        }
        return ['items'=>$items,'page'=>$page,'hasMore'=>false];
    }

    /** Only the actual remote identifiers of attached offers qualify. A repeated SKU cannot bind an event. */
    private function identifiers(int $company,string $key):array
    {
        $profile=CustomerSetupSelection::profile($this->db,$company);
        if(isset(InventoryStockCard::aliases($profile)[$key]))return [];
        $keys=InventoryStockCard::sourceKeys($profile,[$key]);
        if($keys){
            $slots=implode(',',array_fill(0,count($keys),'?'));
            $scope="COALESCE(b.product_key,l.product_key) IN ($slots)";
        }else{
            $scope='COALESCE('.InventoryStockCard::productKeySql($this->db,'b').','.InventoryStockCard::productKeySql($this->db,'l').')=?';
            $keys=[$key];
        }
        $rows=$this->db->all("SELECT l.provider,l.remote_id FROM inventory_listings l
            LEFT JOIN inventory_links b ON b.company_id=l.company_id AND b.provider=l.provider
                AND b.source_product=l.product_key AND b.state='active'
            JOIN inventory_products p ON p.company_id=l.company_id AND p.product_key=? AND TRIM(p.sku)<>''
            WHERE l.company_id=? AND $scope AND l.remote_id<>'' AND l.remote_id NOT LIKE 'order-sku:%'
                AND NOT EXISTS (SELECT 1 FROM inventory_removed_products r WHERE r.company_id=p.company_id AND r.product_key=p.product_key)",
            [$key,$company,...$keys]);
        $ids=[];
        foreach($rows as $row)$ids[$row['provider']][]=$row['remote_id'];
        return $ids;
    }

    /** Bound each company/action index walk before merging channels. No full audit sort or per-event queries. */
    private function batch(int $company,array $actions,?array $ids,string $query,?int $before,int $limit,?int $auditId):array
    {
        $branches=[];$params=[];
        $search=$query===''?'':$this->searchExpression();
        $pattern='%'.strtr(mb_strtoupper(strtr($query,['İ'=>'I','ı'=>'I']),'UTF-8'),['!'=>'!!','%'=>'!%','_'=>'!_']).'%';
        foreach($actions as $action=>$label){
            $where='company_id=? AND action=?';
            array_push($params,$company,$action);
            if($auditId!==null){$where.=' AND id<>?';$params[]=$auditId;}
            if($before!==null){$where.=' AND id<?';$params[]=$before;}
            if($label==='Pazarama'&&$ids===null&&!$this->db->mysql()){
                // Skip the writer's frequent approval-only noise before paging. Other JSON formats are checked in PHP.
                $where.=' AND after_value NOT LIKE ? AND after_value NOT LIKE ?';
                array_push($params,'%"status":"changed"%"changes":{"saleActive":{"before":true,"after":null}}}',
                    '%"status":"changed"%"changes":{"saleActive":{"before":null,"after":true}}}');
            }
            if($ids!==null){
                $slots=implode(',',array_fill(0,count($ids[$label]),'?'));
                $where.=' AND '.($this->db->mysql()?'BINARY ':'').$this->field('listing')." IN ($slots)";
                array_push($params,...$ids[$label]);
            }
            if($query!==''){
                $where.=" AND $search LIKE ? ESCAPE '!'";
                $params[]=$pattern;
            }
            $branches[]="SELECT id FROM (SELECT id FROM audit WHERE $where ORDER BY id DESC LIMIT $limit) recent";
        }
        $union=implode(' UNION ALL ',$branches);
        return $this->db->all("SELECT a.id,a.action,a.created,a.after_value FROM audit a
            JOIN (SELECT id FROM ($union) found ORDER BY id DESC LIMIT $limit) recent ON a.id=recent.id
            ORDER BY a.id DESC",$params);
    }

    private function searchExpression():string
    {
        $fields=array_map($this->field(...),['sku','title','listing','changes.barcode.before','changes.barcode.after']);
        $expression=$this->db->mysql()?"CONCAT_WS(' ',".implode(',',$fields).')'
            :"COALESCE(".implode(",'')||' '||COALESCE(",$fields).",'')";
        $letters=['İ'=>'I','ı'=>'I'];
        if(!$this->db->mysql())$letters+=['ü'=>'Ü','ğ'=>'Ğ','ö'=>'Ö','ç'=>'Ç','ş'=>'Ş'];
        foreach($letters as $lower=>$upper)$expression="REPLACE($expression,'$lower','$upper')";
        return "UPPER($expression)";
    }

    private function field(string $name):string
    {
        // The server's audit column enforces JSON. The SQLite test and local store can contain malformed text.
        if($this->db->mysql())return "JSON_UNQUOTE(JSON_EXTRACT(after_value,'$.$name'))";
        return "JSON_EXTRACT(CASE WHEN JSON_VALID(after_value) THEN after_value END,'$.$name')";
    }
}

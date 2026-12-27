<?php
declare(strict_types=1);
namespace Omnigo;

/** Emit a single follow-up only for a final failure corroborated by a newer catalogue. */
final class SaleStockFailure
{
    public function __construct(private Database $db) {}

    public function inspect(int $company,array $stock,int $target):void
    {
        $key=$stock['product_key'];
        $revision=$stock['revision'];
        if((int)$stock['movement']>=0||empty($stock['provider']))return;
        if(StockNotificationScope::muted($this->db,$company))return;
        $rows=$this->db->all("SELECT line_key FROM inventory_balances WHERE company_id=? AND product_key=?
            AND provider=? AND consumed=? AND cancelled=0 AND returned=0 AND updated>=? LIMIT 2",
            [$company,$key,$stock['provider'],-(int)$stock['movement'],gmdate('Y-m-d\TH:i:s',(int)$stock['event_from'])]);
        if(count($rows)!==1)return;
        $token=hash('sha256','sale-stock:'.$company.':'.$key.':'.$rows[0]['line_key']);
        $row=$this->db->one("SELECT provider,payload FROM order_notifications WHERE company_id=? AND provider=? AND order_key=? AND event_type='operation'",
            [$company,array_search($stock['provider'],InventoryCatalogPage::LABELS,true),$token]);
        if(!$row)return;
        $data=json_decode($row['payload'],true,16,JSON_THROW_ON_ERROR);
        $sale=$data['saleStock']??[];
        if(($sale['revision']??null)!==$revision||$sale['target']!==$target||$sale['productKey']!==$key)return;
        $failed=[];
        foreach($this->db->all("SELECT request_id,state,updated,quantity,error FROM marketplace_stock_requests
            WHERE company_id=? AND product_key=? AND request_id LIKE ? ORDER BY updated",[$company,$key,'pilot:%:sync-'.$revision.'-%']) as $job){
            $slug=MarketplaceStockJob::origin($job['request_id']);
            if(!$slug)continue;
            $label=MarketplaceStockJob::CHANNELS[$slug];
            unset($failed[$label]);
            if($job['state']==='failed'&&(int)$job['quantity']===$target){
                $failed[$label]=[strtotime($job['updated']),str_contains($job['error']??'','reddetti')
                    ?'Pazaryeri stok güncellemesini reddetti.':'Stok gönderimi başarısız oldu. Son okumada stok değişmedi.'];
            }
        }
        if(!IdefixStockGrant::approved($this->db,$company)&&!$this->db->one("SELECT 1 FROM marketplace_stock_requests
            WHERE company_id=? AND product_key=? AND request_id LIKE ? LIMIT 1",[$company,$key,'pilot:idefix:sync-'.$revision.'-%'])){
            $failed['idefix']=[(int)$stock['observed_after'],'İdefix stok gönderimi için etkin yetki bulunmuyor.'];
        }
        if(!$failed)return;
        $sources=(new InventorySourceStock($this->db))->forKeys($company,[$key],includeCataloguePresence:true);
        $offers=[];
        foreach($sources[$key]??[] as $item)if($item['catalogPresent']??true)$offers[$item['provider']][]=$item;
        $channels=[];
        foreach($failed as $provider=>[$after,$reason]){
            $lines=$offers[$provider]??[];
            if(!$after||count($lines)!==1||$provider===$sale['source'])continue;
            $offer=$lines[0];
            if($offer['health']!=='current'||$offer['saleActive']!==true||strtotime($offer['observedAt'])<=$after
                ||$offer['quantity']!==$target+$sale['count'])continue;
            $channels[$provider]=['provider'=>$provider,'status'=>'failed','reason'=>$reason,'quantity'=>$offer['quantity']];
        }
        if(!$channels)return;
        $write=function()use($company,$key,$revision,$data,$row,$token,$channels){
            $current=(new InventoryCommonStock($this->db))->pending($company,$key,true);
            if(!$current||$current['revision']!==$revision||(int)$current['next_run']===PHP_INT_MAX)return;
            $id=hash('sha256','failed:'.$token);
            $old=$this->db->one("SELECT id,payload FROM order_notifications WHERE company_id=? AND provider=? AND order_key=?",
                [$company,$row['provider'],$id]);
            $prior=json_decode($old['payload']??'{}',true,16,JSON_THROW_ON_ERROR)['saleStock']['channels']??[];
            $seen=array_column($prior,null,'provider');
            if(!array_diff_key($channels,$seen))return;
            $data['saleStock']['channels']=array_values($seen+$channels);
            $data['saleStock']['status']='failed';
            $payload=json_encode($data,JSON_THROW_ON_ERROR);
            if($old)$this->db->run('UPDATE order_notifications SET payload=? WHERE company_id=? AND id=?',[$payload,$company,$old['id']]);
            else $this->db->run("INSERT INTO order_notifications(company_id,provider,order_key,event_type,payload,created) VALUES(?,?,?,'operation',?,?)",
                [$company,$row['provider'],$id,$payload,gmdate('c')]);
        };
        if($this->db->pdo->inTransaction())$write();else $this->db->transaction($write);
    }
}

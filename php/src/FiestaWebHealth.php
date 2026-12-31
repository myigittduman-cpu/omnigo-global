<?php
declare(strict_types=1);
namespace Omnigo;

/** Read-only diagnostics. Never refresh a payment, reserve inventory or sync a warehouse here. */
final class FiestaWebHealth
{
    private const SITE=FiestaWebOrders::PROJECT;
    public function __construct(private Database $db){}

    private static function inspect(string $name,\Closure $check):array
    {
        try{return $check();}
        catch(\Throwable $e){
            error_log('Fiesta website health '.$name.': '.get_class($e));
            return ['state'=>'unavailable'];
        }
    }

    public function accounting(int $company):array
    {
        if(!FiestaWebOrders::matches($company,self::SITE))return [];
        try{
            if(!FiestaPaytrPayouts::matches($this->db,$company))return [];
        }catch(\Throwable $error){
            error_log('Fiesta connection scope: '.get_class($error));
            return [];
        }
        return ['parasut'=>self::inspect('warehouse',fn()=>$this->stock($company)),
            'paytr'=>self::inspect('statements',fn()=>FiestaPaytrPayouts::local()->scheduleHealth(time())),
            'iyzico'=>['state'=>'disabled']];
    }

    private function stock(int $company):array
    {
        $inventory=FiestaParasutInventory::local();
        if(!$inventory->enabled($company))return ['state'=>'unavailable'];
        $snapshot=$inventory->snapshot();
        $rows=$this->db->all('SELECT p.product_key,p.sku,p.quantity FROM inventory_products p
            LEFT JOIN inventory_removed_products r ON r.company_id=p.company_id AND r.product_key=p.product_key
            WHERE p.company_id=? AND r.product_key IS NULL',[$company]);
        $summary=self::compareStock($snapshot,$rows,time());
        $summary['held']=FiestaParasutCards::trial($company);
        $summary['watch']=FiestaParasutWatch::local()->status(time());
        return $summary;
    }

    public static function compareStock(array $snapshot,array $cards,int $now):array
    {
        $at=$snapshot['time']??null;
        if(($snapshot['company']??null)!==4||!is_int($at)||$at<=0||$at>$now+60||
            empty($snapshot['rows'])||count($snapshot['rows'])!==($snapshot['stats']['total']??null))return ['state'=>'unavailable'];
        $rows=$snapshot['rows'];
        $active=$archived=$missing=$differences=0;
        foreach($rows as $product){
            if(!is_bool($product['archived']??null)||!array_key_exists('quantity',$product))return ['state'=>'unavailable'];
            if($product['archived']){++$archived;continue;}
            ++$active;
            if($product['quantity']===null)++$missing;
        }
        foreach($cards as $card){
            $key=$card['product_key'];
            $match=$rows[$key]??null;
            if(!$match||$match['sku']!==$card['sku']||$match['quantity']!==($card['quantity']===null?null:(int)$card['quantity']))++$differences;
            unset($rows[$key]);
        }
        $differences+=count($rows);
        $state=$differences?'mismatch':(!FiestaParasutInventory::current($snapshot,$now)?'stale':'ready');
        return ['state'=>$state,'active'=>$active,'archived'=>$archived,'missing'=>$missing,'checkedAt'=>$at,'differences'=>$differences];
    }

    public function report(int $company):?array
    {
        if(!FiestaWebOrders::matches($company,self::SITE))return null;
        $result=['attemptedAt'=>time(),'sourceState'=>'unavailable'];
        try{
            $project=$this->db->one('SELECT published_payload FROM website_projects WHERE company_id=? AND project_key=?',[$company,self::SITE]);
            if(!$project)return null;
        }catch(\Throwable $e){
            error_log('Fiesta website project read: '.get_class($e));
            return $result;
        }
        try{
            $counts=$this->db->one("SELECT COUNT(*) AS orders_count,
                SUM(CASE WHEN status='cancelled' THEN 1 ELSE 0 END) AS cancelled,
                SUM(CASE WHEN status='returned' THEN 1 ELSE 0 END) AS returned
                FROM website_orders WHERE project_key=?",[self::SITE]);
            if($counts!==null){
                $result['sourceState']='ready';
                $result['orderCount']=(int)$counts['orders_count'];
                $result['cancelled']=(int)$counts['cancelled'];
                $result['returned']=(int)$counts['returned'];
                $result['shared']=in_array(self::SITE,WebsiteCommonOrders::projects($this->db,$company),true);
            }
        }catch(\Throwable $e){error_log('Fiesta website orders: '.get_class($e));}
        $site=null;
        if(isset($project['published_payload'])){
            try{$site=json_decode($project['published_payload'],true,64,JSON_THROW_ON_ERROR);}
            catch(\Throwable $e){error_log('Fiesta website publication: '.get_class($e));}
        }
        $result['catalog']=self::inspect('catalog',static function()use($site):array{
            $items=$site['catalog']??null;
            if(!is_array($items)||!array_is_list($items))return ['state'=>'unavailable'];
            $seen=[];
            foreach($items as $row){
                $id=$row['key']??null;
                if(!is_string($id)||$id===''||isset($seen[$id]))return ['state'=>'unavailable'];
                $seen[$id]=true;
            }
            return ['state'=>'ready','products'=>count($items)];
        });
        $result['questions']=self::inspect('inbox',static function()use($site,$company):array{
            if(!is_array($site)||!class_exists(WebsiteAudience::class))return ['state'=>'unavailable'];
            $data=(new WebsiteAudience($company,self::SITE))->report('requests');
            if(!is_array($data['inbox']??null))return ['state'=>'unavailable'];
            $enabled=!empty($site['modules']['requests'])&&empty($site['modules']['maintenance']);
            return ['state'=>$enabled?'ready':'disabled','count'=>count($data['inbox'])];
        });
        $info=$this->accounting($company);
        $result['stock']=$info['parasut']??['state'=>'unavailable'];
        $result['payouts']=$info['paytr']??['state'=>'unavailable'];
        return $result;
    }
}

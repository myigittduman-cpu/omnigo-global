<?php
declare(strict_types=1);
namespace Omnigo;

/** Read-only projection of Fiesta's own checkout. No marketplace records are created. */
final class FiestaWebOrders
{
    public const PROJECT='911adc486e89d8de30d32593c3d41066';
    public const LABEL='Fiesta Web';
    private const COMPANY=4;

    public function __construct(private Database $db,private DeliveryCipher $cipher){}

    public static function matches(int $company,string $project):bool
    {
        return $company===self::COMPANY&&$project===self::PROJECT;
    }

    public static function present(int $company,array $order,bool $amounts):array
    {
        if($company!==self::COMPANY||!is_string($order['id']??null)
            ||!str_starts_with($order['id'],'web-'.self::PROJECT.'-'))return $order;
        $order['provider']=self::LABEL;
        $order['readOnly']=true;
        $order['orderNumbers']=[$order['externalId']];
        return $amounts?$order:CustomerTurnoverDisplay::withoutAmounts($order);
    }

    public function report(array $user,int $company,string $view):array
    {
        if($company!==self::COMPANY)Http::fail(404,'Mağaza bulunamadı.');
        $policy=new CustomerPermissions($this->db,$company);
        $policy->require($user,'orders');
        if(!in_array($view,['summary','history'],true))Http::fail(400,'Sipariş görünümünü kontrol edin.');
        $access=$user['role']==='admin'?null:$policy->access($user);
        $amounts=$access===null||CustomerTurnoverDisplay::canView($access);
        $flags=$access===null?CustomerTableVisibility::ALL:CustomerTableVisibility::fromAccess($access,'orders');
        try{
            if(!WebsiteSchema::ordersReady($this->db)||!$this->db->one(
                'SELECT project_key FROM website_projects WHERE company_id=? AND project_key=?',[$company,self::PROJECT]
            ))Http::fail(404,'Mağaza bulunamadı.');
            $now=new \DateTimeImmutable('now',new \DateTimeZone('Europe/Istanbul'));
            $data=$view==='summary'?$this->summary($now,$amounts):$this->history($amounts,$flags);
            return ['configured'=>true,'sourceState'=>'ready','attemptedAt'=>$now->getTimestamp(),
                'checkedAt'=>$now->getTimestamp(),'archivedAt'=>0]+$data;
        }catch(HttpError $error){
            throw $error;
        }catch(\Throwable $error){
            error_log('Fiesta web order read failed: '.get_class($error));
            Http::fail(503,'Web siparişleri okunamadı.');
        }
    }

    private function summary(\DateTimeImmutable $now,bool $amounts):array
    {
        // WebsiteOrders stores UTC ISO timestamps. Calendar cutoffs are local to the store.
        $today=$now->setTime(0,0);
        $start=gmdate('c',$today->modify('first day of this month')->getTimestamp());
        $end=gmdate('c',$today->modify('+1 day')->getTimestamp());
        $day=gmdate('c',$today->getTimestamp());
        $row=$this->db->one("SELECT COUNT(*) AS month_count,SUM(w.total_cents) AS month_total,
            SUM(CASE WHEN w.created>=? THEN 1 ELSE 0 END) AS day_count,
            SUM(CASE WHEN w.created>=? THEN w.total_cents ELSE 0 END) AS day_total
            FROM website_orders w JOIN website_projects p ON p.project_key=w.project_key
            WHERE p.company_id=? AND w.project_key=? AND w.status='paid' AND w.created>=? AND w.created<?",
            [$day,$day,self::COMPANY,self::PROJECT,$start,$end]);
        return ['day'=>$today->format('Y-m-d'),'count'=>(int)$row['day_count'],'monthCount'=>(int)$row['month_count'],
            'totalCents'=>$amounts?(int)$row['day_total']:null,'monthTotalCents'=>$amounts?(int)$row['month_total']:null];
    }

    private function history(bool $amounts,array $flags):array
    {
        $rows=[];
        $zone=new \DateTimeZone('Europe/Istanbul');
        $orders=$this->db->run('SELECT w.order_key,w.status,w.total_cents,w.created,w.payload
            FROM website_orders w JOIN website_projects p ON p.project_key=w.project_key
            WHERE p.company_id=? AND w.project_key=? ORDER BY w.created DESC,w.order_key DESC',[self::COMPANY,self::PROJECT]);
        foreach($orders as $order){
            if(($order['status']==='cancelled'&&!$flags['cancellations'])||($order['status']==='returned'&&!$flags['returns']))continue;
            $status=match($order['status']){
                'paid'=>'completed','awaiting_transfer','due_on_delivery'=>'pending',
                'cancelled','returned'=>$order['status'],default=>'unknown',
            };
            $snapshot=$this->cipher->open(self::COMPANY,self::PROJECT.':'.$order['order_key'],$order['payload']);
            $rows[]=['orderNo'=>'OG-'.strtoupper($order['order_key']),
                'date'=>(new \DateTimeImmutable($order['created']))->setTimezone($zone)->format('c'),
                'status'=>$status,'totalCents'=>$amounts?(int)$order['total_cents']:null,'archived'=>false,
                'items'=>array_map(static fn(array $line):array=>['name'=>$line['title'],'sku'=>$line['sku'],
                    'quantity'=>$line['quantity']],$snapshot['lines'])];
        }
        return ['rows'=>$rows];
    }
}

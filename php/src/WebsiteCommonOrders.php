<?php
declare(strict_types=1);
namespace Omnigo;

/** Read access to Fiesta's checkout is independent of stock reservation settings. */
final class WebsiteCommonOrders
{
    public const LABEL='Web sitesi';

    private static function readable(int $company,string $project,?string $workspace):bool
    {
        if($project===FiestaWebOrders::PROJECT)return FiestaWebOrders::matches($company,$project);
        return $project===$workspace||WebsiteOrderStock::enabled($project);
    }

    private static function workspace(Database $db,int $company):?string
    {
        if(!IntegrationImportSchema::tableAvailable($db,'company_profiles','payload'))return null;
        $row=$db->one('SELECT payload FROM company_profiles WHERE company_id=?',[$company]);
        $key=json_decode($row['payload']??'{}',true,32,JSON_THROW_ON_ERROR)['websiteWorkspaceKey']??null;
        return is_string($key)&&preg_match('/^[a-f0-9]{32}$/D',$key)?$key:null;
    }

    public static function projects(Database $db,int $company):array
    {
        if(!WebsiteSchema::ordersReady($db))return [];
        $projects=$db->all('SELECT project_key FROM website_projects WHERE company_id=?',[$company]);
        if(!$projects)return [];
        $workspace=self::workspace($db,$company);
        return array_values(array_filter(array_column($projects,'project_key'),static fn($key)=>
            preg_match('/^[a-f0-9]{32}$/D',$key)&&self::readable($company,$key,$workspace)));
    }

    public static function source(Database $db,string $source,array $projects):string
    {
        $keys="'".implode("','",$projects)."'";
        $id=$db->mysql()?"CONCAT('web-',w.project_key,'-',w.order_key)":"('web-'||w.project_key||'-'||w.order_key)";
        $reference=$db->mysql()?"CONCAT('OG-',UPPER(w.order_key))":"('OG-'||UPPER(w.order_key))";
        return "(SELECT id,company_id,kind,payload,updated FROM $source
            UNION ALL SELECT $id,p.company_id,'order_website',JSON_OBJECT(
                'externalId',$reference,'createdAt',w.created,'orders',1,
                'state',UPPER(w.status),'grossCents',w.total_cents,
                'cancelCents',CASE WHEN w.status='cancelled' THEN w.total_cents ELSE 0 END,
                'returnCents',CASE WHEN w.status='returned' THEN w.total_cents ELSE 0 END
            ),w.updated FROM website_orders w JOIN website_projects p ON p.project_key=w.project_key
            WHERE w.project_key IN ($keys)) common_orders";
    }

    public function __construct(private Database $db,private DeliveryCipher $cipher){}

    public function detail(int $company,string $id):array
    {
        [, $project,$key]=explode('-',$id);
        if(!in_array($project,self::projects($this->db,$company),true))Http::fail(404,'Sipariş bulunamadı.');
        $order=(new WebsiteOrders($this->db,$this->cipher))->detail($company,$project,$key);
        $buyer=$order['buyer'];
        $products=array_map(static fn($line)=>[...$line,'productCode'=>$line['sku'],
            'grossCents'=>$line['unitCents']*$line['quantity']],$order['lines']);
        $destination=['recipientName'=>$buyer['name'],'email'=>$buyer['email'],'phone'=>$buyer['phone'],
            'deliveryAddress'=>$buyer['address'],'province'=>$buyer['city'],'district'=>$buyer['district']];
        $status=match($order['status']){
            'awaiting_transfer'=>'Havale bekleniyor','due_on_delivery'=>'Kapıda ödeme',
            'paid'=>'Ödendi','cancelled'=>'İptal edildi','returned'=>'İade edildi',
        };
        $state=strtoupper($order['status']);
        if(FiestaWebOrders::matches($company,$project)&&in_array($state,['AWAITING_TRANSFER','DUE_ON_DELIVERY'],true))$state='PENDING';
        return ['id'=>$id,'provider'=>self::LABEL,'externalId'=>$order['reference'],'createdAt'=>$order['created'],
            'state'=>$state,'statusLabel'=>$status,'grossCents'=>$order['totalCents'],
            'cancelCents'=>$order['status']==='cancelled'?$order['totalCents']:0,
            'returnCents'=>$order['status']==='returned'?$order['totalCents']:0,
            'products'=>$products,'customerNames'=>[$buyer['name']],'phones'=>[$buyer['phone']],
            'cities'=>[$buyer['city']],'deliveryAddresses'=>[$buyer['address']],'destinations'=>[$destination],
            'packages'=>[[...$destination,'complete'=>true,'orderNumber'=>$order['reference'],
                'customerName'=>$buyer['name'],'recipientEmail'=>$buyer['email']]]];
    }
}

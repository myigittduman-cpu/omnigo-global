<?php
declare(strict_types=1);
namespace Omnigo;

final class WebsiteOrders
{
    public function __construct(private Database $db,private DeliveryCipher $cipher){}
    public static function local(Database $db):self
    {
        return new self($db,new DeliveryCipher(dirname(__DIR__).'/storage/backup.key'));
    }

    public function place(string $project,array $input):array
    {
        if (!preg_match('/^[a-f0-9]{32}$/D',$project)) Http::fail(404,'Yayımlanmış site bulunamadı.');
        $request=$input['requestId']??null;
        $version=$input['version']??null;
        $method=$input['method']??null;
        if (!is_string($request)||!preg_match('/^[a-f0-9]{32}$/D',$request)||!is_int($version)
            ||!in_array($method,['bankTransfer','cashOnDelivery'],true)||($input['accepted']??null)!==true) {
            Http::fail(400,'Sepeti, ödeme yöntemini ve sipariş koşullarını kontrol edin.');
        }
        $buyer=WebsiteCheckout::buyer($input['buyer']??null);
        $items=$this->quantities($input['lines']??null);
        $signature=hash('sha256',json_encode([$version,$method,$buyer,$items],JSON_THROW_ON_ERROR));
        return TransactionRetry::run($this->db,function()use($project,$request,$version,$method,$buyer,$items,$signature){
            if(WebsiteOrderStock::enabled($project)){
                $owner=$this->db->one('SELECT company_id FROM website_projects WHERE project_key=?'.$this->db->lock(),[$project]);
                if($owner)$this->db->one('SELECT id FROM companies WHERE id=?'.$this->db->lock(),[$owner['company_id']]);
            }
            $row=$this->db->one('SELECT company_id,published_payload,published_version FROM website_projects WHERE project_key=?'.$this->db->lock(),[$project]);
            if (!$row||!WebsiteAccess::available($this->db,(int)$row['company_id'])) Http::fail(404,'Yayımlanmış site bulunamadı.');
            $company=(int)$row['company_id'];
            $old=$this->db->one('SELECT * FROM website_orders WHERE project_key=? AND request_id=?',[$project,$request]);
            if ($old) {
                if (!hash_equals($old['request_hash'],$signature)) Http::fail(409,'Bu istek daha önce farklı bir sipariş için kullanıldı.');
                return $this->receipt($old,$this->payload($company,$old));
            }
            if ($row['published_payload']===null||(int)$row['published_version']!==$version) Http::fail(409,'Sitenin yayını değişti. Sepeti yenileyip tekrar kontrol edin.');
            $site=json_decode($row['published_payload'],true,32,JSON_THROW_ON_ERROR);
            if (!in_array($method,WebsiteCheckout::methods($site),true)) Http::fail(409,'Seçtiğiniz ödeme yöntemi şu anda kullanılamıyor.');
            $catalog=array_column($site['catalog'],null,'key');
            $lines=[];$total=0;
            foreach ($items as $key=>$quantity) {
                $product=$catalog[$key]??null;
                if (!$product||$product['priceCents']<1) Http::fail(400,'Sepette siparişe açık olmayan bir ürün var.');
                $total+=$product['priceCents']*$quantity;
                $lines[]=['title'=>$product['title'],'sku'=>$product['sku'],'unitCents'=>$product['priceCents'],'quantity'=>$quantity];
            }
            $order=bin2hex(random_bytes(12));$now=gmdate('c');
            $snapshot=['buyer'=>$buyer,'lines'=>$lines,'version'=>$version,'terms'=>$site['checkout']['terms']];
            if(WebsiteOrderStock::enabled($project)){
                $snapshot['reservedStock']=(new WebsiteOrderStock($this->db))->reserve($company,$order,$lines,$project);
            }
            if ($method==='bankTransfer') {
                $snapshot['transfer']=['accountName'=>$site['checkout']['accountName'],'iban'=>$site['checkout']['iban']];
            }
            $status=$method==='bankTransfer'?'awaiting_transfer':'due_on_delivery';
            $this->db->run('INSERT INTO website_orders(project_key,order_key,request_id,request_hash,method,status,total_cents,payload,created,updated) VALUES(?,?,?,?,?,?,?,?,?,?)',[
                $project,$order,$request,$signature,$method,$status,$total,$this->cipher->seal($company,$project.':'.$order,$snapshot),$now,$now,
            ]);
            return $this->receipt(['order_key'=>$order,'method'=>$method,'status'=>$status,'total_cents'=>$total,'created'=>$now],$snapshot);
        });
    }

    private function quantities(mixed $lines):array
    {
        if (!is_array($lines)||!array_is_list($lines)||!$lines||count($lines)>50) Http::fail(400,'Sepet ürünlerini kontrol edin.');
        $items=[];
        foreach ($lines as $line) {
            $line=(array)$line;$id=$line['key']??null;$quantity=$line['quantity']??null;
            if (!is_string($id)||!preg_match('/^[a-f0-9]{64}$/D',$id)||isset($items[$id])||!is_int($quantity)||$quantity<1||$quantity>99) Http::fail(400,'Ürünleri ve adetleri kontrol edin.');
            $items[$id]=$quantity;
        }
        ksort($items);
        return $items;
    }

    public function listing(string $project,int $page,bool $returnsOnly=false,int $limit=25):array
    {
        $limit=TablePageSize::resolve($limit,25);$offset=$page*$limit;
        $filter=$returnsOnly?" AND status IN ('cancelled','returned')":'';
        $scope=' FROM website_orders WHERE project_key=?'.$filter;
        $total=(int)$this->db->one('SELECT COUNT(*) AS total'.$scope,[$project])['total'];
        $rows=$this->db->all('SELECT order_key,method,status,total_cents,created'.$scope.' ORDER BY created DESC,order_key DESC LIMIT '.$limit.' OFFSET '.$offset,[$project]);
        return ['items'=>array_map(fn(array $row):array=>$this->summary($row),$rows),'more'=>$total>$offset+$limit,'pages'=>max(1,(int)ceil($total/$limit))];
    }

    public function report(string $project):array
    {
        $rows=$this->db->all('SELECT status,COUNT(*) AS order_count,SUM(total_cents) AS amount FROM website_orders WHERE project_key=? GROUP BY status',[$project]);
        $statuses=[];
        foreach($rows as $row) $statuses[$row['status']]=['count'=>(int)$row['order_count'],'totalCents'=>(int)$row['amount']];
        return ['statuses'=>(object)$statuses];
    }

    private function row(string $project,string $order,bool $lock=false):array
    {
        if (!preg_match('/^[a-f0-9]{24}$/D',$order)) Http::fail(404,'Site siparişi bulunamadı.');
        return $this->db->one('SELECT * FROM website_orders WHERE project_key=? AND order_key=?'.($lock?$this->db->lock():''),[$project,$order])??Http::fail(404,'Site siparişi bulunamadı.');
    }

    public function detail(int $company,string $project,string $order):array
    {
        (new WebsiteProjects($this->db))->row($company,$project);
        $row=$this->row($project,$order);
        $snapshot=$this->payload($company,$row);
        $hasReservedStock=!empty($snapshot['reservedStock']);
        unset($snapshot['reservedStock']);
        return [...$this->summary($row),...$snapshot,'hasReservedStock'=>$hasReservedStock];
    }

    public function update(int $company,string $project,string $order,mixed $status,array $actor):array
    {
        if (!in_array($status,['paid','cancelled','returned'],true)) Http::fail(400,'Sipariş durumunu kontrol edin.');
        return TransactionRetry::run($this->db,function()use($company,$project,$order,$status,$actor){
            $this->db->one('SELECT id FROM companies WHERE id=?'.$this->db->lock(),[$company]);
            (new WebsiteProjects($this->db))->row($company,$project);
            $row=$this->row($project,$order,true);
            if ($row['status']===$status) return $this->summary($row);
            $pending=in_array($row['status'],['awaiting_transfer','due_on_delivery'],true);
            $reserved=$this->payload($company,$row)['reservedStock']??[];
            if ($status==='returned' ? ($row['status']!=='paid'||!$reserved) : !$pending) {
                Http::fail(409,'Bu sipariş için seçilen durum uygulanamaz.');
            }
            if($reserved&&in_array($status,['cancelled','returned'],true)){
                (new WebsiteOrderStock($this->db))->release($company,$order,$reserved,(int)$actor['id'],$status);
            }
            $now=gmdate('c');
            $this->db->run('UPDATE website_orders SET status=?,updated=? WHERE project_key=? AND order_key=?',[$status,$now,$project,$order]);
            $this->db->run('INSERT INTO audit(user_id,company_id,action,before_value,after_value,created) VALUES(?,?,?,?,?,?)',[
                $actor['id'],$company,'Site siparişi durumu güncellendi',$row['status'],json_encode(['site'=>$project,'order'=>$order,'status'=>$status],JSON_THROW_ON_ERROR),$now,
            ]);
            $row['status']=$status;
            return $this->summary($row);
        });
    }

    private function payload(int $company,array $row):array
    {
        return $this->cipher->open($company,$row['project_key'].':'.$row['order_key'],$row['payload']);
    }

    private function receipt(array $row,array $snapshot):array
    {
        $receipt=$this->summary($row);
        if ($row['status']==='awaiting_transfer') $receipt['transfer']=$snapshot['transfer'];
        return $receipt;
    }

    private function summary(array $row):array
    {
        return ['key'=>$row['order_key'],'reference'=>'OG-'.strtoupper($row['order_key']),'method'=>$row['method'],'status'=>$row['status'],'totalCents'=>(int)$row['total_cents'],'created'=>$row['created']];
    }
}

<?php
declare(strict_types=1);
namespace Omnigo;

/** Isolated panel rehearsal. No access to provider clients, customer data or live outboxes. */
final class FiestaParasutTrial
{
    public function __construct(private Database $db,private DeliveryCipher $cipher,private array $snapshot){}

    private function options():array
    {
        $products=[];
        foreach($this->snapshot['rows'] as $card){
            if($card['available']<1||$card['reasons']||!is_int($card['vat']))continue;
            $products[]=['id'=>$card['parasutId'],'sku'=>$card['sku'],'name'=>$card['title'],'quantity'=>$card['quantity']];
        }
        usort($products,static fn($a,$b)=>$b['quantity']<=>$a['quantity']?:strcasecmp($a['sku'],$b['sku']));
        $names=MarketplaceCatalog::LABELS+['website'=>'Fiesta web mağazası','omnigo'=>'Omnigo'];
        return ['sources'=>array_intersect_key($names,array_flip(FiestaParasutOrderFlow::CHANNELS)),'products'=>$products];
    }

    private function create(array $input):array
    {
        $id=FiestaParasutCatalogPlan::id($input['product']??null);
        $card=$this->snapshot['rows'][hash('sha256','fiesta:parasut:'.$id)]??null;
        $qty=$input['quantity']??null;
        if(!$card||!is_int($qty)||$qty<1||$qty>1000||!is_string($input['source']??null)||!is_int($card['vat']))
            throw new CommerceFailure('Ürün, adet ve kanalı kontrol edin.');
        $gross=(100+$card['vat'])*100*$qty;
        $ref='TEST-'.strtoupper(bin2hex(random_bytes(5)));
        $date=(new \DateTimeImmutable('now',new \DateTimeZone('Europe/Istanbul')))->format('Y-m-d');
        $order=['company'=>4,'externalId'=>$ref,'confirmed'=>true,'paid'=>true,'createdAt'=>$date,'grossCents'=>$gross,
          'products'=>[['sku'=>$card['sku'],'parasutId'=>$id,'title'=>$card['title'],'quantity'=>$qty,'grossCents'=>$gross]]];
        $flow=new FiestaParasutOrderFlow($this->snapshot);
        $key=$flow->receive($input['source'],$order,'1',$date);
        $flow->staged($key,'DEMO-'.$ref);
        return ['flow'=>$flow->export(),'key'=>$key,'product'=>$id,'before'=>$card['quantity'],'time'=>$this->snapshot['time']];
    }

    private function finish(FiestaParasutOrderFlow $flow,string $key,array $trial):void
    {
        $order=$flow->order($key);
        if($order['state']!=='approved')throw new CommerceFailure('Önce deneme taslağını onaylayın.');
        $id=$trial['product'];
        $qty=$order['units'][$id];
        $channels=[];
        foreach(FiestaParasutOrderFlow::CHANNELS as $channel)$channels[]=['company_id'=>4,'product_key'=>$order['cards'][$id]['key'],
            'provider'=>$channel,'listing_key'=>'DEMO-'.$channel.'-'.$id];
        $document=['company'=>4,'status'=>'finalized','order'=>$order['externalId'],'invoice'=>$order['invoice'],'source'=>$order['source'],
            'type'=>$order['type'],'lines'=>$order['units'],'total'=>$order['total'],'cancelled'=>false,'returned'=>false,'warehouse'=>$this->snapshot['warehouse']];
        $movement=['invoice'=>$order['invoice'],'product'=>$id,'warehouse'=>$this->snapshot['warehouse'],'delta'=>-$qty,'quantity'=>$trial['before']-$qty];
        $flow->settle($key,$document,[$id=>$movement],[$id=>$channels]);
    }

    public function handle(int $actor,array $input):array
    {
        $action=$input['step']??'';
        if($actor<1||!in_array($action,['status','create','cancel','approve','settle'],true))throw new CommerceFailure('Geçersiz deneme adımı.');
        $scope='fiesta-parasut-trial:v1:'.$actor;
        $index=hash('sha256',$scope);
        try{
            return $this->db->transaction(function()use($actor,$input,$action,$scope,$index):array{
                $row=$this->db->one('SELECT version,preference_value FROM application_preferences WHERE preference_key=?'.$this->db->lock(),[$index]);
                $version=(int)($row['version']??0);
                $trial=$row?$this->cipher->open(4,$scope,$row['preference_value']):null;
                $expired=$trial&&$trial['time']!==$this->snapshot['time'];
                if($action!=='status'&&($input['version']??null)!==$version)throw new CommerceFailure('Deneme değişti. Durumu yenileyin.');
                if($expired)$trial=null;
                if($action==='create'){
                    if($trial&&!in_array($trial['flow']['orders'][$trial['key']]['state'],['cancelled','finalized'],true))
                        throw new CommerceFailure('Önce mevcut denemeyi tamamlayın veya iptal edin.');
                    $trial=$this->create($input);
                }
                if(!$trial&&$action!=='status')throw new CommerceFailure('Depo yenilendi. Yeni bir deneme başlatın.');
                $item=null;
                if($trial){
                    $flow=new FiestaParasutOrderFlow($this->snapshot,$trial['flow']);
                    $key=$trial['key'];$id=$trial['product'];
                    if($action==='cancel')$flow->cancel($key);
                    if($action==='approve'){
                        if(!is_string($input['type']??null))throw new CommerceFailure('Belge türünü seçin.');
                        $flow->approve($key,$actor,$flow->order($key)['invoice'],$input['type']);
                    }
                    if($action==='settle')$this->finish($flow,$key,$trial);
                    $trial['flow']=$flow->export();
                    $order=$flow->order($key);
                    $item=['reference'=>$order['externalId'],'state'=>$order['state'],'source'=>$order['source'],'sku'=>$order['cards'][$id]['sku'],
                        'quantity'=>$order['units'][$id],'total'=>$order['total'],'before'=>$trial['before'],'held'=>$trial['flow']['held'][$id],
                        'balance'=>$trial['flow']['balances'][$id]??$trial['before'],'available'=>$flow->available($id),'type'=>$order['type']??null,
                        'targets'=>array_column($order['targets']??[],'quantity','provider')];
                }
                if($action!=='status'){
                    $payload=$this->cipher->seal(4,$scope,$trial);
                    if($row)$changed=$this->db->run('UPDATE application_preferences SET preference_value=?,version=version+1,updated=? WHERE preference_key=? AND version=?',
                        [$payload,time(),$index,$version]);
                    else $changed=$this->db->run('INSERT INTO application_preferences(preference_key,preference_value,version,updated) VALUES(?,?,1,?)',[$index,$payload,time()]);
                    if($changed->rowCount()!==1)throw new CommerceFailure('Deneme değişti. Durumu yenileyin.');
                    ++$version;
                }
                return ['test'=>true,'item'=>$item,'version'=>$version,'expired'=>$expired&&$action==='status']+($action==='status'?$this->options():[]);
            });
        }catch(CommerceFailure $error){throw $error;}
        catch(\Throwable){throw new CommerceFailure('Deneme işlenemedi. Durumu yenileyin.');}
    }
}

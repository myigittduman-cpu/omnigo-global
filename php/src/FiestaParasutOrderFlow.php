<?php
declare(strict_types=1);
namespace Omnigo;

/** One order ledger for all sources. No provider I/O or implicit SKU translation. */
final class FiestaParasutOrderFlow
{
    public const CHANNELS=['amazontr','ciceksepeti','hepsiburada','idefix','koctas','mediamarkt','n11','pazarama','pttavm','teknosa','trendyol','website','omnigo'];

    public function __construct(private array $catalog,private array $state=[])
    {
        if(($catalog['company']??null)!==4||empty($catalog['rows'])||($catalog['time']??0)>time()+60)
            throw new CommerceFailure('Fiesta stok kaydı doğrulanamadı.');
        $this->state+=['company'=>4,'warehouse'=>$catalog['warehouse'],'orders'=>[],'held'=>[],'balances'=>[],'invoices'=>[],'outbox'=>[]];
        if($this->state['company']!==4||$this->state['warehouse']!==$catalog['warehouse'])throw new CommerceFailure('Ana depo değişti.');
    }

    public function export():array{return $this->state;}

    private function card(string $id):array
    {
        $key=hash('sha256','fiesta:parasut:'.FiestaParasutCatalogPlan::id($id));
        $card=$this->catalog['rows'][$key]??null;
        if(!$card||$card['parasutId']!==$id||$card['key']!==$key||$card['reasons']||!is_int($card['quantity'])||$card['quantity']<0||
           $this->catalog['time']<time()-9000)throw new CommerceFailure('Ürün veya güncel ana depo miktarı doğrulanamadı.');
        return $card;
    }

    public function available(string $id):int
    {
        $card=$this->card($id);
        return max(0,($this->state['balances'][$id]??$card['quantity'])-($this->state['held'][$id]??0));
    }

    public function receive(string $source,array $order,string $contact,string $issued):string
    {
        if(!in_array($source,self::CHANNELS,true)||($order['company']??null)!==4||($order['confirmed']??false)!==true||
            !is_string($order['externalId']??null)||trim($order['externalId'])===''||strlen($order['externalId'])>120||
            !is_array($order['products']??null)||!array_is_list($order['products'])||!$order['products']||count($order['products'])>100||
            ($order['cancelCents']??0)!==0||($order['returnCents']??0)!==0||($order['cancelled']??false)||($order['returned']??false)||
            !is_int($order['grossCents']??null)||$order['grossCents']<1||($source==='website'&&($order['paid']??null)!==true))
            throw new CommerceFailure('Onaylı ve geçerli bir sipariş gerekiyor.');
        $key=CommerceInvoice::requestKey(['sourceProvider'=>$source,'sourceId'=>$order['externalId']]);
        $fingerprint=hash('sha256',CommerceTransport::json([$order,$contact]));
        if(isset($this->state['orders'][$key])){
            if($this->state['orders'][$key]['hash']!==$fingerprint)throw new CommerceFailure('Aynı siparişin içeriği değişti.');
            return $key;
        }
        $quantities=$mapping=$details=[];
        foreach($order['products'] as $row){
            $id=FiestaParasutCatalogPlan::id($row['parasutId']??null);
            $card=$this->card($id);
            $qty=$row['quantity']??null;
            if($card['sku']===''||($row['sku']??null)!==$card['sku']||!is_int($qty)||$qty<1||$qty>10000||
                !is_int($card['vat'])||($row['cancelCents']??0)!==0||($row['returnCents']??0)!==0)
                throw new CommerceFailure('Paraşüt ürün numarası, adet, KDV veya kod geçersiz.');
            $quantities[$id]=($quantities[$id]??0)+$qty;
            if($this->available($id)<$quantities[$id])throw new CommerceFailure('Rezerve edilebilecek stok yetersiz.');
            $mapping[$card['sku']]=['id'=>$id,'vatRate'=>$card['vat']];
            $details[$id]=['id'=>$id,'key'=>$card['key'],'sku'=>$card['sku'],'warehouse'=>$this->catalog['warehouse'],'hold'=>null];
        }
        $draft=CommerceInvoice::document($order,['contactId'=>$contact,'issueDate'=>$issued,'products'=>$mapping]);
        foreach($quantities as $id=>$qty)$this->state['held'][$id]=($this->state['held'][$id]??0)+$qty;
        $this->state['orders'][$key]=['source'=>$source,'externalId'=>$order['externalId'],'hash'=>$fingerprint,'state'=>'reserved',
            'units'=>$quantities,'cards'=>$details,'draft'=>$draft,'total'=>$order['grossCents'],'idempotencyKey'=>CommerceInvoice::uuid($key)];
        return $key;
    }

    public function order(string $key):array
    {
        return $this->state['orders'][$key]??throw new CommerceFailure('Sipariş bulunamadı.');
    }

    public function staged(string $key,string $invoice):void
    {
        $order=$this->order($key);
        if(($order['invoice']??null)===$invoice)return;
        if($order['state']!=='reserved'||trim($invoice)===''||isset($this->state['invoices'][$invoice]))
            throw new CommerceFailure('Taslak zaten bağlı veya sipariş iptal edildi.');
        $this->state['invoices'][$invoice]=$key;
        $this->state['orders'][$key]=['state'=>'draft','invoice'=>$invoice]+$order;
    }

    public function cancel(string $key):void
    {
        $order=$this->order($key);
        if($order['state']==='cancelled')return;
        if(!in_array($order['state'],['reserved','draft'],true))throw new CommerceFailure('Onaylı belge için iptal veya iade doğrulaması gerekiyor.');
        foreach($order['units'] as $id=>$qty)$this->state['held'][$id]-=$qty;
        $this->state['orders'][$key]['state']='cancelled';
    }

    public function approve(string $key,int $actor,string $invoice,string $type):void
    {
        $order=$this->order($key);
        if($actor<1||($order['invoice']??null)!==$invoice||!in_array($type,['e_invoice','e_archive'],true))
            throw new CommerceFailure('Panel onayı doğrulanamadı.');
        if(($order['actor']??null)===$actor&&$order['type']===$type)return;
        if($order['state']!=='draft')throw new CommerceFailure('İncelenecek bir taslak gerekiyor.');
        $this->state['orders'][$key]=['state'=>'approved','actor'=>$actor,'type'=>$type]+$order;
    }

    /** Only provider-confirmed movements may convert holds into absolute channel targets. */
    public function settle(string $key,array $document,array $movements,array $listings):array
    {
        $order=$this->order($key);
        $digest=hash('sha256',CommerceTransport::json([$document,$movements]));
        if($order['state']==='finalized'&&$order['digest']===$digest)return $order['targets'];
        if($order['state']!=='approved'||($document['company']??null)!==4||($document['order']??null)!==$order['externalId']||
           ($document['source']??null)!==$order['source']||($document['invoice']??null)!==$order['invoice']||
           ($document['type']??null)!==$order['type']||($document['total']??null)!==$order['total']||
           ($document['warehouse']??null)!==$this->catalog['warehouse']||($document['lines']??null)!==$order['units']||
           count($movements)!==count($order['units']))throw new CommerceFailure('Belge ve onaylı sipariş uyuşmuyor.');
        $targets=$levels=[];
        foreach($order['units'] as $id=>$qty){
            $card=$order['cards'][$id];
            $current=$this->card((string)$id);
            if($current['sku']!==$card['sku'])throw new CommerceFailure('Ürün kodu değişti.');
            $card['quantity']=$this->state['balances'][$id]??$current['quantity'];
            $move=$movements[$id]??null;
            if(($move['invoice']??null)!==$order['invoice']||($move['delta']??null)!==-$qty||empty($listings[$id]))
                throw new CommerceFailure('Depo hareketi veya kanal hedefi eksik.');
            $line=['sku'=>$card['sku'],'units'=>$qty,'product'=>$card['id']];
            $approval=['company'=>4,'actor'=>$order['actor'],'order'=>$order['externalId'],'invoice'=>$order['invoice']]+$line;
            $batch=FiestaParasutCatalogPlan::targets($card,$line+$document,$approval,$move,$listings[$id]);
            $remaining=$move['quantity']-($this->state['held'][$id]-$qty);
            if($remaining<0)throw new CommerceFailure('Diğer rezervasyonlar ile stok tutarsız.');
            foreach($batch as $token=>$target){
                if(!in_array($target['provider'],self::CHANNELS,true))throw new CommerceFailure('Bilinmeyen kanal.');
                $targets[$token]=['quantity'=>$remaining,'product'=>$card['id']]+$target;
            }
            $levels[$id]=$move['quantity'];
        }
        foreach($levels as $id=>$after){
            $this->state['held'][$id]-=$order['units'][$id];
            $this->state['balances'][$id]=$after;
        }
        $this->state['orders'][$key]=['state'=>'finalized','targets'=>$targets,'digest'=>$digest]+$order;
        $this->state['outbox']+=$targets;
        return $targets;
    }
}

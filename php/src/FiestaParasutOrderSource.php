<?php
declare(strict_types=1);
namespace Omnigo;

/** Read only canonical, company-scoped orders. Never construct a sale from a stock movement. */
final class FiestaParasutOrderSource
{
    private array $cards=[];
    private array $packages=[];

    public function __construct(private Database $db,private DeliveryCipher $cipher,private array $stock)
    {
        if(($stock['company']??null)!==4||empty($stock['rows']))throw new CommerceFailure('Fiesta ana deposu okunamadı.');
        foreach($stock['rows'] as $row)$this->cards[trim($row['sku'])][]=$row;
    }

    public static function key(string $source,string $ref):string
    {
        return hash('sha256','fiesta:4:'.$source.':'.$ref);
    }

    private static function timestamp(mixed $date):int
    {
        if(!is_string($date)||!preg_match('/^\d{4}-\d\d-\d\d[T ]\d\d:\d\d:\d\d/', $date))return 0;
        try{return (new \DateTimeImmutable($date,new \DateTimeZone('Europe/Istanbul')))->getTimestamp();}
        catch(\Throwable){return 0;}
    }

    /** Filter by source creation date as well as ingest time. Later imports never backfill old orders. */
    public function read(int $since,?string $only=null):array
    {
        $start=gmdate('Y-m-d',$since-86400);
        $channels=array_values(array_diff(FiestaParasutOrderFlow::CHANNELS,['website']));
        $in=implode(',',array_fill(0,count($channels),'?'));
        $rows=[];
        foreach(['recent_orders','records'] as $table){
            $recent=$table==='recent_orders';
            $select=$recent?'provider,external_id':'kind';
            $column=$recent?'provider':'kind';
            $values=$recent?$channels:array_map(static fn($c)=>'order_'.$c,$channels);
            $date=$this->db->mysql()?"JSON_UNQUOTE(JSON_EXTRACT(payload,'$.createdAt'))":"json_extract(payload,'$.createdAt')";
            $query=$this->db->run("SELECT $select,payload FROM $table WHERE company_id=4 AND $column IN ($in) AND updated>=? AND $date>=? ORDER BY id",[...$values,$start,$start]);
            while($row=$query->fetch()){
                $source=$recent?$row['provider']:substr($row['kind'],6);
                if(!in_array($source,$channels,true))continue;
                $order=json_decode($row['payload'],true,64,JSON_THROW_ON_ERROR);
                $ref=trim((string)($order['externalId']??''));
                if($ref===''||($recent&&$ref!==(string)$row['external_id']))continue;
                $key=self::key($source,$ref);
                if($only!==null&&$key!==$only)continue;
                $rows[$key]=[$source,$ref,$order];
            }
        }
        $sql='SELECT w.order_key,w.payload,w.created,w.status,w.total_cents FROM website_orders w JOIN website_projects p ON p.project_key=w.project_key WHERE p.company_id=4 AND w.project_key=? AND w.created>=?';
        foreach($this->db->all($sql,[FiestaWebOrders::PROJECT,$start]) as $web){
            $ref='OG-'.strtoupper($web['order_key']);
            $key=self::key('website',$ref);
            if($only!==null&&$key!==$only)continue;
            $p=$this->cipher->open(4,FiestaWebOrders::PROJECT.':'.$web['order_key'],$web['payload']);
            $b=$p['buyer']??[];
            if(isset($p['test_mode'])&&$p['test_mode']!=='0'&&$p['test_mode']!==0)continue;
            $state=$web['status']==='paid'&&in_array($p['stage']??'',['approved','preparing'],true)?'CONFIRMED':$web['status'];
            $rows[$key]=['website',$ref,['createdAt'=>$web['created'],'grossCents'=>(int)$web['total_cents'],
                'state'=>$state,'invoice'=>$p['invoice']??null,'test'=>!empty($p['demo'])||!empty($p['testMode'])||!empty($p['test'])||!empty($p['payment']['testMode']),
                'products'=>array_map(static fn($line)=>$line+['grossCents'=>($line['unitCents']??0)*($line['quantity']??0)],$p['lines']??[]),
                'billing'=>$p['billing']??['kind'=>'person','name'=>$b['name']??'','address'=>$b['address']??'','email'=>$b['email']??'','city'=>$b['city']??'','district'=>$b['district']??'']]];
        }
        $result=$eligible=$groups=[];
        foreach($rows as $key=>[$source,$ref,$o]){
            $created=self::timestamp($o['createdAt']??null);
            if($created<$since||$created>time()||!preg_match('~^[a-zA-Z0-9][a-zA-Z0-9._:/-]{0,89}$~D',$ref)||
                preg_match('~(?:^|[-._:/])(test|demo|deneme|prova)~i',$ref)||!empty($o['test'])||!empty($o['demo'])||!empty($o['testMode'])||
                !empty($o['isTest'])||($o['mode']??'live')!=='live')continue;
            $eligible[$key]=[$source,$ref,$created,$o];
            if(isset(MarketplaceCatalog::LABELS[$source]))$groups[$source][$ref]=$key;
        }
        $this->loadPackages($groups);
        foreach($eligible as $key=>[$source,$ref,$created,$o]){
            try{$result[$key]=$this->project($source,$ref,$created,$o);}
            catch(\Throwable){$result[$key]=['source'=>$source,'reference'=>$ref,'created'=>$created,'cancelled'=>false,'problem'=>'Kaynak sipariş ayrıntıları okunamadı.','lines'=>[],'total'=>0,'buyer'=>[]];}
        }
        uasort($result,static fn($a,$b)=>($b['cancelled']<=>$a['cancelled'])?:($a['created']<=>$b['created']));
        return $result;
    }

    /** Read each provider in batches while retaining split deliveries for a single external order. */
    private function loadPackages(array $groups):void
    {
        $this->packages=[];
        $repo=new DeliveryRepository($this->db,$this->cipher);
        foreach($groups as $source=>$keys){
            $provider=MarketplaceCatalog::LABELS[$source];
            $split=in_array($source,['n11','idefix','hepsiburada'],true);
            foreach(array_chunk($keys,80,true) as $batch){
                $args=[$provider];$terms=[];
                foreach($batch as $ref=>$key){
                    $terms[]='external_id=?';$args[]=(string)$ref;
                    if($split){
                        $terms[]="external_id LIKE ? ESCAPE '!'";
                        $args[]=strtr((string)$ref,['!'=>'!!','_'=>'!_','%'=>'!%']).':%';
                    }
                }
                $sql='SELECT * FROM delivery_orders WHERE company_id=4 AND provider=? AND ('.implode(' OR ',$terms).') ORDER BY id';
                foreach($this->db->all($sql,$args) as $r){
                    $external=(string)$r['external_id'];
                    $target=$batch[$external]??($split?($batch[explode(':',$external,2)[0]]??null):null);
                    if(!$target)continue;
                    try{
                        $value=PttavmIdentity::display($repo->decode($r));
                        if((string)($value['externalId']??'')!==$external||($value['provider']??null)!==$provider)
                            throw new CommerceFailure('Paket kaynağı uyuşmuyor.');
                        $details=$value['details']??[];
                        if(empty($details['superseded']))$this->packages[$target][]=$details;
                    }catch(\Throwable){$this->packages[$target][]=['unreadable'=>true];}
                }
            }
        }
    }

    public static function billing(array $data):array
    {
        $text=static fn($v)=>is_string($v)?trim((string)preg_replace('/\s+/u',' ',$v)):'';
        $kind=$data['kind']??match($data['customerType']??''){'Kurumsal'=>'company','Bireysel'=>'person',default=>''};
        $address=$data['invoiceAddress']??$data['address']??'';
        $parts=preg_split('/\s+V\.D\.:\s*/u',(string)$address,2);
        return ['kind'=>$text($kind),'name'=>$text($data['invoiceName']??$data['name']??''),'address'=>$text($parts[0]),
            'email'=>$text($data['invoiceEmail']??$data['email']??''),'city'=>$text($data['invoiceCity']??$data['city']??''),
            'district'=>$text($data['invoiceDistrict']??$data['district']??''),
            'tax'=>$kind==='company'?$text($data['taxNumber']??$data['tax']??''):'',
            'office'=>$kind==='company'?$text($data['taxOffice']??$data['office']??$parts[1]??''):''];
    }

    public static function validBuyer(array $b):bool
    {
        if(!in_array($b['kind']??null,['person','company'],true))return false;
        foreach(['name'=>200,'address'=>600,'email'=>160,'city'=>80,'district'=>80,'office'=>100] as $k=>$max)
            if(mb_strlen($b[$k])>$max||preg_match('/[*•\p{C}]/u',$b[$k]))return false;
        return mb_strlen($b['name'])>=2&&!preg_match('/^(test|demo|deneme|prova)\b/i',$b['name'])&&mb_strlen($b['address'])>=5&&
            (!$b['email']||filter_var($b['email'],FILTER_VALIDATE_EMAIL))&&
            ($b['kind']==='person'||(preg_match('/^\d{10,11}$/D',$b['tax'])&&mb_strlen($b['office'])>=2));
    }

    private function project(string $source,string $ref,int $created,array $o):array
    {
        $total=$o['grossCents']??0;
        $state=strtoupper(strtr((string)($o['state']??''),['ı'=>'I','İ'=>'I','ş'=>'S','Ş'=>'S','ç'=>'C','Ç'=>'C']));
        $cancelled=in_array($state,['CANCELLED','CANCELED','REFUSED','RETURNED','REFUNDED','IPTAL EDILDI','IADE EDILDI','UNSUPPLIED'],true)||
            ($total>0&&max($o['cancelCents']??0,$o['returnCents']??0)>=$total);
        $result=['source'=>$source,'reference'=>$ref,'created'=>$created,'total'=>$total,'cancelled'=>$cancelled,
            'date'=>gmdate('Y-m-d',$created+10800),'warehouse'=>$this->stock['warehouse'],'lines'=>[],'buyer'=>[]];
        if($cancelled)return $result;
        $packages=$this->packages[self::key($source,$ref)]??[];
        $label=MarketplaceCatalog::LABELS[$source]??'';
        $addresses=[];
        if(isset($o['billing']))$addresses[]=self::billing($o['billing']);
        $packageStates=[];
        foreach($packages as $p){
            if(!empty($p['unreadable']))return $result+['problem'=>'Teslimat paketi doğrulanamadı.'];
            $packageStates[]=(string)($p['status']??'');
            foreach($p['products']??[] as $item){
                if(!empty($item['cancelledQuantity'])||!empty($item['refundedQuantity'])||
                    in_array($item['status']??'',['Invoiced','Cancelled','UnSupplied','CANCELED','İptal edildi','Faturalandı'],true))
                    return $result+['problem'=>'Paket satırının iptal, iade veya fatura durumunu kontrol edin.'];
            }
            if(!empty($p['invoiceName'])||!empty($p['invoiceAddress'])){
                $fields=array_intersect_key($p,array_flip(['invoiceName','invoiceAddress','invoiceEmail','invoiceCity','invoiceDistrict','taxNumber','taxOffice','customerType']));
                $addresses[]=self::billing($fields);
            }
            if(!empty($p['invoiceNo'])||!empty($p['invoiceNumber'])||!empty($p['invoiced'])||
               in_array($p['shippingState']??'',['cancelled','returned','undelivered'],true))
                return $result+['problem'=>'Paketin iptal veya fatura durumunu kontrol edin.'];
            if(in_array($p['status']??'',['Invoiced','Cancelled','UnSupplied','CANCELED','İptal edildi','Faturalandı'],true))
                return $result+['problem'=>'Paketin durumu aktarıma uygun değil.'];
        }
        if($state==='AKTARILDI'&&$packageStates){
            $allowed=match($source){'n11'=>['Picking','Hazırlanıyor','Onaylandı'],'pazarama'=>['3','12','18'],default=>[]};
            if(!array_diff($packageStates,$allowed))$state='PICKING';
        }
        if(count(array_unique(array_map(CommerceTransport::json(...),$addresses)))>1)return $result+['problem'=>'Paketlerin fatura adresleri farklı.'];
        $result['buyer']=$addresses[0]??self::billing([]);
        $confirmed=match($source){
            'website'=>$state==='CONFIRMED',
            'omnigo'=>($o['confirmed']??false)===true&&in_array($state,['CONFIRMED','APPROVED'],true),
            default=>in_array($state,['CONFIRMED','APPROVED','ONAYLANDI','HAZIRLANIYOR','PICKING','PREPARING','READY_FOR_SHIPMENT','SHIPMENT_PICKING','SHIPMENT_READY','KARGOYA VERILECEK','SEVK BEKLIYOR','SEVKIYAT BEKLIYOR','UNSHIPPED','SHIPPING','STAGING'],true)||
                ($source==='pazarama'&&in_array($state,['3','12','18'],true))
        };
        if(!$confirmed||($o['confirmed']??true)!==true||($o['verified']??true)!==true||($o['paid']??true)!==true||
           !in_array(strtolower($o['paymentStatus']??'paid'),['paid','completed','captured'],true)||
           !empty($o['invoice'])||!empty($o['invoiceNumber'])||!empty($o['invoiced'])||!empty($o['cancelCents'])||!empty($o['returnCents'])||
           !in_array($o['currency']??'TRY',['TRY','TRL'],true))
            return $result+['problem'=>'Ödeme, sipariş onayı, iptal veya fatura durumu doğrulanamadı.'];
        $products=$o['products']??[];
        if(!is_int($total)||$total<=0||$total>999999999||!$products||count($products)>60)return $result+['problem'=>'Sipariş tutarı veya satır sayısı geçersiz.'];
        $codes=$label===''?[]:OrderSkuLines::match($label,$products,$packages);
        $sum=0;
        foreach($products as $i=>$line){
            $sku=trim((string)($codes[$i]??$line['sku']??''));
            $matches=$this->cards[$sku]??[];
            $qty=$line['quantity']??0;
            $gross=$line['grossCents']??(count($products)===1?$total:0);
            if($sku===''||count($matches)!==1||$matches[0]['reasons']||!$matches[0]['inWarehouse']||$matches[0]['archived'])
                return $result+['problem'=>'Ana depoda satışa uygun tek ürün bulunamadı. Kod '.mb_substr($sku,0,90)];
            $card=$matches[0];$vat=$card['vat'];
            if(!is_int($vat)||$vat<0||$vat>100||!is_int($qty)||$qty<=0||$qty>10000||!is_int($gross)||$gross<=0||$gross>$total||
                ($line['netQuantity']??$qty)!==$qty||!empty($line['cancelledQuantity'])||!empty($line['refundedQuantity'])||
                !empty($line['cancelCents'])||!empty($line['returnCents'])||in_array($line['shippingState']??'',['cancelled','returned','undelivered'],true))
                return $result+['problem'=>'KDV, adet, iade veya fiyat kontrolü gerekiyor.'];
            $den=(100+$vat)*$qty;
            $scaled=intdiv($gross*10000+intdiv($den,2),$den);
            if(intdiv($scaled*$den+5000,10000)!==$gross)return $result+['problem'=>'Birim fiyat kuruş düzeyinde uyuşmuyor.'];
            $result['lines'][]=['sku'=>$sku,'title'=>$card['title'],'id'=>$card['parasutId'],'quantity'=>$qty,'vat'=>$vat,'gross'=>$gross,
                'unit'=>intdiv($scaled,10000).'.'.str_pad((string)($scaled%10000),4,'0',STR_PAD_LEFT)];
            $sum+=$gross;
        }
        if($sum!==$total)return $result+['problem'=>'Kalemler ile sipariş tutarı farklı. Kargo ve indirimi kontrol edin.'];
        return $result;
    }
}

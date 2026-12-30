<?php
declare(strict_types=1);
namespace Omnigo;

/** Encrypted order ledger. The CLI cannot confirm fiscal issuance. */
final class FiestaParasutOrders
{
    private FiestaParasutOrderSource $source;
    private Database $db;
    private Database $portal;
    private ?FiestaParasutBilling $billing;
    private array $balances=[];
    private const CONTROL='activation';

    public function __construct(Database $db,private DeliveryCipher $cipher,private array $stock,
        private \Closure $offer,private string $lockFile,Database $ledger,?\Closure $document=null,
        private ?FiestaParasutStockSync $sync=null)
    {
        if($ledger->mysql()||$ledger===$db)throw new CommerceFailure('Fiesta sipariş deposu ayrılmalı.');
        $this->db=$ledger;$this->portal=$db;
        $this->billing=$document?new FiestaParasutBilling($document):null;
        $this->source=new FiestaParasutOrderSource($db,$cipher,$stock);
        foreach($stock['rows'] as $card)$this->balances[$card['parasutId']]=$card['available'];
    }

    public static function local(Database $db):self
    {
        if(!FiestaParasutCards::trial(4)||!FiestaPaytrPayouts::matches($db,4))throw new CommerceFailure('Fiesta erişimi doğrulanamadı.');
        $storage=dirname(__DIR__).'/storage';
        $path=$storage.'/fiesta-parasut-orders-v1.sqlite';
        if(!is_file($path)&&PHP_SAPI!=='cli')throw new CommerceFailure('Fiesta aktarımı henüz başlatılmadı.');
        $ledger=new Database(['dsn'=>'sqlite:'.$path]);
        $bridge=FiestaParasutBridge::connect($db,4,new CommerceTransport());
        return new self($db,new DeliveryCipher($storage.'/backup.key'),FiestaParasutInventory::local()->snapshot(),
            $bridge->offer(...),$storage.'/fiesta-orders.lock',$ledger,$bridge->document(...));
    }

    private function exclusive(\Closure $action):mixed
    {
        $lock=fopen($this->lockFile,'c');
        if(!$lock)throw new CommerceFailure('Sipariş kilidi açılamadı.');
        try{
            if(!flock($lock,LOCK_EX|LOCK_NB))throw new CommerceFailure('Sipariş aktarımı sürüyor. Biraz sonra yeniden deneyin.');
            return $action();
        }finally{fclose($lock);}
    }

    private function open(array $row):array
    {
        $job=$this->cipher->open(4,'fiesta-orders:'.$row['job_key'],$row['payload']);
        if($job['key']!==$row['job_key']||$job['version']!==(int)$row['version']||$job['state']!==$row['state'])
            throw new CommerceFailure('Sipariş kaydı doğrulanamadı.');
        return $job;
    }

    private function find(string $key):?array
    {
        $r=$this->db->one('SELECT * FROM fiesta_parasut_orders WHERE company_id=4 AND job_key=?',[$key]);
        return $r?$this->open($r):null;
    }

    private function save(array $job):array
    {
        $prior=$job['version']??0;
        $job['version']=$prior+1;
        $job['updated']=time();
        $sealed=$this->cipher->seal(4,'fiesta-orders:'.$job['key'],$job);
        $args=[$job['version'],$job['state'],$job['updated'],$sealed,$job['key']];
        if(!$prior)$this->db->run('INSERT INTO fiesta_parasut_orders(company_id,version,state,updated_at,payload,job_key) VALUES(4,?,?,?,?,?)',$args);
        elseif($this->db->run('UPDATE fiesta_parasut_orders SET version=?,state=?,updated_at=?,payload=? WHERE company_id=4 AND job_key=? AND version=?',[...$args,$prior])->rowCount()!==1)
            throw new CommerceFailure('Kayıt değişti. Yenileyin.');
        return $job;
    }

    private function fresh():bool
    {
        return $this->stock['time']>time()-9000&&$this->stock['time']<=time()+60;
    }

    /** The CLI is the only entry point that can initialize or dispatch an order. */
    public function run():array
    {
        if(PHP_SAPI!=='cli')throw new CommerceFailure('Sunucu görevi gerekiyor.');
        return $this->exclusive(function(){
            $this->db->run('CREATE TABLE IF NOT EXISTS fiesta_parasut_orders (
                company_id INTEGER NOT NULL,job_key VARCHAR(64) NOT NULL,version INTEGER NOT NULL,
                state VARCHAR(20) NOT NULL,updated_at BIGINT NOT NULL,payload TEXT NOT NULL,
                PRIMARY KEY(company_id,job_key))');
            $this->db->run('CREATE INDEX IF NOT EXISTS fiesta_orders_status ON fiesta_parasut_orders(company_id,state,updated_at)');
            $control=$this->find(self::CONTROL)??$this->save(['key'=>self::CONTROL,'state'=>'control','since'=>time()+1]);
            $since=$control['since'];
            $jobs=[];$held=[];$writes=0;$polls=0;
            $rows=$this->db->all("SELECT * FROM fiesta_parasut_orders WHERE company_id=4 AND state NOT IN ('control','manual','cancelled','issued') ORDER BY updated_at");
            foreach($rows as $row){
                $job=$this->open($row);$jobs[$job['key']]=$job;
                foreach($job['hold']??[] as $id=>$q)$held[$id]=($held[$id]??0)+$q;
            }
            $closed=array_fill_keys(array_column($this->db->all("SELECT job_key FROM fiesta_parasut_orders WHERE company_id=4 AND state IN ('cancelled','issued')"),'job_key'),true);
            $orders=$this->source->read($since);
            foreach($jobs as $key=>$job){
                if(isset($orders[$key])||isset($job['issueAttempt']))continue;
                if($job['state']!=='review'||$job['reason']!=='Kaynak sipariş bulunamadı.')
                    $this->save($this->review($job,'Kaynak sipariş bulunamadı.'));
            }
            foreach($orders as $key=>$order){
                if(isset($closed[$key]))continue;
                $job=$jobs[$key]??null;
                $original=$job;
                $job??=['key'=>$key,'state'=>'review','hold'=>[],'order'=>$order];
                $changed=$job['order']!==$order;
                if(isset($job['issueAttempt'])){
                    if($changed||!empty($order['cancelled'])){
                        $job['reason']='Kesim isteğinden sonra sipariş değişti. Belge ve iadeyi Paraşüt’te inceleyin.';
                        $job['state']='document_review';
                        if($job!==$original)$this->save($job);
                    }elseif($job['state']!=='document_review'&&$polls<2&&($job['next']??0)<=time()){
                        $polls++;
                        $job=$this->reconcile($job);
                        if(!$job['hold'])foreach($original['hold'] as $id=>$q)$held[$id]-=$q;
                        $this->save($job);
                    }
                    continue;
                }
                if($changed&&isset($job['attempted'])&&empty($order['cancelled'])){
                    $job=$this->review($job,'Aktarımdan sonra sipariş değişti. Paraşüt kaydını kontrol edin.');
                    if($job!==$original)$this->save($job);
                    continue;
                }
                if($changed){if(!isset($job['attempted']))unset($job['correction'],$job['editor']);$job['order']=$order;}
                $need=[];
                foreach($order['lines'] as $line)$need[$line['id']]=($need[$line['id']]??0)+$line['quantity'];
                if(!empty($order['cancelled'])){
                    foreach($job['hold'] as $id=>$q)$held[$id]-=$q;
                    $job=$this->review($job,isset($job['attempted'])?'Rezervasyon bırakıldı. Paraşüt’teki teklifi ayrıca kontrol edin.':'Rezervasyon bırakıldı.');
                    $job['state']='cancelled';$job['hold']=[];$this->save($job);
                    continue;
                }
                $reason=$order['problem']??'';
                if(!$reason&&!$this->fresh())$reason='Ana depo yenilemesi bekleniyor.';
                foreach($need as $id=>$qty){
                    if(!$reason&&($this->balances[$id]??0)-($held[$id]??0)+($job['hold'][$id]??0)<$qty)$reason='Ana depoda yeterli serbest stok yok.';
                }
                if(!$reason){
                    foreach($job['hold'] as $id=>$q)$held[$id]-=$q;
                    foreach($need as $id=>$q)$held[$id]=($held[$id]??0)+$q;
                    $job['hold']=$need;
                    if(!FiestaParasutOrderSource::validBuyer($job['correction']??$order['buyer']))$reason='Fatura alıcısı veya adresi eksik. Bilgileri tamamlayın.';
                }
                if($reason){
                    $job=$this->review($job,$reason);
                    if($job!==$original)$this->save($job);
                    continue;
                }
                if(isset($job['offer'])){
                    if($job['state']==='review'){$job['state']='offered';$job['reason']='';$this->save($job);}
                    continue;
                }
                if(!empty($job['blocked'])||($job['next']??0)>time())continue;
                if($writes>=3){
                    $job['state']='queued';$job['reason']='Aktarım sırası bekleniyor.';
                    if($original!==$job)$this->save($job);
                    continue;
                }
                $job['state']='sending';$job['reason']='';$job['attempted']=($job['attempted']??0)+1;
                $job['next']=time()+150;
                $job=$this->save($job);
                try{
                    $this->checkSource($job,$since);
                    $writes++;
                    $job['offer']=($this->offer)($this->payload($job),null);
                    $job['state']='offered';
                }catch(\Throwable $e){
                    $job['state']='review';
                    $job['blocked']=$job['attempted']>=6||($e instanceof CommerceFailure&&!$e->retry&&$e->status>0);
                    $job['next']=time()+min(3600,60*(2**min(6,$job['attempted'])));
                    $job['reason']=($e instanceof CommerceFailure?$e->getMessage():'Teklifin sonucu doğrulanamadı.').
                        ($job['blocked']?' Yönetici kontrolü gerekiyor.':' Aynı anahtarla tekrar kontrol edilecek.');
                }
                $this->save($job);
            }
            $control['checked']=time();$this->save($control);
            $counts=$this->db->all("SELECT state,COUNT(*) n FROM fiesta_parasut_orders WHERE company_id=4 AND state<>'control' GROUP BY state");
            return ['since'=>$since,'checked'=>$control['checked'],'counts'=>array_column($counts,'n','state'),'requests'=>$writes,'fresh'=>$this->fresh()];
        });
    }

    private function review(array $job,string $reason):array
    {
        if(isset($job['approval'])){$job['priorApprovals'][]=$job['approval'];unset($job['approval']);}
        unset($job['fiscal']);
        $job['state']='review';$job['reason']=$reason;
        return $job;
    }

    private function checkSource(array $job,int $since):void
    {
        $key=$job['key'];
        if(!$this->fresh()||($this->source->read($since,$key)[$key]??null)!==$job['order']||!$job['hold']||
           !empty($job['order']['cancelled'])||isset($job['order']['problem']))throw new CommerceFailure('Sipariş veya stok değişti. Yenileyin.',false,0,422);
    }

    private function payload(array $job):array
    {
        $o=$job['order'];
        $lines=array_map(static fn($v)=>array_intersect_key($v,array_flip(['id','quantity','vat','unit','gross'])),$o['lines']);
        return ['confirmed'=>true,'live'=>true,'key'=>CommerceInvoice::uuid($job['key']),'source'=>$o['source'],'reference'=>$o['reference'],
            'date'=>$o['date'],'total'=>$o['total'],'buyer'=>$job['correction']??$o['buyer'],'lines'=>$lines];
    }

    private function reserved(?string $exclude=null):array
    {
        $held=[];
        $rows=$this->db->all("SELECT * FROM fiesta_parasut_orders WHERE company_id=4 AND state NOT IN ('control','manual','cancelled','issued','syncing')");
        foreach($rows as $row){
            if($row['job_key']===$exclude)continue;
            foreach($this->open($row)['hold']??[] as $id=>$qty)$held[$id]=($held[$id]??0)+$qty;
        }
        return $held;
    }

    private function documentStep(array $job,int $user,array $input,int $since):array
    {
        if(!$this->billing||!isset($job['approval'],$job['offer'])||$job['order']['source']==='manual')
            throw new CommerceFailure('Onaylı satış teklifi gerekiyor.');
        $this->checkSource($job,$since);
        $payload=$this->payload($job);
        if($input['step']==='refresh'&&isset($job['issueAttempt'])&&in_array($job['state'],['document_review','document_pending','stock_waiting'],true))
            return $this->reconcile($job);
        if($job['state']!=='approved'||isset($job['issueAttempt']))throw new CommerceFailure('Kesim için uygun durumda değil.');
        if($input['step']==='reopen'){
            $job['priorApprovals'][]=$job['approval'];unset($job['approval'],$job['fiscal']);
            $job['state']='offered';
            return $job;
        }
        $held=$this->reserved();
        if($input['step']==='prepare'){
            $job=$this->billing->prepare($job,$payload,$user,$input,$held);
            $this->checkSource($job,$since);
            return $job;
        }
        if($input['step']!=='issue')throw new CommerceFailure('Geçersiz belge adımı.');
        return $this->billing->issue($job,$payload,$user,$input,$held,$this->save(...));
    }

    private function reconcile(array $job):array
    {
        if(!$this->billing)throw new CommerceFailure('Belge bağlantısı yok.');
        if(!in_array($job['state'],['stock_waiting','syncing'],true)){
            $job=$this->billing->poll($job,$this->payload($job));
            if($job['state']!=='stock_waiting')return $job;
        }
        $job['next']=time()+90;
        if(!$this->fresh()||$this->stock['time']<=$job['issueAttempt'])return $job;
        $f=$job['fiscal'];
        foreach($f['balances'] as $id=>$amount)if(($this->balances[$id]??null)!==$amount){
            $job['reason']='Ana depo ile onaylı hareketin kalan adedi farklı. Stok gönderimi durdu.';
            return $job;
        }
        $sync=$this->sync??FiestaParasutStockSync::local($this->portal,$job['issueAttempt']);
        $other=$this->reserved($job['key']);
        try{$targets=$sync->targets($this->stock['rows'],$f['balances'],$other,$f['invoice']);}
        catch(\Throwable){$job['reason']='İlan ve rezervasyonlar yeniden doğrulanacak.';return $job;}
        if(!isset($job['sync'])){
            $job['sync']=['enabled'=>$sync->enabled(),'targets'=>$targets,'at'=>time()];
            $job['hold']=[];
        }
        if(!$job['sync']['enabled']){
            $job['state']='issued';$job['reason']='Fatura ve ana depo doğrulandı. Pazaryeri planı kaydedildi. Gönderim kapalı.';
            return $job;
        }
        $job['state']='syncing';$job['reason']='Pazaryeri sonuçları bekleniyor.';
        if(!$sync->enabled())return $job;
        $job=$this->save($job);
        $deadline=time()+12;
        foreach($job['sync']['targets'] as $i=>$target){
            if(time()>=$deadline)break;
            if(!in_array($target['state'],['ready','sending','accepted'],true))continue;
            if($target['state']==='ready'&&($target!==($targets[$i]??null)||time()-$job['sync']['at']>900)){
                $job['sync']['targets'][$i]['state']='blocked';
                continue;
            }
            $result=$sync->advance($target,function(array $sent)use(&$job,$i){
                $job['sync']['targets'][$i]=$sent;
                $job=$this->save($job);
            },$deadline);
            $job['sync']['targets'][$i]=$result;
            $job=$this->save($job);
        }
        if(!array_intersect(['ready','sending','accepted'],array_column($job['sync']['targets'],'state'))){
            $job['state']='issued';$job['reason']='Belge doğrulandı. Kanal sonuçlarını inceleyin.';
        }
        return $job;
    }

    private function visible(array $job):array
    {
        unset($job['fiscal']['proof']);
        if(isset($job['sync']))foreach($job['sync']['targets'] as $i=>$target)
            $job['sync']['targets'][$i]=array_intersect_key($target,array_flip(['provider','sku','quantity','from','state']));
        return ['job'=>$job];
    }


    private function listing(array $input,array $control):array
    {
        $state=$input['filter']??'';
        if(!in_array($state,['','offered','approved','review','cancelled','manual','queued','sending','document_pending','document_review','stock_waiting','issued','syncing'],true))throw new CommerceFailure('Durum geçersiz.');
        $groups=$this->db->all("SELECT state,COUNT(*) n FROM fiesta_parasut_orders WHERE company_id=4 AND state<>'control' GROUP BY state");
        $counts=array_map('intval',array_column($groups,'n','state'));
        $total=$state===''?array_sum($counts):($counts[$state]??0);
        $page=max(0,min((int)($input['page']??0),(int)ceil($total/20)-1));
        $where=$state===''?"state<>'control'":'state=?';
        $rows=$this->db->all("SELECT * FROM fiesta_parasut_orders WHERE company_id=4 AND $where ORDER BY updated_at DESC,job_key LIMIT 20 OFFSET ".($page*20),$state===''?[]:[$state]);
        $items=[];
        foreach($rows as $row){
            $j=$this->open($row);$o=$j['order'];
            $items[]=['key'=>$j['key'],'state'=>$j['state'],'reference'=>$o['reference'],'source'=>$o['source'],'total'=>$o['total'],'at'=>$o['created'],'offer'=>$j['offer']??null];
        }
        return ['items'=>$items,'counts'=>$counts,'total'=>$total,'page'=>$page,'since'=>$control['since'],'checked'=>$control['checked']??0,
            'fresh'=>$this->fresh(),'channels'=>MarketplaceCatalog::LABELS+['omnigo'=>'Omnigo','website'=>'Fiesta Web','manual'=>'Manuel']];
    }

    public function handle(int $user,array $input):array
    {
        $step=$input['step']??'list';
        $control=$this->find(self::CONTROL);
        if(!$control||$user<1)throw new CommerceFailure('Aktarım henüz başlatılmadı.');
        if($step==='list')return $this->listing($input,$control);
        if($step==='catalog'){
            $options=[];
            foreach($this->stock['rows'] as $row)if($row['inWarehouse']&&!$row['archived']&&is_int($row['vat'])){
                $options[]=['id'=>$row['parasutId'],'sku'=>$row['sku'],'title'=>$row['title'],'vat'=>$row['vat'],'price'=>$this->stock['prices'][$row['key']]['saleCents']??null];
            }
            return ['items'=>$options];
        }
        if($step==='draft')return $this->manual($user,$input);
        $key=$input['key']??'';
        if(!is_string($key)||!preg_match('/^[a-f0-9]{64}$/D',$key))throw new CommerceFailure('Sipariş seçin.');
        $job=$this->find($key);
        if(!$job)throw new CommerceFailure('Sipariş bulunamadı.');
        if($step==='detail')return $this->visible($job);
        return $this->exclusive(function()use($key,$user,$step,$input,$control){
            $j=$this->find($key);
            if(!$j||($input['version']??null)!==$j['version']||($input['confirm']??null)!==true)
                throw new CommerceFailure('Onay veya kayıt sürümü geçersiz. Yenileyin.');
            if(in_array($step,['prepare','issue','refresh','reopen'],true)){
                $j=$this->documentStep($j,$user,$input,$control['since']);
            }elseif($step==='approve'&&$j['state']==='offered'&&isset($j['offer'])&&in_array($input['type']??null,['e_invoice','e_archive'],true)){
                $this->checkSource($j,$control['since']);
                $id=($this->offer)($this->payload($j),$j['offer']);
                if($id!==$j['offer'])throw new CommerceFailure('Satış teklifi değişti.');
                $this->checkSource($j,$control['since']);
                $j['approval']=['by'=>$user,'at'=>time(),'type'=>$input['type'],'offer'=>$id];
                $j['state']='approved';
            }elseif($step==='billing'&&$j['state']==='review'&&!isset($j['attempted'])&&!isset($j['order']['problem'])&&$j['hold']){
                $this->checkSource($j,$control['since']);
                $buyer=FiestaParasutOrderSource::billing((array)($input['buyer']??[]));
                if(!FiestaParasutOrderSource::validBuyer($buyer))throw new CommerceFailure('Fatura adresini, adı ve vergi bilgilerini kontrol edin.');
                $j['correction']=$buyer;$j['editor']=['by'=>$user,'at'=>time()];$j['state']='queued';$j['reason']='';
            }elseif($step==='retry'&&$j['state']==='review'&&!empty($j['blocked'])&&!isset($j['offer'])){
                $this->checkSource($j,$control['since']);
                $j['blocked']=false;$j['next']=0;$j['state']='queued';$j['reason']='';$j['retryBy']=$user;
            }else throw new CommerceFailure('Bu adım için sipariş uygun değil.');
            return $this->visible($this->save($j));
        });
    }

    /** Manual documents are stored separately. They never enter the provider queue. */
    private function manual(int $user,array $input):array
    {
        $buyer=FiestaParasutOrderSource::billing((array)($input['buyer']??[]));
        $lines=$input['lines']??null;
        $date=$input['date']??'';$due=$input['due']??'';
        foreach([$date,$due] as $v)if(!is_string($v)||!preg_match('/^\d{4}-\d\d-\d\d$/D',$v)||!checkdate((int)substr($v,5,2),(int)substr($v,8,2),(int)substr($v,0,4)))throw new CommerceFailure('Belge tarihini kontrol edin.');
        if($due<$date||!FiestaParasutOrderSource::validBuyer($buyer)||!is_array($lines)||!$lines||count($lines)>40||
            !in_array($input['type']??null,['e_invoice','e_archive'],true))throw new CommerceFailure('Alıcı, tarih ve ürün bilgilerini kontrol edin.');
        $items=[];$total=0;$cards=array_column($this->stock['rows'],null,'parasutId');
        foreach($lines as $line){
            $card=$cards[$line['id']??'']??null;
            $qty=$line['quantity']??0;$price=$line['price']??0;$discount=$line['discount']??0;
            if(!$card||!$card['inWarehouse']||$card['archived']||!is_int($card['vat'])||$card['vat']<0||$card['vat']>100||
               !is_int($qty)||$qty<1||$qty>10000||!is_int($price)||$price<1||$price>999999999||!is_int($discount)||$discount<0||$discount>=100)
                throw new CommerceFailure('Ürün, adet, fiyat ve indirim geçerli olmalı.');
            $net=intdiv($price*$qty*(100-$discount)+50,100);
            $gross=$net+intdiv($net*$card['vat']+50,100);
            $total+=$gross;
            if(!$gross||$total>999999999)throw new CommerceFailure('Taslak toplamını kontrol edin.');
            $items[]=['sku'=>$card['sku'],'id'=>$card['parasutId'],'title'=>$card['title'],'quantity'=>$qty,'vat'=>$card['vat'],'gross'=>$gross,
                'price'=>$price,'discount'=>$discount,'net'=>$net];
        }
        $draft=null;
        if(isset($input['key'])){
            if(!is_string($input['key'])||!preg_match('/^[a-f0-9]{64}$/D',$input['key']))throw new CommerceFailure('Taslak geçersiz.');
            $draft=$this->find($input['key']);
            if(!$draft||$draft['state']!=='manual'||($input['version']??null)!==$draft['version'])throw new CommerceFailure('Taslak değişti. Yeniden açın.');
        }
        $key=$draft['key']??hash('sha256','local:'.random_bytes(32));
        $order=['reference'=>'TS-'.strtoupper(substr($key,0,10)),'source'=>'manual','created'=>$draft['order']['created']??time(),'date'=>$date,'due'=>$due,'type'=>$input['type'],
            'buyer'=>$buyer,'lines'=>$items,'total'=>$total,'note'=>mb_substr(trim((string)($input['note']??'')),0,500)];
        return ['job'=>$this->save(['key'=>$key,'order'=>$order,'state'=>'manual','author'=>$user,'version'=>$draft['version']??0])];
    }
}

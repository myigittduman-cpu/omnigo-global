<?php
declare(strict_types=1);
namespace Omnigo;

/** Explicit backfill of verified dated payouts. Marketplace transfer status never approves a bank receipt. */
final class HistoricalPayoutImport
{
    private const KEY='historical_payout_im';
    private const LEGACY_KEY='historical_payout_import';
    public function __construct(private Database $db){}
    public static function candidates(array $tasks,string $from,string $to):array
    {
        Validation::date($from);Validation::date($to);$groups=[];$seen=[];
        foreach($tasks as $task){
            if(($task['state']??'')!=='complete')continue;
            $provider=$task['provider'];$company=$task['company'];
            $channel=CustomerMarketplaces::PROVIDERS[$provider]??null;
            if(!$channel||!is_int($company)||$company<1)Http::fail(400,'Hakediş kaynağı geçersiz.');
            foreach($task['entries'] as $entry){
                $identity=$company.':'.$provider.':'.$entry['key'];
                if(isset($seen[$identity])){if($seen[$identity]!==$entry)Http::fail(409,'Hakediş sayfaları tutarsız.');continue;}$seen[$identity]=$entry;
                $date=$entry['expectedDate'];if($date===''||$date<$from||$date>$to)continue;Validation::date($date);
                if(!is_int($entry['netCents'])||!in_array($entry['state'],['pending','sent','estimated'],true))Http::fail(400,'Hakediş tutarı geçersiz.');
                if($entry['state']==='estimated')continue;
                $key=$company.':'.$provider.':'.$date;
                $groups[$key]??=['company'=>$company,'provider'=>$provider,'channel'=>$channel,'date'=>$date,'sent'=>0,'pending'=>0,'hasSent'=>false];
                $groups[$key][$entry['state']]+=$entry['netCents'];
                if($entry['state']==='sent')$groups[$key]['hasSent']=true;
            }
        }
        $result=[];
        foreach($groups as $row){
            $amount=$row[$row['hasSent']?'sent':'pending'];if($amount<=0)continue;
            $result[]=['company'=>$row['company'],'provider'=>$row['provider'],'channel'=>$row['channel'],'date'=>$row['date'],'amountCents'=>$amount,'marketplaceSent'=>$row['hasSent']];
        }
        return $result;
    }
    public function apply(array $actor,int $company,array $candidates):array
    {
        Security::admin($actor);
        return TransactionRetry::run($this->db,function()use($actor,$company,$candidates){
            if(!$this->db->one('SELECT id FROM companies WHERE id=?'.$this->db->lock(),[$company]))Http::fail(404,'Mağaza bulunamadı.');
            $finance=new FinanceStore($this->db);
            $before=$finance->state($company,self::KEY);
            $legacy=$finance->state($company,self::LEGACY_KEY);
            $registry=json_decode($before['payload']??'{}',true,32,JSON_THROW_ON_ERROR)
                + json_decode($legacy['payload']??'{}',true,32,JSON_THROW_ON_ERROR);
            $repo=new Repository($this->db);$payments=$repo->records($company,'payments',$actor);$channels=array_column($repo->records($company,'channels',$actor),'name');
            $deleted=[];foreach($this->db->all("SELECT before_value FROM audit WHERE company_id=? AND action='Hakediş silindi'",[$company])as$event){$p=json_decode($event['before_value']??'{}',true);if(isset($p['channel'],$p['expectedDate']))$deleted[$p['channel'].':'.$p['expectedDate']]=true;}
            $reviewDates=[];
            if(UpcomingPayoutReviewStore::available($this->db))foreach($this->db->all('SELECT channel,payment_date FROM upcoming_payout_reviews WHERE company_id=?',[$company])as$r)$reviewDates[$r['channel'].':'.$r['payment_date']]=true;
            $result=['created'=>[],'preserved'=>[]];$changed=false;
            foreach($candidates as $candidate){
                if(($candidate['company']??null)!==$company||!is_string($candidate['provider']??null)||(CustomerMarketplaces::PROVIDERS[$candidate['provider']]??null)!==($candidate['channel']??null)||!in_array($candidate['channel'],$channels,true))Http::fail(403,'Hakediş mağaza kapsamı geçersiz.');
                $date=Validation::date($candidate['date']??null);$amount=Validation::integer($candidate['amountCents']??null);
                if($amount<1||$date>(new \DateTimeImmutable('today',new \DateTimeZone('Europe/Istanbul')))->format('Y-m-d'))Http::fail(400,'Geçmiş dönem için pozitif hakediş bekleniyor.');
                $dayKey=$candidate['channel'].':'.$date;$key=hash('sha256',$company.':'.$candidate['provider'].':'.$date);
                $existing=array_filter($payments,fn($p)=>$p['channel']===$candidate['channel']&&$p['expectedDate']===$date);
                if(isset($registry[$key])||$existing||isset($deleted[$dayKey])||isset($reviewDates[$dayKey])){$result['preserved'][]=$dayKey;continue;}
                $period=PaymentPeriods::containing('',$date);
                $value=Validation::record('payments',['channel'=>$candidate['channel'],'expectedDate'=>$date,'expectedCents'=>$amount,'status'=>'pending','source'=>'Geçmiş dönem pazaryeri teyidi','verification'=>'confirmed','verificationSource'=>'Pazaryeri API · '.gmdate('Y-m-d'),
                    'periodStart'=>$period['start'],'periodEnd'=>$period['end'],'notes'=>'Banka onayı bekleniyor. Pazaryeri bildirimi otomatik ödeme onayı değildir.']);
                $payload=json_encode($value,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);$at=gmdate('c');
                $this->db->run("INSERT INTO records(company_id,kind,payload,updated) VALUES(?,'payments',?,?)",[$company,$payload,$at]);$id=$this->db->insertId();
                $this->db->run('INSERT INTO audit(user_id,company_id,action,record_id,before_value,after_value,created) VALUES(?,?,?,?,NULL,?,?)',[$actor['id'],$company,'Geçmiş hakediş onay bekliyor olarak eklendi',$id,$payload,$at]);
                $registry[$key]=['recordId'=>$id,'date'=>$date,'amountCents'=>$amount,'checkedAt'=>$at];$changed=true;
                $payments[]=[...$value,'id'=>$id];$result['created'][]=$id;
            }
            if($changed)$finance->writeState($company,self::KEY,$registry,$before);
            return $result;
        });
    }
}

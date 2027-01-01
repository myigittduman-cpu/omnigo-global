<?php
declare(strict_types=1);
namespace Omnigo;

use DateTimeImmutable;
use DateTimeZone;

/** Company-local, versioned order references. Never write operational orders or settlement feeds. */
final class ManualClosingEntries
{
    private const KEY='manual_closing';
    private const OPS='manual_closing_ops';
    private const MAX_CENTS=100000000000;
    private const UUID='/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/D';

    public function __construct(private Database $db) {}

    public static function normalizeOrderNumber(mixed $value):?string
    {
        if(!is_string($value))return null;
        $number=strtoupper(trim($value," \t\n\r\v\f"));
        return preg_match('~\A[A-Z0-9._/-]{1,80}\z~',$number)&&preg_match('/[A-Z0-9]/',$number)?$number:null;
    }

    /** Internal read only. Do not forward the ledger or administrative notes to a customer. */
    public function entries(int $company,string $from,string $to):array
    {
        if($company<1||!self::day($from)||!self::day($to)||$from>$to)Http::fail(400,'Mağaza ve tarih aralığını kontrol edin.');
        if($to<SalesPolicy::START)return [];
        try{
            $stored=(new FinanceStore($this->db))->state($company,self::KEY);
            $rows=[];
            foreach(self::decode($stored) as $id=>$entry){
                if($entry['date']<$from||$entry['date']>$to)continue;
                $rows[]=['entryId'=>$id,'revision'=>$entry['revision']??1]+array_intersect_key($entry,['month'=>true,'date'=>true,'channel'=>true,'orderNumber'=>true,
                    'amountCents'=>true,'note'=>true,'createdAt'=>true]);
            }
            usort($rows,static fn(array $a,array $b):int=>$b['createdAt']<=>$a['createdAt']);
            return $rows;
        }catch(\PDOException $error){
            // Older installations without the optional finance store must keep read-only reports working.
            if(($this->db->mysql()&&(int)($error->errorInfo[1]??0)===1146)
                ||(!$this->db->mysql()&&str_contains($error->getMessage(),'no such table: finance_sync')))return [];
            self::unavailable($error);
        }catch(\Throwable $error){
            self::unavailable($error);
        }
    }

    public function save(array $user,int $company,array $data,?DateTimeImmutable $now=null):array
    {
        Security::admin($user);
        if(!empty($user['websiteOnly'])||(int)($user['id']??0)<1||
            (isset($user['company_id'])&&(int)$user['company_id']!==$company))Http::fail(403,'Bu mağazaya erişemezsiniz.');
        if($company<1||($data['companyId']??null)!==$company)Http::fail(400,'Mağazayı kontrol edin.');
        $clock=($now??new DateTimeImmutable())->setTimezone(new DateTimeZone('Europe/Istanbul'));
        $month=$data['month']??null;
        if(!is_string($month)||$month.'-01'<SalesPolicy::START)Http::fail(400,'Ocak 2027 veya sonrasını seçin.');
        [, $date]=MonthlyClosingReport::range($month,$clock);
        $action=array_key_exists('action',$data)?$data['action']:'create';
        if(!in_array($action,['create','update','delete'],true))Http::fail(400,'Geçersiz kayıt işlemi.');
        $request=self::identifier($data['requestId']??null);
        $entryId=$request;
        $revision=0;
        if($action==='create'){
            if(array_key_exists('entryId',$data)||array_key_exists('revision',$data))Http::fail(400,'Yeni kayıt bilgilerini kontrol edin.');
        }else{
            $entryId=self::identifier($data['entryId']??null);
            $revision=$data['revision']??null;
            if(!is_int($revision)||$revision<1||$entryId===$request)Http::fail(400,'Kayıt bilgilerini kontrol edin.');
            if($action==='delete'&&($data['confirmed']??null)!==true)Http::fail(400,'Silme işlemini onaylayın.');
        }
        $actor=(int)$user['id'];
        $fields=$action==='delete'?[]:self::fields($data);
        $signature=self::signature($action,$entryId,$revision,$actor,$month,$fields);
        try{
            return TransactionRetry::run($this->db,function()use($user,$company,$month,$clock,$date,$fields,$request,
                $entryId,$actor,$revision,$action,$signature){
                if(!$this->db->one('SELECT id FROM companies WHERE id=?'.$this->db->lock(),[$company]))Http::fail(404,'Mağaza bulunamadı.');
                $store=new FinanceStore($this->db);
                $stored=$store->state($company,self::KEY);
                $ledger=self::decode($stored);
                $operations=$store->state($company,self::OPS);
                $receipts=self::receipts($operations);
                $previous=$ledger[$entryId]??null;
                // Keep retries safe even for records created before receipts were introduced.
                if($previous!==null&&!isset($receipts[$entryId])){
                    $receipts[$entryId]=self::signature('create',$entryId,0,$previous['actor'],$previous['month'],$previous);
                }
                if(isset($receipts[$request])||isset($ledger[$request])){
                    if(($receipts[$request]??null)!==$signature)Http::fail(409,'İşlem kimliği başka bir kayıt için kullanıldı. Raporu yenileyin.');
                    return ['ok'=>true];
                }
                if($action!=='create'&&(!$previous||$previous['month']!==$month||($previous['revision']??1)!==$revision)){
                    Http::fail(409,'Kayıt değişmiş veya silinmiş. Raporu yenileyip tekrar kontrol edin.');
                }
                if($action==='delete'){
                    unset($ledger[$entryId]);
                }else{
                    $entry=$fields+['month'=>$month,'actor'=>$previous['actor']??$actor,'revision'=>$revision+1,
                        'date'=>$previous['date']??$date,'createdAt'=>$previous['createdAt']??$clock->format(DATE_ATOM)];
                    $this->validateTarget($user,$company,$clock,$entryId,$entry,$ledger,$date);
                    $ledger[$entryId]=$entry;
                }
                $receipts[$request]=$signature;
                $store->writeState($company,self::KEY,$ledger,$stored);
                $store->writeState($company,self::OPS,$receipts,$operations);
                $label=match($action){
                    'create'=>'Omnigo iptali eklendi','update'=>'Omnigo iptali düzenlendi','delete'=>'Omnigo iptali silindi',
                };
                $audit=static fn(?array $row):?string=>$row===null?null:json_encode([
                    'requestId'=>$request,'entryId'=>$entryId,'month'=>$month,'revision'=>$row['revision']??1,
                    'channel'=>$row['channel'],'amountCents'=>$row['amountCents']],JSON_THROW_ON_ERROR);
                $this->db->run('INSERT INTO audit(user_id,company_id,action,before_value,after_value,created) VALUES(?,?,?,?,?,?)',[
                    $actor,$company,$label,$audit($previous),$audit($ledger[$entryId]??null),gmdate('c',$clock->getTimestamp())]);
                return ['ok'=>true];
            });
        }catch(HttpError $error){
            throw $error;
        }catch(\Throwable $error){
            self::unavailable($error);
        }
    }

    private static function identifier(mixed $value):string
    {
        $id=is_string($value)?strtolower($value):'';
        if(!preg_match(self::UUID,$id))Http::fail(400,'İşlem kimliği geçersiz.');
        return $id;
    }

    private static function fields(array $data):array
    {
        $channel=$data['channel']??null;
        if(!is_string($channel)||trim($channel)===''||strlen($channel)>160)Http::fail(400,'Pazaryerini seçin.');
        $orderNumber=self::normalizeOrderNumber($data['orderNumber']??null);
        if($orderNumber===null)Http::fail(400,'1 ile 80 karakter arasında geçerli bir sipariş numarası girin.');
        $amountCents=$data['amountCents']??null;
        if(!is_int($amountCents)||$amountCents<1||$amountCents>self::MAX_CENTS)Http::fail(400,'Geçerli, pozitif bir tutar girin.');
        $note=is_string($data['note']??null)?preg_replace('/^\s+|\s+$/u','',$data['note']):null;
        if(!is_string($note)||!preg_match('/\A.{1,500}\z/su',$note)||!preg_match('/[^\s\p{Cf}]/u',$note)
            ||preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/',$note))Http::fail(400,'1 ile 500 karakter arasında açıklama girin.');
        return compact('channel','orderNumber','amountCents','note');
    }

    private function validateTarget(array $user,int $company,DateTimeImmutable $clock,string $entryId,array $entry,array $ledger,string $date):void
    {
        $month=$entry['month'];
        $prior=0;
        foreach($ledger as $id=>$row){
            if($row['month']!==$month||$row['channel']!==$entry['channel'])continue;
            if($id!==$entryId&&($row['orderNumber']??null)===$entry['orderNumber'])
                Http::fail(409,'Bu sipariş numarası seçilen ay ve pazaryeri için zaten kaydedildi.');
            $prior+=$row['amountCents'];
        }
        $report=(new AdminMonthClosing($this->db))->report($user,$company,$month,true,$clock);
        $matches=array_values(array_filter($report['rows'],static fn(array $row):bool=>$row['channel']===$entry['channel']));
        if(count($matches)!==1)Http::fail(400,'Bu mağazanın raporundaki bir pazaryerini seçin.');
        $market=$matches[0];
        foreach(['orders','gross','returned','customer','panel','revenue'] as $field){
            if(!is_int($market[$field]??null))Http::fail(409,'Pazaryeri tutarları henüz doğrulanamadı.');
        }
        if($market['panel']!==$prior)Http::fail(409,'Omnigo iptal toplamı doğrulanamadı. Raporu yenileyin.');
        if(isset(MarketplaceSalesSummary::REPORT_PROVIDERS[$entry['channel']])){
            $preview=new ManualSalesTotals([$entry],$this->db,$company);
            $preview->missing($entry['channel'],$month.'-01',$date);
        }
    }

    private static function signature(string $action,string $id,int $revision,int $actor,string $month,array $fields):string
    {
        return hash('sha256',json_encode([$action,$id,$revision,$actor,$month,$fields['channel']??null,
            $fields['orderNumber']??null,$fields['amountCents']??null,$fields['note']??null],JSON_THROW_ON_ERROR));
    }

    private static function receipts(?array $stored):array
    {
        if($stored===null)return [];
        $receipts=json_decode($stored['payload'],true,4,JSON_THROW_ON_ERROR);
        if(!is_array($receipts))throw new \UnexpectedValueException('Invalid closing receipts');
        foreach($receipts as $id=>$value){
            if(!is_string($id)||!preg_match(self::UUID,$id)||!is_string($value)||!preg_match('/^[a-f0-9]{64}$/D',$value))
                throw new \UnexpectedValueException('Invalid closing receipt');
        }
        return $receipts;
    }

    private static function day(string $value):bool
    {
        return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D',$value,$parts)===1
            &&checkdate((int)$parts[2],(int)$parts[3],(int)$parts[1]);
    }

    private static function decode(?array $stored):array
    {
        if($stored===null)return [];
        $rows=json_decode($stored['payload'],true,8,JSON_THROW_ON_ERROR);
        if(!is_array($rows))throw new \UnexpectedValueException('Invalid closing ledger');
        foreach($rows as $id=>$row){
            if(!is_string($id)||!preg_match(self::UUID,$id)||!is_array($row)
                ||(array_key_exists('revision',$row)&&(!is_int($row['revision'])||$row['revision']<1))
                ||!is_int($row['actor']??null)||!is_string($row['channel']??null)||!is_string($row['note']??null)
                ||!is_int($row['amountCents']??null)||$row['amountCents']<1||$row['amountCents']>self::MAX_CENTS
                ||!self::day($row['date']??'')||$row['date']<SalesPolicy::START||($row['month']??null)!==substr($row['date'],0,7)
                ||!is_string($row['createdAt']??null)||DateTimeImmutable::createFromFormat(DATE_ATOM,$row['createdAt'])===false)
                throw new \UnexpectedValueException('Invalid closing entry');
            // Older entries have no order reference. Never synthesize one from free text.
            if(isset($row['orderNumber'])){
                $number=self::normalizeOrderNumber($row['orderNumber']);
                if($number===null)throw new \UnexpectedValueException('Invalid closing order number');
                $rows[$id]['orderNumber']=$number;
            }
        }
        return $rows;
    }

    private static function unavailable(\Throwable $error):never
    {
        error_log('Manual closing storage unavailable ('.get_class($error).')');
        Http::fail(503,'Omnigo iptal kayıtlarına şu anda erişilemiyor. Lütfen tekrar deneyin.');
    }
}

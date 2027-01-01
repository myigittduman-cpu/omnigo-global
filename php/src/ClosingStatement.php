<?php
declare(strict_types=1);
namespace Omnigo;

/** A period-specific sales statement, independent of orders, refunds and settlement scans. */
final class ClosingStatement
{
    private const FIELDS=['orders','gross','excludedOrders','excluded','netOrders','revenue','returned','customer','panel'];
    private const LIMIT=9007199254740991;

    private static function measures(array $row):array
    {
        $values=[];
        foreach(self::FIELDS as $key){
            $value=$row[$key]??null;
            if(!is_int($value)||$value<0||$value>self::LIMIT)Http::fail(422,'Sipariş adedi ve tutarları kontrol edin.');
            $values[$key]=$value;
        }
        if($values['orders']-$values['excludedOrders']!==$values['netOrders']
            ||$values['gross']-$values['excluded']!==$values['revenue']
            ||$values['excluded']!==$values['returned']+$values['customer']+$values['panel']){
            Http::fail(422,'Dahil ve hariç toplamları ile iptal/iade rakamları uyuşmuyor.');
        }
        foreach(['orders'=>'gross','excludedOrders'=>'excluded','netOrders'=>'revenue'] as $count=>$amount){
            if(!$values[$count]&&$values[$amount])Http::fail(422,'Sipariş olmayan satırda tutar olamaz.');
        }
        return $values;
    }

    /** Validate all three independently reported totals as well as the per-channel subtraction. */
    private static function statement(array $source,int $company,string $month):array
    {
        $from=$month.'-01';
        $to=(new \DateTimeImmutable($from))->format('Y-m-t');
        if(($source['company']??null)!==$company||($source['from']??null)!==$from||($source['to']??null)!==$to
            ||($source['vatExcluded']??null)!==false||($source['hbDiscountIncluded']??null)!==false){
            Http::fail(422,'Mağazayı, tam ay aralığını, KDV ve Hepsiburada indirim seçeneklerini kontrol edin.');
        }
        $input=$source['rows']??null;
        if(!is_array($input)||!array_is_list($input)||!$input||count($input)>64||!is_array($source['stats']??null)){
            Http::fail(422,'Kanal satırları ve genel toplam gerekli.');
        }
        $seen=[];$rows=[];$sums=array_fill_keys(self::FIELDS,0);
        foreach($input as $item){
            $channel=$item['channel']??null;
            if(!is_string($channel)||trim($channel)===''||strlen($channel)>120||isset($seen[$channel]))Http::fail(422,'Geçersiz veya yinelenen satış kanalı.');
            $seen[$channel]=true;
            $values=self::measures($item);
            // Only a fully cancelled test channel can be excluded from the store projection.
            if(array_key_exists('testOnly',$item)){
                if($item['testOnly']!==true||$channel!=='Vizyona Web'||!$values['orders']
                    ||$values['netOrders']!==0||$values['gross']!==$values['panel']){
                    Http::fail(422,'Test siparişlerinin iptalleri doğrulanamadı.');
                }
                $values['testOnly']=true;
            }
            $rows[]=['channel'=>$channel,'unclassified'=>0]+$values;
            foreach(self::FIELDS as $key){
                $value=$values[$key];
                if($sums[$key]>self::LIMIT-$value)Http::fail(422,'Rapor toplamı sınırı aşıyor.');
                $sums[$key]+=$value;
            }
        }
        $stats=self::measures($source['stats']);
        if($stats!==$sums)Http::fail(422,'Kanalların toplamı rapor genel toplamıyla uyuşmuyor.');
        $stats['unclassified']=0;
        return compact('from','to','rows','stats');
    }

    /** Only a complete, approved month may replace the calculated report. */
    public static function read(Database $db,int $company,string $month,string $directory):?array
    {
        if($company!==1||!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/D',$month))return null;
        $path=$directory.'/closing-statement-'.$company.'-'.$month.'.json';
        if(!is_file($path)||(new UpcomingPayoutStore($db))->pilot()!==$company)return null;
        try{
            $json=file_get_contents($path);
            if($json===false)throw new \RuntimeException('Statement unavailable');
            $source=json_decode($json,true,10,JSON_THROW_ON_ERROR);
            $report=self::statement($source,$company,$month);
            return $report+['month'=>$month,'admin'=>true,'partial'=>false,'issues'=>[]];
        }catch(\Throwable $error){
            error_log('Closing statement unavailable ('.get_class($error).')');
            Http::fail(503,'Ay kapanışı doğrulanamadı. Lütfen tekrar deneyin.');
        }
    }
}

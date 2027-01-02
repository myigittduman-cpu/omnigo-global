<?php
declare(strict_types=1);
namespace Omnigo;

final class FiestaWebPrice
{
    private const PREF='fiesta:4:web-prices:v1';

    private static function preferences(Database $db,bool $lock=false):array
    {
        $row=$db->one('SELECT preference_value,version FROM application_preferences WHERE preference_key=?'.($lock?$db->lock():''),[self::PREF]);
        if(!$row)return [[],null];
        $values=json_decode($row['preference_value'],true,8,JSON_THROW_ON_ERROR);
        if(!is_array($values))throw new CommerceFailure('Web fiyatları okunamadı.');
        foreach($values as $key=>$price){
            if(!preg_match('/^[a-f0-9]{64}$/D',(string)$key)||!is_int($price)||$price<1||$price>999999999)
                throw new CommerceFailure('Web fiyat kaydı geçersiz.');
        }
        return [$values,(int)$row['version']];
    }

    public static function overrides(Database $db,bool $lock=false):array
    {
        return self::preferences($db,$lock)[0];
    }

    private static function project(Database $db,bool $lock=false):?array
    {
        return $db->one('SELECT version,payload,published_payload FROM website_projects WHERE company_id=4 AND project_key=?'.($lock?$db->lock():''),[FiestaWebOrders::PROJECT]);
    }

    private static function catalog(string $payload):array
    {
        $items=json_decode($payload,true,32,JSON_THROW_ON_ERROR)['catalog'];
        $index=[];$codes=[];
        foreach($items as $item){
            $key=$item['key'];
            if(isset($index[$key]))throw new CommerceFailure('Web ürün kimliği tekrarlı.');
            $index[$key]=$item;
            $code=InventoryLiveSkuIdentity::normalize(trim($item['sku']));
            if(isset($codes[$code]))unset($index[$codes[$code]]['sku'],$index[$key]['sku']);
            else $codes[$code]=$key;
        }
        return $index;
    }

    private static function prices(array $snapshot,array $project,array $overrides):array
    {
        $draft=self::catalog($project['payload']);
        $live=$project['published_payload']===null?$draft:self::catalog($project['published_payload']);
        $rows=$snapshot['rows'];
        $index=FiestaParasutInventory::skuIndex($rows);
        $counts=array_count_values(array_column($rows,'webKey'));
        $result=[];
        foreach($rows as $native=>$row){
            $sku=trim($row['sku']);$key=$row['webKey']??'';
            if(($index[$sku]??null)!==$native||($counts[$key]??0)!==1||!preg_match('/^[a-f0-9]{64}$/D',$key)
                ||$native!==hash('sha256','fiesta:parasut:'.$row['parasutId'])
                ||($draft[$key]['sku']??null)!==$sku||($live[$key]['sku']??null)!==$sku)continue;
            $price=$live[$key]['priceCents'];
            if(!is_int($price)||$price<0||$price>999999999||$draft[$key]['priceCents']!==$price)continue;
            $result[$native]=['priceCents'=>$price,'version'=>(int)$project['version'],'override'=>isset($overrides[$key]),'automatic'=>self::calculated($row)!==null];
        }
        return $result;
    }

    public static function listing(Database $db,array $snapshot):array
    {
        if(empty($snapshot['multi'])||!FiestaParasutInventory::current($snapshot,time()))return [];
        try{
            $project=self::project($db);
            return $project===null?[]:self::prices($snapshot,$project,self::overrides($db));
        }catch(\Throwable $error){throw new CommerceFailure('Web fiyat listesi doğrulanamadı.');}
    }

    /** Compute in decimal digits. Gross purchase x 2.5, rounded once to the nearest kuruş. */
    public static function calculated(array $card):?int
    {
        $master=$card['master']??[];
        $amount=$master['purchase']??null;
        $vat=$card['vat']??null;
        if(!in_array($master['purchaseUnit']??null,['TRL','TRY'],true)||!is_int($vat)||$vat<0||$vat>100||
           (!is_string($amount)&&!is_int($amount)&&!is_float($amount))||
           !preg_match('/^([0-9]{1,12})(?:\.([0-9]{1,18}))?$/D',(string)$amount,$parts))return null;
        $fraction=$parts[2]??'';
        $input=$parts[1].$fraction;
        $factor=25*(100+$vat);
        $carry=0;$digits='';
        for($i=strlen($input)-1;$i>=0;--$i){
            $n=((int)$input[$i])*$factor+$carry;
            $digits=($n%10).$digits;
            $carry=intdiv($n,10);
        }
        $digits=(string)$carry.$digits;
        $places=strlen($fraction)+1;
        $value=ltrim(substr($digits,0,-$places),'0');
        if(strlen($value)>9)return null;
        $cents=(int)$value+(int)((int)$digits[strlen($digits)-$places]>=5);
        return $cents>0&&$cents<=999999999?$cents:null;
    }

    /** Only the verified web identity may inherit the warehouse calculation. */
    public static function automatic(array $snapshot):array
    {
        $rows=$snapshot['rows'];
        $index=FiestaParasutInventory::skuIndex($rows);
        $counts=array_count_values(array_column($rows,'webKey'));
        $result=[];
        foreach($rows as $native=>$row){
            $key=$row['webKey']??'';
            if(($index[$row['sku']]??null)!==$native||($counts[$key]??0)!==1||
               !preg_match('/^[a-f0-9]{64}$/D',$key)||$native!==hash('sha256','fiesta:parasut:'.$row['parasutId']))continue;
            $price=self::calculated($row);
            if($price!==null)$result[$key]=$price;
        }
        return $result;
    }


    private static function masterPrice(array $card):int
    {
        if(array_key_exists('purchase',$card['master']??[]))return self::calculated($card)
            ??throw new CommerceFailure('Otomatik web fiyatı için alış fiyatını ve KDV oranını kontrol edin.');
        $master=$card['master']??[];
        if(!in_array($master['saleUnit']??null,['TRL','TRY'],true)||!is_numeric($master['sale']??null))
            throw new CommerceFailure('Paraşüt satış fiyatı Türk lirası olarak doğrulanamadı.');
        $cents=round((float)$master['sale']*100);
        if(!is_finite($cents)||$cents<1||$cents>999999999)
            throw new CommerceFailure('Geçerli bir Paraşüt satış fiyatı gerekiyor.');
        return (int)$cents;
    }

    /** A price edit must not commit a pending warehouse refresh or publish draft content. */
    private static function onlyTargetPrice(?string $before,?string $after,string $key,int $price):bool
    {
        if($before===null||$after===null)return $before===$after;
        $expected=json_decode($before,false,32,JSON_THROW_ON_ERROR);
        foreach(['catalog','products'] as $field){
            if(!is_array($expected->$field??null))return false;
            $matches=0;
            foreach($expected->$field as $item){
                if(($item->key??null)!==$key)continue;
                if(!is_int($item->priceCents??null)||++$matches!==1)return false;
                $item->priceCents=$price;
            }
            if($matches!==1)return false;
        }
        $flags=JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION|JSON_UNESCAPED_UNICODE;
        return json_encode($expected,$flags)===json_encode(json_decode($after,false,32,JSON_THROW_ON_ERROR),$flags);
    }

    public static function save(Database $db,array $user,array $input):array
    {
        if(($user['role']??null)!=='admin'||($input['company']??null)!==4||!empty($user['websitePanel'])||isset($user['websiteSessionCompany']))
            Http::fail(403,'Fiesta yönetici yetkisi gerekiyor.');
        $native=$input['productKey']??null;$price=$input['priceCents']??null;
        if(!is_string($native)||!preg_match('/^[a-f0-9]{64}$/D',$native)||!is_int($input['version']??null)
            ||!array_key_exists('priceCents',$input)||($price!==null&&(!is_int($price)||$price<1||$price>999999999)))
            throw new CommerceFailure('Web fiyatı veya kart bilgisi geçersiz.');
        $handle=null;
        try{
            $handle=fopen(dirname(__DIR__).'/storage/fiesta-parasut-inventory-v2.enc.lock','c');
            if(!$handle||!flock($handle,LOCK_SH|LOCK_NB))throw new CommerceFailure('Depo güncelleniyor.');
            $snapshot=FiestaParasutInventory::local()->snapshot();
            return $db->transaction(static function()use($db,$snapshot,$input,$native,$price){
                // Follow the same lock order as site edits and the warehouse synchronizer.
                if(!$db->one('SELECT id FROM companies WHERE id=4'.$db->lock()))
                    throw new CommerceFailure('Fiesta mağazası bulunamadı.');
                $project=self::project($db,true)??throw new CommerceFailure('Fiesta sitesi bulunamadı.');
                if(empty($snapshot['multi'])||!FiestaParasutInventory::current($snapshot,time())||(int)$project['version']!==$input['version'])
                    throw new CommerceFailure('Site veya depo kaydı değişti. Listeyi yenileyin.');
                [$values,$revision]=self::preferences($db,true);
                if(!isset(self::prices($snapshot,$project,$values)[$native]))throw new CommerceFailure('Web ürün eşleşmesi doğrulanamadı.');
                $card=$snapshot['rows'][$native];$key=$card['webKey'];
                $expected=$price??self::masterPrice($card);
                if($price===null)unset($values[$key]);
                else $values[$key]=$price;
                $json=json_encode($values,JSON_THROW_ON_ERROR);
                if($revision===null)$db->run('INSERT INTO application_preferences(preference_key,preference_value,version,updated) VALUES(?,?,1,?)',[self::PREF,$json,time()]);
                elseif($db->run('UPDATE application_preferences SET preference_value=?,version=version+1,updated=? WHERE preference_key=? AND version=?',[$json,time(),self::PREF,$revision])->rowCount()!==1)
                    throw new CommerceFailure('Fiyat kaydı değişti.');
                $version=FiestaDepotCatalog::mirror($db,$snapshot);
                if($version===$input['version']){
                    // An override can change ownership without changing the displayed amount.
                    if($db->run('UPDATE website_projects SET published_version=CASE WHEN published_version=version THEN version+1 ELSE published_version END,version=version+1,updated=? WHERE company_id=4 AND project_key=? AND version=?',[gmdate('c'),FiestaWebOrders::PROJECT,$version])->rowCount()!==1)
                        throw new CommerceFailure('Site sürümü değişti.');
                    ++$version;
                }
                $after=self::project($db,true)??throw new CommerceFailure('Fiesta sitesi bulunamadı.');
                $stored=self::overrides($db,true);
                $item=self::prices($snapshot,$after,$stored)[$native]??null;
                if(!$item||$stored!==$values||$item['priceCents']!==$expected||$item['version']!==$version
                    ||$version!==$input['version']+1
                    ||!self::onlyTargetPrice($project['payload'],$after['payload'],$key,$expected)
                    ||!self::onlyTargetPrice($project['published_payload'],$after['published_payload'],$key,$expected))
                    throw new CommerceFailure('Web fiyatı doğrulanamadı.');
                return ['productKey'=>$native,'verified'=>true]+$item;
            });
        }catch(CommerceFailure $error){throw $error;}
        catch(\Throwable $error){throw new CommerceFailure('Web fiyatı kaydedilemedi.');}
        finally{if(is_resource($handle)){flock($handle,LOCK_UN);fclose($handle);}}
    }
}

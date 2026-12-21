<?php
declare(strict_types=1);
namespace Omnigo;

/** Verify an existing-catalog offer insertion. This does not authorize operator catalog uploads. */
final class KoctasOfferGrant
{
    public const BASIS='koctas_existing_catalog';

    private static function requireEvidence(bool $valid):void
    {
        if(!$valid)throw new \DomainException('Koçtaş mağazası, tamamlanan işlem ve satıştaki ilan birlikte doğrulanamadı.');
    }

    private static function evidence(Database $db,int $company,int $actor,int $version,array $config):array
    {
        self::requireEvidence($company>0&&$actor>0&&$version>0&&($config['enabled']??null)===true&&
            in_array($config['environment']??'production',['production','prod'],true)&&
            is_string($config['apiKey']??null)&&preg_match('/^[a-f0-9-]{36}$/iD',$config['apiKey'])===1&&
            (new UpcomingPayoutStore($db))->fiesta()===$company&&InventoryWorkflow::enabled($db,$company)&&
            MarketplaceStockJob::connectionVersion($db,$company,'koctas')===$version);
        $shop=StockGatewayReceipt::seller($config['shopId']??null);
        $user=$db->one("SELECT id,role FROM users WHERE id=? AND role='admin'",[$actor]);
        self::requireEvidence($user!==null&&(new Security($db,[]))->active($actor)&&
            (new CustomerPermissions($db,$company))->allows($user,'inventory'));
        $row=$db->one("SELECT id,user_id,after_value FROM audit WHERE company_id=? AND action='fiesta.offer201.koc-receipt'
            ORDER BY id DESC LIMIT 1",[$company]);
        self::requireEvidence($row!==null&&(int)$row['user_id']===$actor);
        $audit=json_decode($row['after_value'],true,32,JSON_THROW_ON_ERROR);
        $size=$audit['size']??null;
        $receipt=$audit['receipt']??null;
        $pairs=$audit['pairs']??null;
        self::requireEvidence(($audit['owner']??null)===$shop&&($audit['actor']??null)===$actor&&
            ($audit['version']??null)===$version&&is_string($receipt)&&preg_match('/^[1-9][0-9]{0,18}$/D',$receipt)===1&&
            is_int($size)&&$size>0&&is_array($pairs)&&array_is_list($pairs)&&count($pairs)===$size);
        foreach($pairs as $pair){
            self::requireEvidence(is_array($pair)&&array_is_list($pair)&&count($pair)===4&&
                is_string($pair[0])&&trim($pair[0])!==''&&is_string($pair[1])&&trim($pair[1])!==''&&
                is_int($pair[2])&&$pair[2]>0&&is_int($pair[3])&&$pair[3]>0);
        }
        [$sku,$code,$quantity,$price]=$pairs[0];
        return ['basis'=>self::BASIS,'scope'=>'offers','integrator'=>'omnigo_dev','approved'=>true,
            'connectionVersion'=>$version,'companyId'=>$company,'actorId'=>$actor,'shopId'=>$shop,
            'clientFingerprint'=>hash('sha256',$config['apiKey']),'receipt'=>$receipt,'auditId'=>(int)$row['id'],
            'size'=>$size,'sku'=>$sku,'catalogCode'=>$code,'quantity'=>$quantity,'priceCents'=>$price];
    }

    /** Only GET requests. Persisting the result requires a separate authorized action. */
    public static function verify(Database $db,int $company,int $actor,int $version,array $config,int $deadline,StockGatewayHttp $http):array
    {
        $grant=self::evidence($db,$company,$actor,$version,$config);
        $shop=$grant['shopId'];
        $get=static function(string $path,array $query=[])use($http,$config,$deadline,$shop):array{
            $url='https://koctas.mirakl.net/api/'.$path.'?'.http_build_query(['shop_id'=>$shop]+$query);
            $data=$http->request('GET',$url,['Authorization: '.$config['apiKey']],null,$deadline);
            self::requireEvidence(!array_key_exists('shop_id',$data)||(string)$data['shop_id']===$shop);
            return $data;
        };
        $account=$get('account');
        self::requireEvidence((string)($account['shop_id']??'')===$shop&&($account['shop_state']??null)==='OPEN'&&
            ($account['currency_iso_code']??null)==='TRY'&&($account['offers_enabled']??true)===true);
        $import=$get('offers/imports/'.$grant['receipt']);
        self::requireEvidence((string)($import['import_id']??'')===$grant['receipt']&&($import['status']??null)==='COMPLETE'&&
            ($import['has_error_report']??null)===false);
        foreach(['lines_read','lines_in_success','offer_inserted'] as $field)self::requireEvidence(($import[$field]??null)===$grant['size']);
        foreach(['lines_in_error','lines_in_pending','offer_updated','offer_deleted'] as $field)self::requireEvidence(($import[$field]??null)===0);
        $reply=$get('offers',['sku'=>$grant['sku'],'max'=>25]);
        $offers=$reply['offers']??null;
        self::requireEvidence(($reply['total_count']??null)===1&&is_array($offers)&&array_is_list($offers)&&count($offers)===1);
        $offer=$offers[0];
        self::requireEvidence(is_array($offer)&&($offer['active']??null)===true&&(string)($offer['shop_id']??$shop)===$shop&&
            ($offer['shop_sku']??null)===$grant['sku']&&($offer['product_sku']??null)===$grant['catalogCode']&&
            ($offer['currency_iso_code']??null)==='TRY'&&($offer['quantity']??null)===$grant['quantity']&&
            MarketplacePrice::cents($offer['price']??null)===$grant['priceCents']&&
            MarketplacePrice::cents($offer['applicable_pricing']['price']??$offer['price'])===$grant['priceCents']);
        $references=$offer['product_references']??null;
        self::requireEvidence(is_array($references)&&array_is_list($references));
        $ean=array_values(array_filter($references,static fn($r)=>($r['reference_type']??null)==='EAN'));
        $barcode=$ean[0]['reference']??null;
        self::requireEvidence(count($ean)===1&&is_string($barcode)&&strlen($barcode)===13&&InventoryCatalog::validGtin($barcode));
        self::requireEvidence(self::evidence($db,$company,$actor,$version,$config)===$grant);
        return $grant+['verifiedAt'=>time()];
    }

    public static function matches(Database $db,int $company,int $version,array $config,array $grant):bool
    {
        $time=$grant['verifiedAt']??null;
        if(!is_int($time)||$time<=0||$time>time()||!is_int($grant['actorId']??null))return false;
        try{
            $expected=self::evidence($db,$company,$grant['actorId'],$version,$config);
            foreach($expected as $key=>$value)if(($grant[$key]??null)!==$value)return false;
            return true;
        }catch(\DomainException|\InvalidArgumentException|\JsonException|MarketplaceStockFailure){return false;}
    }
}

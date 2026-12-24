<?php
declare(strict_types=1);
namespace Omnigo;

/** Exact package reads and a single non-retrying provider change. */
final class TrendyolCargoClient
{
    private const CARRIERS=[
        'YKMP'=>'Yurtiçi Kargo','ARASMP'=>'Aras Kargo','SURATMP'=>'Sürat Kargo',
        'HOROZMP'=>'Horoz Lojistik','DHLECOMMP'=>'DHL eCommerce','PTTMP'=>'PTT Kargo',
        'CEVAMP'=>'CEVA Lojistik','TEXMP'=>'Trendyol Express','KOLAYGELSINMP'=>'Kolay Gelsin',
    ];
    public function __construct(private ?\Closure $transport=null){}

    public static function choices(string $current):array
    {
        $choices=[];
        foreach(self::CARRIERS as $code=>$name)if($current!==$code)$choices[]=['code'=>$code,'name'=>$name];
        return $choices;
    }

    private static function code(string $carrier):?string
    {
        $key=strtoupper(str_replace(['İ','ı','ü','Ü','ç','Ç',' '],['I','I','U','U','C','C',''],$carrier));
        if(isset(self::CARRIERS[$key]))return $key;
        return match($key){
            'YURTICI','YURTICIKARGO'=>'YKMP','ARAS','ARASKARGO'=>'ARASMP','SURAT','SURATKARGO'=>'SURATMP',
            'HOROZ','HOROZLOJISTIK'=>'HOROZMP','DHLECOMMERCE','DHLECOMMERCEKARGO'=>'DHLECOMMP',
            'PTT','PTTKARGO'=>'PTTMP','CEVA','CEVALOJISTIK'=>'CEVAMP','TEX','TRENDYOLEXPRESS'=>'TEXMP',
            'KOLAYGELSIN'=>'KOLAYGELSINMP',default=>null,
        };
    }

    public function read(array $config,string $order,string $package,array $localIds):array
    {
        $request='/v2/orders?'.http_build_query(['orderNumber'=>$order,'shipmentPackageIds'=>$package,'size'=>50]);
        $raw=$this->request($config,$request);
        try{$response=json_decode($raw,true,64,JSON_THROW_ON_ERROR|JSON_BIGINT_AS_STRING);}
        catch(\JsonException){Http::fail(502,'Trendyol paket yanıtı okunamadı.');}
        $rows=$response['content']??null;
        if(!is_array($rows)||!array_is_list($rows)||count($rows)>50||($response['totalPages']??1)>1)
            Http::fail(502,'Trendyol paket listesi doğrulanamadı.');
        $found=[];
        foreach($rows as $row)if(is_array($row)&&(string)($row['shipmentPackageId']??'')===$package)$found[]=$row;
        if(count($found)!==1||(string)($found[0]['orderNumber']??'')!==$order)
            Http::fail(409,'Sipariş paketi değişti veya bulunamadı. Listeyi yenileyin.');
        $row=$found[0];
        $seller=(string)$config['supplierId'];
        try{TrendyolPackageOwner::verify($row,$seller);}
        catch(SyncFailure){Http::fail(409,'Paket satıcısı doğrulanamadı.');}
        // V2 may return a zero header. PackageOwner already required matching sellers on every line in that case.
        if(array_key_exists('supplierId',$row)&&!in_array((string)$row['supplierId'],['0',$seller],true))Http::fail(409,'Paket satıcısı uyuşmuyor.');
        $status=$row['shipmentPackageStatus']??'';
        $open=in_array($status,['Created','Picking'],true)&&empty($row['micro'])&&empty($row['commercialExport'])
            &&empty($row['fastDelivery'])&&($row['deliveryType']??'normal')==='normal';
        $units=[];
        foreach($row['lines'] as $line){
            if(!in_array($line['orderLineItemStatusName']??'', ['Created','Picking'],true))$open=false;
            $details=$line['discountDetails']??null;
            if(!is_array($details)||!$details||count($details)!==($line['quantity']??0))Http::fail(409,'Paket içeriği eksik.');
            foreach($details as $unit)$units[]=(string)($unit['lineItemId']??'');
        }
        sort($units,SORT_STRING);sort($localIds,SORT_STRING);
        if($units!==$localIds)Http::fail(409,'Paket içeriği değişti. Aktarımın tamamlanmasını bekleyin.');
        $carrier=DeliveryShippingLabels::carrier($row['cargoProviderName']??'');
        $barcode=DeliveryShippingLabels::code($row['cargoTrackingNumber']??null);
        $code=self::code($carrier);
        $modified=$row['lastModifiedDate']??null;
        return ['carrier'=>$carrier,'code'=>$code,'barcode'=>$barcode,'status'=>$status,'modified'=>$modified,
            'open'=>$open&&$code!==null&&$barcode!==null&&is_int($modified)&&$modified>0];
    }

    public function change(array $config,string $package,string $code):void
    {
        if(!isset(self::CARRIERS[$code])||!preg_match('/^[1-9][0-9]{0,18}$/D',$package))Http::fail(400,'Geçersiz kargo seçimi.');
        $this->request($config,'/shipment-packages/'.$package.'/cargo-providers',json_encode(['cargoProvider'=>$code],JSON_THROW_ON_ERROR));
    }

    private function request(array $config,string $path,?string $body=null):string
    {
        $seller=(string)$config['supplierId'];
        if(!preg_match('/^[1-9][0-9]{0,15}$/D',$seller))Http::fail(409,'Satıcı kodu doğrulanamadı.');
        $url='https://apigw.trendyol.com/integration/order/sellers/'.$seller.$path;
        $headers=['Accept: application/json','Content-Type: application/json','User-Agent: '.$seller.' - OmnigoGlobal',
            'Authorization: Basic '.base64_encode($config['apiKey'].':'.$config['apiSecret'])];
        if($this->transport)$response=($this->transport)($body===null?'GET':'PUT',$url,$body);
        else{
            if(!function_exists('curl_init'))Http::fail(503,'Trendyol bağlantısı kullanılamıyor.');
            $curl=curl_init($url);$data='';
            if(!$curl)Http::fail(503,'Trendyol bağlantısı açılamadı.');
            try{
                $options=[CURLOPT_HTTPHEADER=>$headers,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,
                    CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_CONNECTTIMEOUT=>4,CURLOPT_TIMEOUT=>8,
                    CURLOPT_WRITEFUNCTION=>static function($handle,string $chunk)use(&$data):int{
                        if(strlen($data)+strlen($chunk)>4194304)return 0;
                        $data.=$chunk;return strlen($chunk);
                    }];
                if($body!==null){$options[CURLOPT_CUSTOMREQUEST]='PUT';$options[CURLOPT_POSTFIELDS]=$body;}
                if(!curl_setopt_array($curl,$options)||curl_exec($curl)===false)Http::fail(502,'Trendyol bağlantısı tamamlanamadı.');
                $response=['status'=>(int)curl_getinfo($curl,CURLINFO_RESPONSE_CODE),'body'=>$data];
            }finally{curl_close($curl);}
        }
        $status=$response['status']??0;
        if(!in_array($status,$body===null?[200]:[200,202,204],true)){
            if(in_array($status,[400,401,403,404,409,422,429],true))Http::fail($status===429?429:422,'Trendyol işlemi kabul etmedi. Paket durumunu ve kargo kotasını kontrol edin.');
            Http::fail(502,'Trendyol işlemi doğrulanamadı.');
        }
        return $response['body']??'';
    }
}

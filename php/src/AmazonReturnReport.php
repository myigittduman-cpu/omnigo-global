<?php
declare(strict_types=1);
namespace Omnigo;

/** Amazon seller-fulfilled return requests, excluding customer and shipping-label data. */
final class AmazonReturnReport
{
    public const TYPE='GET_FLAT_FILE_RETURNS_DATA_BY_RETURN_DATE';
    public const FBA_TYPE='GET_FBA_FULFILLMENT_CUSTOMER_RETURNS_DATA';
    private const MAX_BYTES=8388608;

    public function __construct(private DirectMarketplaceReadClient $client,private ?\Closure $download=null){}

    public function step(array $config,array $state,int $deadline,bool $fba=false):array
    {
        $type=$fba?self::FBA_TYPE:self::TYPE;
        $end=time()-180;
        $scan=$state['returnScan']??null;
        if($scan===null||$end-$scan['through']>21600){
            $scan=['from'=>$end-28*86400,'through'=>$end];
            $result=$this->client->amazonReturnReport($config,$scan['from'],$end,null,$deadline,$type);
            $scan['id']=self::identifier($result['reportId']??null);
            unset($state['returnReportStatus']);
            $state['returnScan']=$scan;
            $state['page']=1;
            return $state;
        }
        if(!isset($scan['document'])){
            $result=$this->client->amazonReturnReport($config,$scan['from'],$scan['through'],$scan['id'],$deadline,$type);
            if(($result['reportType']??null)!==$type
                ||(!empty($result['marketplaceIds'])&&$result['marketplaceIds']!==[DirectMarketplaceReadClient::AMAZON_TURKEY]))throw new SyncFailure(502);
            $status=$result['processingStatus']??null;
            if(in_array($status,['IN_QUEUE','IN_PROGRESS'],true))return $state;
            if($status==='DONE'){
                $state['returnScan']['document']=self::identifier($result['reportDocumentId']??null);
                return $state;
            }
            if(in_array($status,['CANCELLED','FATAL'],true)){
                // A terminal report ID cannot yield a later document. Keep the last good snapshot.
                $state['returnReportStatus']=strtolower($status);
                unset($state['returnScan'],$state['page']);
                return $state;
            }
            throw new SyncFailure(502);
        }
        $document=$this->client->amazonReturnDocument($config,$scan['document'],$deadline);
        $bytes=$this->download?($this->download)($document,$deadline):self::download($document,$deadline);
        $state['requests']=['items'=>self::parse($bytes,$fba),'from'=>gmdate('c',$scan['from']),'through'=>gmdate('c',$scan['through'])];
        $state['lastCompletedAt']=gmdate('c');
        unset($state['returnScan'],$state['page']);
        return $state;
    }

    private static function identifier(mixed $id):string
    {
        if(!is_string($id)||!preg_match('/^[a-zA-Z0-9._:-]{1,250}$/D',$id))throw new SyncFailure(502);
        return $id;
    }

    public static function parse(string $body,bool $fba=false):array
    {
        if($body===''||strlen($body)>self::MAX_BYTES||str_contains($body,"\0"))throw new SyncFailure(502);
        if(!mb_check_encoding($body,'UTF-8')){
            // A seller return export can use the Turkish single-byte code page. Never
            // reinterpret a marked UTF-8 document or persist substituted characters.
            if($fba||str_starts_with($body,"\xef\xbb\xbf")||!mb_check_encoding($body,'Windows-1254'))throw new SyncFailure(502);
            $decoded=mb_convert_encoding($body,'UTF-8','Windows-1254');
            if(mb_convert_encoding($decoded,'Windows-1254','UTF-8')!==$body)throw new SyncFailure(502);
            $body=$decoded;
        }
        $stream=fopen('php://memory','w+b');
        fwrite($stream,$body);
        rewind($stream);
        try{
            $header=fgetcsv($stream,0,"\t",'"','')?:[];
            $header=array_map(static fn($name)=>preg_replace('/[\s_-]+/u','-',strtolower(trim(ltrim((string)$name,"\xef\xbb\xbf")))),$header);
            $columns=array_flip($header);
            $required=$fba?['order-id','return-date','sku','quantity']:['order-id','return-request-date','return-request-status','amazon-rma-id'];
            foreach($required as $name){
                if(!isset($columns[$name]))throw new SyncFailure(502);
            }
            $items=[];
            while(($row=fgetcsv($stream,0,"\t",'"',''))!==false){
                if($row===[null])continue;
                if(count($row)!==count($header)||count($items)>=10000)throw new SyncFailure(502);
                $get=static fn(string $name)=>isset($columns[$name])?trim((string)$row[$columns[$name]]):'';
                if($fba){
                    $item=self::fbaItem($get);
                    $items[$item['id']]=$item;
                    continue;
                }
                $order=$get('order-id');
                $rma=$get('amazon-rma-id');
                $line=$get('order-item-id');
                $sku=$get('merchant-sku')?:$get('seller-sku');
                $status=ReturnRequestMapper::text($get('return-request-status'),100);
                $rawDate=$get('return-request-date');
                if(preg_match('/^\d{1,2}-[a-zA-Z]{3}-\d{4}$/D',$rawDate)){
                    $parsed=\DateTimeImmutable::createFromFormat('!j-M-Y',$rawDate,new \DateTimeZone('Europe/Istanbul'));
                    if(!$parsed||\DateTimeImmutable::getLastErrors()!==false)throw new SyncFailure(502);
                    $rawDate=$parsed->format('Y-m-d');
                }
                $date=ReturnRequestMapper::date(str_replace(' ','T',$rawDate).(strlen($rawDate)===10?'T00:00:00':''));
                if(!preg_match('/^\d{3}-\d{7}-\d{7}$/D',$order)||$rma===''||($line===''&&$sku==='')||$status===''||$date===null)
                    throw new SyncFailure(502);
                $id='return:'.hash('sha256',$order."\0".$rma."\0".($line?:$sku));
                $quantity=filter_var($get('return-quantity'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>1000000]]);
                $items[$id]=['id'=>$id,'claimId'=>ReturnRequestMapper::text($rma),'orderNumber'=>$order,
                    'lineId'=>ReturnRequestMapper::text($line),'status'=>'return:'.strtolower($status),'kind'=>'return','createdAt'=>$date,
                    'quantity'=>$quantity===false?null:$quantity,'amountCents'=>null,
                    'skus'=>$sku===''?[]:[ReturnRequestMapper::text($sku)],'product'=>ReturnRequestMapper::text($get('item-name'),500),
                    'reason'=>ReturnRequestMapper::text($get('return-reason-code'),300)];
            }
            return array_values($items);
        }finally{
            fclose($stream);
        }
    }

    private static function fbaItem(callable $get):array
    {
        $order=$get('order-id');
        $sku=$get('sku');
        $rawDate=$get('return-date');
        $date=ReturnRequestMapper::date(str_replace(' ','T',$rawDate).(strlen($rawDate)===10?'T00:00:00':''));
        $quantity=filter_var($get('quantity'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>1000000]]);
        if(!preg_match('/^\d{3}-\d{7}-\d{7}$/D',$order)||$sku===''||$date===null||$quantity===false)throw new SyncFailure(502);
        // Use provider inventory identity without storing any free-text customer comments or label numbers.
        $identity=[$order,$sku,$date,$get('fnsku'),$get('detailed-disposition'),$get('reason'),$get('license-plate-number')];
        $id='fba-return:'.hash('sha256',json_encode($identity,JSON_THROW_ON_ERROR));
        return ['id'=>$id,'claimId'=>$id,'orderNumber'=>$order,'lineId'=>'','status'=>'fba:received','kind'=>'return',
            'createdAt'=>$date,'quantity'=>$quantity,'amountCents'=>null,'skus'=>[ReturnRequestMapper::text($sku)],
            'product'=>ReturnRequestMapper::text($get('product-name'),500),'reason'=>ReturnRequestMapper::text($get('reason'),300)];
    }

    public static function download(array $document,int $deadline):string
    {
        $url=$document['url']??null;
        $parts=is_string($url)?parse_url($url):false;
        $compression=$document['compressionAlgorithm']??null;
        if(!$parts||($parts['scheme']??null)!=='https'||isset($parts['user'])||isset($parts['pass'])||isset($parts['port'])
            ||!preg_match('/^(?:[a-z0-9-]+\.)*s3(?:[.-][a-z0-9-]+)*\.amazonaws\.com$/D',$parts['host']??'')
            ||!in_array($compression,[null,'GZIP'],true))throw new SyncFailure(502);
        $seconds=$deadline-time();
        if($seconds<1)throw new SyncFailure(408);
        $curl=curl_init($url);
        $body='';
        curl_setopt_array($curl,[CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_FOLLOWLOCATION=>false,
            CURLOPT_CONNECTTIMEOUT=>min(4,$seconds),CURLOPT_TIMEOUT=>min(15,$seconds),
            CURLOPT_WRITEFUNCTION=>static function($handle,string $chunk)use(&$body):int{
                if(strlen($body)+strlen($chunk)>self::MAX_BYTES)return 0;
                $body.=$chunk;
                return strlen($chunk);
            }]);
        try{$ok=curl_exec($curl);$status=(int)curl_getinfo($curl,CURLINFO_RESPONSE_CODE);}
        finally{curl_close($curl);}
        if(!$ok||$status!==200)throw new SyncFailure(502);
        if($compression==='GZIP')$body=@gzdecode($body,self::MAX_BYTES);
        if(!is_string($body)||strlen($body)>self::MAX_BYTES)throw new SyncFailure(502);
        return $body;
    }
}

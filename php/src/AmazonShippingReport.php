<?php
declare(strict_types=1);
namespace Omnigo;

/** Seller Central MFN report. Never checkpoint customer fields, download URLs or credentials. */
final class AmazonShippingReport
{
    public const TYPE='GET_FLAT_FILE_ORDER_REPORT_DATA_SHIPPING';

    public function __construct(private DirectMarketplaceReadClient $client,private ?\Closure $download=null){}

    public function fill(array &$contacts,array $config,array &$state,int $deadline):void
    {
        $now=time();
        $job=$state['shippingReport']??[];
        if(($job['next']??0)>$now||$deadline<=$now+4)return;
        $until=min($deadline-3,$now+9);
        $targets=[];
        $id=null;
        try{
            foreach($contacts as $ref=>$row){
                if(!empty($row['labelOnly'])||!isset($row['retryId'],$row['orderNumber'])||$row['orderNumber']!==$ref
                    ||!in_array($row['state'],['pending','shipped'],true)||empty($row['reportLines'])
                    ||($row['address']!==''&&$row['recipientName']!==''))continue;
                $created=strtotime($row['orderedAt']??'');
                if($created && $created>=$now-30*86400 && $created<$now-60)$targets[$ref]=$created;
            }
            if(!$targets)return;
            $id=($job['started']??0)>$now-3600?($job['id']??null):null;
            if($id!==null&&!preg_match('/^[0-9]{1,64}$/D',$id))throw new SyncFailure(422);
            $result=$this->client->shippingReport($config,$until,min($targets)-60,$id);
            if($id===null){
                $newId=$result['reportId']??'';
                if(!is_string($newId)||!preg_match('/^[0-9]{1,64}$/D',$newId))throw new SyncFailure(502);
                $state['shippingReport']=['started'=>$now,'id'=>$newId,'next'=>$now+60,'status'=>'requested',
                    'cursor'=>min(array_column(array_intersect_key($contacts,$targets),'retryId'))-1];
                return;
            }
            if(($result['reportType']??null)!==self::TYPE||($result['reportId']??null)!==$id
                ||($result['marketplaceIds']??[])!==[DirectMarketplaceReadClient::AMAZON_TURKEY])throw new SyncFailure(502);
            $status=$result['processingStatus']??'';
            if(in_array($status,['IN_QUEUE','IN_PROGRESS'],true)){
                $state['shippingReport']=['started'=>$job['started'],'id'=>$id,'next'=>$now+60,
                    'status'=>'requested','cursor'=>$job['cursor']??0];
                return;
            }
            if($status!=='DONE'){
                $state['shippingReport']=['status'=>'unavailable','next'=>$now+1800];
                return;
            }
            $doc=$this->client->shippingDocument($config,$result['reportDocumentId']??'',$until);
            $body=$this->download?($this->download)($doc,$until):AmazonReturnReport::download($doc,$until);
            $matches=self::match($body,array_intersect_key($contacts,$targets));
            foreach($matches as $ref=>$data)$contacts[$ref]=array_replace($contacts[$ref],$data,['reportMatched'=>true]);
            $state['shippingReport']=['status'=>$matches?'matched':'unmatched','next'=>$now+900];
        }catch(\Throwable $e){
            $code=$e instanceof SyncFailure?$e->httpStatus:502;
            $denied=in_array($code,[401,403],true);
            $state['shippingReport']=['status'=>$denied?'permission_required':'retry','http'=>$code,
                'next'=>$now+max($denied?21600:900,$e instanceof SyncFailure?$e->retryAfter:0)];
            // Resume the same report and order range after temporary transport failures.
            if($e instanceof SyncFailure && ($code===429 || $code>=500 || $code===408)
                && is_string($id) && preg_match('/^[0-9]{1,64}$/D',$id)
                && is_int($job['started']??null) && is_int($job['cursor']??null)
                && $job['started']<=$now && $state['shippingReport']['next']<$job['started']+3600){
                $state['shippingReport']+=['id'=>$id,'started'=>$job['started'],'cursor'=>$job['cursor']];
            }
        }
    }

    private static function match(string $body,array $targets):array
    {
        if(!mb_check_encoding($body,'UTF-8')||strlen($body)>8388608)throw new SyncFailure(502);
        $stream=fopen('php://memory','w+b');
        if(!$stream)throw new SyncFailure(503);
        try{
            if(fwrite($stream,str_starts_with($body,"\xEF\xBB\xBF")?substr($body,3):$body)===false||!rewind($stream))throw new SyncFailure(503);
            $cols=fgetcsv($stream,0,"\t",'"','');
            if(!$cols||count(array_unique($cols))!==count($cols)||array_diff(['order-id','order-item-id','sku','quantity-purchased',
                'ship-country','ship-postal-code','ship-address-1','recipient-name','ship-city'],$cols))throw new SyncFailure(422);
            $seen=[];$contacts=[];$bad=[];
            while(($values=fgetcsv($stream,0,"\t",'"',''))!==false){
                if($values===[null])continue;
                if(count($cols)!==count($values))throw new SyncFailure(422);
                $row=array_combine($cols,array_map('trim',$values));
                $ref=$row['order-id'];
                if(!isset($targets[$ref]))continue;
                $line=$row['order-item-id'];$sku=$row['sku'];$qty=$row['quantity-purchased'];
                if(isset($seen[$ref][$line])||$line===''||$sku===''||!ctype_digit($qty)||(int)$qty<1
                    ||!in_array([$line,$sku,(int)$qty],$targets[$ref]['reportLines'],true)
                    ||$row['ship-country']!=='TR'||!preg_match('/^\d{5}$/D',$row['ship-postal-code'])){
                    $bad[$ref]=true;continue;
                }
                $seen[$ref][$line]=true;
                $city=DeliveryMapper::city($row['ship-state']??'');
                if($city==='Diğer / Kontrol')$city=DeliveryMapper::city($row['ship-city']);
                $name=$row['recipient-name'];$street=implode(', ',array_filter([$row['ship-address-1'],$row['ship-address-2']??'',$row['ship-address-3']??'']));
                $data=['recipientName'=>$name,'address'=>$street,'city'=>$city,'postalCode'=>$row['ship-postal-code']];
                if($city==='Diğer / Kontrol'||$row['ship-address-1']===''||!preg_match('/\pL/u',$name)||!preg_match('/\pL/u',$street)
                    ||preg_match('/\*|redacted|withheld|masked|gizli bilgi/iu',$name.' '.$street)||mb_strlen($name)>240||mb_strlen($street)>1500
                    ||(isset($contacts[$ref])&&$contacts[$ref]!==$data))$bad[$ref]=true;
                foreach($data as $key=>$value){
                    $existing=$targets[$ref][$key];
                    if($existing!==''&&$existing!==$value)$bad[$ref]=true;
                }
                $contacts[$ref]=$data;
            }
            foreach($contacts as $ref=>$data)if(count($seen[$ref])!==count($targets[$ref]['reportLines']))unset($contacts[$ref]);
            return array_diff_key($contacts,$bad);
        }finally{fclose($stream);}
    }
}

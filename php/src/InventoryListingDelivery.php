<?php
declare(strict_types=1);
namespace Omnigo;

/** Store-specific shipping choices, read from the selected seller connection. */
final class InventoryListingDelivery
{
    public function __construct(private Database $db){}

    public function read(int $company,string $provider):array
    {
        $config=(new IntegrationVault($this->db,dirname(__DIR__).'/storage/backup.key'))->get($company,$provider)??[];
        if(empty($config['enabled']))throw new \DomainException('Pazaryeri bağlantısı etkin değil.');
        try{
            return match($provider){
                'n11'=>self::n11(N11Credentials::fromArray($config)),
                'pttavm'=>self::pttavm($config),
                'hepsiburada'=>self::hepsiburada($config),
                default=>throw new \InvalidArgumentException('Bu pazaryerinde teslimat listesi bulunmuyor.')
            };
        }catch(MarketplaceStockFailure|SyncFailure $failure){
            throw new \DomainException('Teslimat seçenekleri pazaryerinden okunamadı'.($failure->httpStatus?' (HTTP '.$failure->httpStatus.')':'').'.');
        }
    }

    private static function n11(N11Credentials $credentials):array
    {
        $escape=static fn($value)=>htmlspecialchars($value,ENT_XML1|ENT_QUOTES,'UTF-8');
        $deadline=time()+16;
        $items=[];
        for($page=0;$page<11;$page++){
            $xml='<?xml version="1.0" encoding="UTF-8"?><soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/" '.
                'xmlns:n11="http://www.n11.com/ws/schemas"><soap:Body><n11:GetShipmentTemplateListRequest><auth><appKey>'.
                $escape($credentials->apiKey).'</appKey><appSecret>'.$escape($credentials->apiSecret).
                '</appSecret></auth><pagingData><currentPage>'.$page.'</currentPage><pageSize>100</pageSize></pagingData>'.
                '</n11:GetShipmentTemplateListRequest></soap:Body></soap:Envelope>';
            if(time()>=$deadline)throw new SyncFailure(503);
            $reply=N11FinanceClient::readSoap('https://api.n11.com/ws/shipmentService/',$xml,$deadline);
            if($reply['status']!==200)throw new SyncFailure($reply['status']);
            $batch=self::templates($reply['body']);
            foreach($batch as $template)$items[$template['value']]=$template;
            if(count($batch)<100)return ['items'=>array_values($items)];
        }
        throw new \DomainException('n11 teslimat şablonu listesi tamamlanamadı.');
    }

    public static function templates(string $xml):array
    {
        if(preg_match('/<!DOCTYPE|<!ENTITY/i',$xml))throw new SyncFailure(502);
        $doc=new \DOMDocument();
        if(!@$doc->loadXML($xml,LIBXML_NONET))throw new SyncFailure(502);
        $xpath=new \DOMXPath($doc);
        $roots=$xpath->query('/*[local-name()="Envelope"]/*[local-name()="Body"]/*[local-name()="GetShipmentTemplateListResponse"]');
        if($roots->length!==1)throw new SyncFailure(502);
        $root=$roots->item(0);
        if($xpath->evaluate('normalize-space(result/status)',$root)!=='success')throw new SyncFailure(502);
        $items=[];
        foreach($xpath->query('shipmentTemplates/shipmentTemplate',$root) as $row){
            $name=$xpath->evaluate('normalize-space(templateName)',$row);
            if($name==='')continue;
            $items[]=['value'=>$name,'label'=>$name];
        }
        return $items;
    }

    private static function hepsiburada(array $config):array
    {
        $credentials=HepsiburadaCredentials::fromArray($config);
        $environment=HepsiburadaEnvironment::tryFrom($config['environment']??'production');
        if($environment===null)throw new \InvalidArgumentException('Hepsiburada bağlantı ortamını kontrol edin.');
        $http=new StockGatewayHttp();
        $headers=['Authorization: Basic '.base64_encode($credentials->username.':'.$credentials->serviceKey),'User-Agent: '.$credentials->userAgent];
        $merchant=rawurlencode($credentials->merchantId);
        $deadline=time()+18;
        $response=$http->request('GET',$environment->listingOrigin().'/listings/merchantid/'.$merchant.'?offset=0&limit=100',
            $headers,null,$deadline);
        $rows=$response['listings']??null;
        if(!is_array($rows))throw new MarketplaceStockFailure();
        $fields=[];
        $keys=['seller.deliveryProfile'=>['shippingProfileName','ShippingProfileName'],
            'seller.dispatchAddress'=>['shippingAddressLabel','ShippingAddressLabel'],
            'seller.returnAddress'=>['claimAddressLabel','ClaimAddressLabel']];
        foreach($rows as $row){
            foreach($keys as $field=>[$camel,$pascal]){
                $value=$row[$camel]??$row[$pascal]??null;
                if(!is_string($value)||trim($value)===''||mb_strlen($value)>250)continue;
                $fields[$field][$value]=['value'=>$value,'label'=>$value];
            }
        }
        try{
            $choices=$http->request('GET',$environment->shippingOrigin().'/profiles/'.$merchant,$headers,null,$deadline)['profiles']??null;
            if(is_array($choices)&&array_is_list($choices)){
                foreach($choices as $choice){
                    $name=$choice['profileName']??$choice['name']??null;
                    if(is_string($name)&&trim($name)!==''&&mb_strlen($name)<251)
                        $fields['seller.deliveryProfile'][$name]=['value'=>$name,'label'=>$name];
                }
            }
        }catch(MarketplaceStockFailure $failure){
            if(empty($fields))throw $failure;
        }
        return ['fields'=>array_map('array_values',$fields)];
    }

    private static function pttavm(array $config):array
    {
        $result=(new StockGatewayHttp())->request('GET','https://integration-api.pttavm.com/api/v1/shipping/cargo-profiles',
            ['Api-Key: '.$config['apiKey'],'Access-Token: '.$config['accessToken'],'Content-Type: application/json','X-Correlation-Id: '.bin2hex(random_bytes(16))],
            null,time()+16);
        if(!is_array($result['cargoProfiles']??null))throw new MarketplaceStockFailure();
        $items=[];
        foreach($result['cargoProfiles'] as $row){
            if(!isset($row['id'],$row['name'])||!is_int($row['id'])||!is_string($row['name']))continue;
            $items[]=['value'=>(string)$row['id'],'label'=>$row['name']];
        }
        return ['items'=>$items];
    }
}

<?php
declare(strict_types=1);
namespace Omnigo;

final class PttavmInvoiceGateway
{
    public function __construct(private QuestionReadTransport $transport=new QuestionReadTransport()){}
    public function read(array $config,string $order,string $line,int $deadline):bool
    {
        $rows=$this->request($config,$order,'',$deadline);if(!array_is_list($rows)||count($rows)!==1||($rows[0]['siparisNo']??null)!==$order)throw new SyncFailure(422);
        if(mb_strtolower(trim($rows[0]['tedarikciFirmaAdi']??''))!==mb_strtolower(trim($config['storeName']??''))||trim($config['storeName']??'')==='')throw new SyncFailure(403);
        $matches=array_values(array_filter($rows[0]['siparisUrunler']??[],fn($r)=>(string)($r['lineItemId']??'')===$line));
        if(count($matches)!==1||!is_bool($matches[0]['isInvoice']??null))throw new SyncFailure(422);
        if(in_array($matches[0]['siparisDurumu']??'', ['iptal','odeme_gecersiz','iade','gondericisine_teslim_edildi'],true))throw new \DomainException('İptal veya iade edilmiş siparişe fatura gönderilemez.');
        return $matches[0]['isInvoice'];
    }
    public function send(array $config,string $order,string $line,string $pdf,int $deadline):void
    {
        if(!preg_match('/^[1-9][0-9]{0,17}$/D',$line))throw new SyncFailure(422);
        $reply=$this->request($config,$order,'/invoice',$deadline,json_encode(['lineItemId'=>[(int)$line],'content'=>base64_encode($pdf),'url'=>null],JSON_THROW_ON_ERROR));
        if(($reply['success']??null)!==true)throw new \DomainException('PttAVM faturayı kabul etmedi.');
    }
    private function request(array $config,string $order,string $suffix,int $deadline,?string $body=null):array
    {
        if(empty($config['enabled'])||!preg_match('/^[A-Za-z0-9_-]{1,180}$/D',$order))throw new SyncFailure(422);
        foreach(['apiKey','accessToken'] as $key)if(!is_string($config[$key]??null)||trim($config[$key])===''||preg_match('/[\r\n]/',$config[$key]))throw new SyncFailure(422);
        $headers=['Api-Key: '.$config['apiKey'],'Access-Token: '.$config['accessToken'],'Content-Type: application/json','X-Correlation-Id: '.bin2hex(random_bytes(16))];
        try{$data=json_decode($this->transport->read('https://integration-api.pttavm.com/api/v1/orders/'.rawurlencode($order).$suffix,$headers,$deadline,$body),true,64,JSON_THROW_ON_ERROR);}
        catch(\JsonException){throw new SyncFailure(502);}
        if(!is_array($data))throw new SyncFailure(422);return $data;
    }
}

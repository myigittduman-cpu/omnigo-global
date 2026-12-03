<?php
declare(strict_types=1);
namespace Omnigo;

final class CommerceWorker
{
    private CommerceQueue $queue;
    private CommerceConnections $connections;
    public function __construct(private Database $db,private DeliveryCipher $cipher,private CommerceTransport $http,private string $origin)
    {$this->queue=new CommerceQueue($db,$cipher);$this->connections=new CommerceConnections($db,$cipher);}
    public function run():bool
    {
        $row=$this->queue->claim();if(!$row)return false;
        try{
            $company=(int)$row['company_id'];$connection=$this->connections->read($company,$row['provider']);
            if(!$connection||$connection['version']!==(int)$row['connection_version'])throw new CommerceFailure('Bağlantı değişti; işlemi güncel test hesabıyla yeniden başlatın.');
            $c=$connection['configuration'];$p=$this->queue->payload($row);$oid='OG'.$row['job_key'];
            if($row['operation']==='checkout'){
                $p['configuration']=$c;if($this->db->run("UPDATE commerce_jobs SET payload=? WHERE job_key=? AND state='running' AND lease_token=? AND lease_until>=?",[$this->cipher->seal($company,'commerce-job:'.$row['job_key'],$p),$row['job_key'],$row['lease_token'],time()])->rowCount()!==1)throw new CommerceFailure('Aktarım kilidi sona erdi.');
                $callback=$this->origin.'/api/commerce/callback/'.$row['provider'].'?job='.$row['job_key'];
                $result=$row['provider']==='paytr'?(new PaytrGateway($this->http))->initialize($c,$p,$oid,$this->origin.'/commerce-setup.html?company='.$company):(new IyzicoGateway($this->http))->initialize($c,$p,$oid,$callback);
            }elseif($row['provider']==='iyzico'&&$row['operation']==='retrieve'){
                $parent=$this->queue->internal($company,$p['paymentJob']);$result=(new IyzicoGateway($this->http))->retrieve($p['configuration'],'OG'.$parent['job_key'],$p['token'],$p['amountCents']);
                TransactionRetry::run($this->db,function()use($row,$parent,$result){$this->queue->requireLease($row);(new CommercePayments($this->db,$this->cipher))->settle($parent['job_key'],$result['paymentStatus']);$this->queue->complete($row,$result);});return true;
            }elseif($row['provider']==='parasut'){
                $gateway=new ParasutGateway($this->http);
                if($row['operation']==='oauth'){
                    $tokens=$gateway->token($c,['grant_type'=>'authorization_code','code'=>$p['code'],'redirect_uri'=>$p['redirect'],'code_verifier'=>$p['verifier']]);$c=[...$c,...$tokens];$gateway->scope($c);
                    $this->saveTokens($row,$c);$result=['authorized'=>true,'testMode'=>true];
                }else{
                    $refreshed=false;
                    if(($c['expiresAt']??0)<time()+45){$c=$this->refresh($gateway,$c,$row);$refreshed=true;}
                    if(($p['source']??'')==='marketplace'){$fresh=CommerceInvoice::source($this->db,$company,$p['orderId']);if(!hash_equals($p['sourceHash'],$fresh['hash']))throw new CommerceFailure('Kaynak sipariş değişti; fatura önizlemesini yeniden hazırlayın.');}
                    if(($p['source']??'')==='website'){$fresh=CommerceInvoice::websiteSource($this->db,$this->cipher,$company,$p['paymentJob']);if(!hash_equals($p['sourceHash'],$fresh['hash']))throw new CommerceFailure('Kaynak site ödemesi değişti; fatura önizlemesini yenileyin.');}
                    $operation=match($row['operation']){
                        'inventory_read'=>fn(array $configuration)=>(new ParasutInventory($this->http))->read($configuration,$p['productId'],$p['warehouseId']),
                        'stock_preview'=>fn(array $configuration)=>(new ParasutStockPreview($this->db,$this->http))->run($company,$configuration,$p['warehouseId'],$p['products']),
                        'invoice'=>fn(array $configuration)=>$gateway->invoice($configuration,$p['document'],CommerceInvoice::uuid($row['job_key'])),
                        default=>throw new CommerceFailure('Paraşüt işlemi desteklenmiyor.'),
                    };
                    try{$result=$operation($c);}
                    catch(CommerceFailure $error){if($error->status!==401||$refreshed)throw $error;$c=$this->refresh($gateway,$c,$row);$result=$operation($c);}
                }
            }else throw new CommerceFailure('Aktarım işlemi desteklenmiyor.');
            $this->queue->complete($row,$result);
        }catch(\Throwable $error){$this->queue->fail($row,$error);}return true;
    }
    private function refresh(ParasutGateway $gateway,array $config,array $row):array
    {
        if(empty($config['refreshToken'])||($config['refreshExpiresAt']??0)<=time())throw new CommerceFailure('Paraşüt test hesabını yeniden yetkilendirin.');
        $config=[...$config,...$gateway->token($config,['grant_type'=>'refresh_token','refresh_token'=>$config['refreshToken']])];$this->saveTokens($row,$config);return $config;
    }
    private function saveTokens(array $row,array $config):void
    {
        TransactionRetry::run($this->db,function()use($row,$config){$current=$this->db->one('SELECT version FROM commerce_connections WHERE company_id=? AND provider=?'.$this->db->lock(),[$row['company_id'],'parasut']);
            $job=$this->db->one('SELECT state,lease_token,lease_until FROM commerce_jobs WHERE job_key=?'.$this->db->lock(),[$row['job_key']]);
            if(!$current||(int)$current['version']!==(int)$row['connection_version']||!$job||$job['state']!=='running'||$job['lease_token']!==$row['lease_token']||$job['lease_until']<time())throw new CommerceFailure('Yetki kaydı değişti; yeniden doğrulayın.');
            $this->connections->write((int)$row['company_id'],'parasut',$config,(int)$current['version']);});
    }
}

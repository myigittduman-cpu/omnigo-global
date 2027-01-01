<?php
declare(strict_types=1);
namespace Omnigo;

/** Bounded read jobs: Pazarama monthly windows, Mirakl one full scan per day. */
final class FinanceAdapter implements ScheduledReadAdapter
{
    // The worker shares 12 seconds across providers. Leave the 8-second connection
    // timeout and two seconds for reading before spending the daily scan.
    private const KOCTAS_MIN_SECONDS=10;
    private const KOCTAS_INTERVAL=86400;
    private int $delay=60;
    public function __construct(private Database $db,private IntegrationVault $vault,private string $provider,private ?FinanceClient $reader=null,private ?PazaramaAuthClient $auth=null)
    {if(!in_array($provider,['pazarama','koctas'],true))throw new \InvalidArgumentException('Pazaryeri geçersiz.');}
    public function nextDelay(): int{return $this->delay;}
    public function syncReadOnly(int $companyId,int $deadline): void
    {
        $this->delay=60;$config=$this->vault->get($companyId,$this->provider);if(!$config||empty($config['enabled']))throw new SyncFailure(403);
        $revision=hash('sha256',json_encode($config,JSON_THROW_ON_ERROR));$store=new FinanceStore($this->db);$before=$store->state($companyId,$this->provider);$state=$before?json_decode($before['payload'],true,64,JSON_THROW_ON_ERROR):[];
        if(($state['nextRequestAt']??0)>time()){$this->delay=$state['nextRequestAt']-time();return;}
        $previous=$state;
        $zone=new \DateTimeZone('Europe/Istanbul');$today=new \DateTimeImmutable('today',$zone);
        if(($state['revision']??null)!==$revision)unset($state['scan']);
        if(empty($state['scan'])){
            $from=$today->modify('-90 days')->format('Y-m-d');
            $pending=$this->db->one("SELECT MIN(transaction_date) AS first_date FROM finance_entries WHERE company_id=? AND provider=? AND state='pending'",[$companyId,$this->provider]);
            if(!empty($pending['first_date']))$from=min($from,$pending['first_date']);
            $state['scan']=['from'=>$from,'to'=>$today->format('Y-m-d'),'window'=>$from,'entries'=>[],'cursor'=>null,'visited'=>[]];
        }
        $state['revision']=$revision;$scan=$state['scan'];$reader=$this->reader??new FinanceClient();
        $stage='authentication';$http=null;$curlCode=null;
        if($this->provider==='koctas'){
            if($deadline-time()<self::KOCTAS_MIN_SECONDS)throw new ProviderRequestDeferred(time()+15);
            // Persist before the request, so a crashed process cannot repeat today's scan.
            $state['nextRequestAt']=time()+self::KOCTAS_INTERVAL;$state['phase']='reading';
            $this->commit($companyId,$before,$revision,$state,null);
            // Only our own reservation may be completed or withdrawn.
            $before=['version'=>(int)($before['version']??0)+1];
            // A slow database lock can exhaust the slot. We know no request has left yet.
            if($deadline-time()<self::KOCTAS_MIN_SECONDS){
                $this->commit($companyId,$before,$revision,$previous,null);
                throw new ProviderRequestDeferred(time()+15);
            }
            $stage='configuration';
        }
        try{
            if($this->provider==='pazarama'){
                $end=min((new \DateTimeImmutable($scan['window'],$zone))->modify('+29 days')->format('Y-m-d'),$scan['to']);
                $data=($this->auth??new PazaramaAuthClient())->readVerified(PazaramaCredentials::fromArray($config),$deadline,
                    static function(string $token) use (&$stage,$reader,$scan,$end,$deadline): array {
                        $stage='read';
                        return $reader->pazarama($token,$scan['window'],$end,$deadline);
                    });
                $complete=$end===$scan['to'];
                $stage='dates';foreach($data['entries'] as $entry)if($entry['transactionDate']<$scan['window']||$entry['transactionDate']>$end)throw new SyncFailure(422);
                $scan['window']=(new \DateTimeImmutable($end,$zone))->modify('+1 day')->format('Y-m-d');
            }else{
                $data=$reader->koctas($config,$scan['from'],$scan['cursor'],$deadline,
                    static function(string $phase,?int $status,?int $errno=null)use(&$stage,&$http,&$curlCode):void{
                        $stage=$phase;$http=$status;$curlCode=$errno;
                    });
                $stage='pagination';$complete=$data['cursor']===null;
                if(!$complete&&(in_array($data['cursor'],$scan['visited'],true)||count($scan['visited'])>=100))throw new SyncFailure(422);
                if(!$complete)$scan['visited'][]=$data['cursor'];$scan['cursor']=$data['cursor'];
            }
            $stage='unique';foreach($data['entries'] as $entry){if(isset($scan['entries'][$entry['key']]))throw new SyncFailure(422);$scan['entries'][$entry['key']]=$entry;}
            if(count($scan['entries'])>10000)throw new SyncFailure(422);
            $this->delay=$complete?($this->provider==='koctas'?self::KOCTAS_INTERVAL:21600):60;
            // A rolled-back publish must not advance lastSuccessAt in the failure record.
            $next=$state;$next['phase']=$complete?'ready':'syncing';$next['nextRequestAt']=time()+$this->delay;
            unset($next['failure'],$next['failureStage'],$next['failureHttp'],$next['failureType'],$next['driverCode'],$next['failureCurl'],$next['failureCode']);
            if($complete){$next['lastSuccessAt']=gmdate('c');unset($next['scan']);}else $next['scan']=$scan;
            $stage='commit';$this->commit($companyId,$before,$revision,$next,$complete?$scan:null);
        }catch(\Throwable $error){
            $wait=max($this->provider==='koctas'?self::KOCTAS_INTERVAL:60,$error instanceof SyncFailure?$error->retryAfter:0);
            $code=$error instanceof SyncFailure?$error->httpStatus:null;
            $state['failureStage']=$stage;
            $state['failureHttp']=$this->provider==='koctas'?$http:$code;
            $state['failureType']=get_class($error);
            $state['driverCode']=$error instanceof \PDOException?($error->errorInfo[1]??null):null;
            $state['phase']='retry';$state['failure']='Finans kayıtları alınamadı; son başarılı aktarım korunuyor.';
            $state['nextRequestAt']=time()+$wait;
            if($this->provider==='koctas'){
                unset($state['scan']);
                $state['failureCode']=$code;
                $state['failureCurl']=$curlCode;
            }
            $this->commit($companyId,$before,$revision,$state,null);
            throw new SyncFailure($code??503,$wait);
        }
    }
    private function commit(int $company,?array $before,string $revision,array $state,?array $scan): void
    {
        $this->db->transaction(function()use($company,$before,$revision,$state,$scan){
            $this->db->one('SELECT id FROM companies WHERE id=?'.$this->db->lock(),[$company]);$store=new FinanceStore($this->db);$current=$store->state($company,$this->provider);
            if(($current['version']??0)!==($before['version']??0)||hash('sha256',json_encode($this->vault->get($company,$this->provider),JSON_THROW_ON_ERROR))!==$revision)throw new SyncFailure(409);
            if($scan){
                if($this->provider==='koctas')$state['billingSummary']=MiraklFinanceSummary::daily($scan['entries']);
                $store->publish($company,$this->provider,array_values($scan['entries']),$scan['from'],$scan['to']);
                $state['publishedConnection']=(new UpcomingPayoutStore($this->db))->connection($company,$this->provider);
                $state['publishedFrom']=$scan['from'];
                $state['publishedThrough']=$scan['to'];
            }
            $store->writeState($company,$this->provider,$state,$current);
        });
    }
}

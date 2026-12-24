<?php
declare(strict_types=1);
namespace Omnigo;

/** Isolated shadow ledger. No marketplace credentials, commands or price queue dependencies. */
final class SmartPriceSimulation
{
    private const WEEK = 7 * 86400;
    private const FIELDS = ['enabled','strategy','costCents','expenseCents','commissionBps','marginBps',
        'floorCents','ceilingCents','differenceCents','maxDropBps','maxChanges','intervalMinutes'];

    public function __construct(private readonly string $directory, private readonly \Closure $readRows) {}

    public static function create(Database $db): self
    {
        return new self(dirname(__DIR__).'/storage/smart-prices', (new SmartPriceSource($db))->rows(...));
    }

    public function handle(Security $security, array $user, string $method): never
    {
        Security::admin($user);
        if (!empty($user['websiteOnly']) || !empty($user['website_only'])) Http::fail(403,'Yönetici hesabı gerekli.');
        if (!in_array($method,['GET','POST'],true)) Http::fail(405,'İşlem desteklenmiyor.');
        $input = $method==='GET' ? $_GET : Http::body(4096,true);
        $company = $security->company($user,$input['company']??null);
        $provider = $input['provider']??null;
        if (!is_string($provider) || $provider==='Shopify' || !in_array($provider,MarketplaceCatalog::LABELS,true))
            Http::fail(400,'Geçerli bir pazaryeri seçin.');
        $command = $method==='GET' ? [] : $input;
        if ($method==='POST' && !in_array($command['action']??null,['save','run','pause','resume'],true))
            Http::fail(400,'Yalnızca simülasyon işlemleri desteklenir.');
        header('Cache-Control: no-store');
        Http::json($this->process($company,$provider,$command,(int)$user['id'],time()));
    }

    private function load(string $path): array
    {
        if (!is_file($path)) return ['revision'=>0,'startedAt'=>null,'endsAt'=>null,'paused'=>false,'channels'=>[]];
        $bytes=file_get_contents($path);
        if ($bytes===false) throw new \RuntimeException('Simulation read failed');
        $state=json_decode($bytes,true,32,JSON_THROW_ON_ERROR);
        if (!isset($state['revision'],$state['channels'],$state['paused']) || !is_array($state['channels'])
            || !array_key_exists('startedAt',$state) || !array_key_exists('endsAt',$state)
            || ($state['startedAt']===null ? $state['endsAt']!==null : $state['endsAt']!==$state['startedAt']+self::WEEK))
            throw new \RuntimeException('Invalid simulation state');
        return $state;
    }

    private function write(string $path, array $state): void
    {
        $bytes=json_encode($state,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
        $temp=tempnam($this->directory,'pending-');
        if (!$temp) throw new \RuntimeException('Simulation temporary file unavailable');
        try {
            if (!chmod($temp,0600) || file_put_contents($temp,$bytes)!==strlen($bytes) || !rename($temp,$path))
                throw new \RuntimeException('Simulation write failed');
        } finally {
            if (is_file($temp)) unlink($temp);
        }
    }

    private function view(array $state,int $company,string $provider): array
    {
        $items=array_values($state['channels'][$provider]??[]);
        unset($state['channels']);
        return ['company'=>$company,'provider'=>$provider,'items'=>$items,'simulationOnly'=>true]+$state;
    }

    public function process(int $company,string $provider,array $command,int $actor,int $now): array
    {
        if ($company<1) throw new \InvalidArgumentException('Invalid store');
        $path=$this->directory.'/'.$company.'.json';
        if (!$command) return $this->view($this->load($path),$company,$provider);
        $action=$command['action']??'';
        $worker=$action==='tick' && PHP_SAPI==='cli' && $actor===0;
        if (!$worker && ($actor<=0 || !in_array($action,['save','pause','resume','run'],true)))
            Http::fail(400,'Geçersiz simülasyon işlemi.');
        if (!is_dir($this->directory) && !mkdir($this->directory,0700,true) && !is_dir($this->directory))
            throw new \RuntimeException('Simulation storage unavailable');
        $lock=fopen($path.'.lock','c');
        if (!$lock) throw new \RuntimeException('Simulation lock unavailable');
        try {
            if (!flock($lock,LOCK_EX|LOCK_NB)) Http::fail(409,'Simülasyon meşgul. Tekrar deneyin.');
            $state=$this->load($path);
            if ($state['endsAt']!==null && $now>=$state['endsAt']) {
                if ($worker) return [];
                Http::fail(409,'Yedi günlük simülasyon tamamlandı. Yalnızca raporlar açık.');
            }
            if (!$worker && ($command['revision']??null)!==$state['revision'])
                Http::fail(409,'Kurallar değişti. Ekranı yeniden açın.');
            if ($action==='pause'||$action==='resume') {
                $state['paused']=$action==='pause';
            } else {
                if ($state['paused'] && $action!=='save') {
                    if ($worker) return [];
                    Http::fail(409,'Mağaza simülasyonu duraklatıldı.');
                }
                $items=$state['channels'][$provider]??[];
                if ($action==='save') {
                    $key=$command['listingKey']??null;
                    $rule=$command['rule']??null;
                    if (!is_string($key)||!preg_match('/^[a-f0-9]{64}$/D',$key)||!is_array($rule)
                        ||array_diff(array_keys($rule),self::FIELDS)||!SmartPriceEngine::valid($rule))
                        Http::fail(422,'İlan ve fiyat kuralı alanlarını kontrol edin.');
                    if (!isset($items[$key]) && array_sum(array_map('count',$state['channels']))>=50)
                        Http::fail(422,'Pilot mağaza başına en fazla 50 ilanı destekler.');
                    $rows=($this->readRows)($company,$provider,[$key]);
                    if (!isset($rows[$key]) && ($rule['enabled']||!isset($items[$key])))
                        Http::fail(409,'Etkin ilan doğrulanamadı. Listeyi yenileyin.');
                    $row=$rows[$key]??$items[$key];
                    $items[$key]=['listingKey'=>$key,'name'=>$row['name'],'sku'=>$row['sku'],'rule'=>$rule,
                        'editedBy'=>$actor,'editedAt'=>$now,'history'=>$items[$key]['history']??[]];
                    if ($rule['enabled'] && $state['startedAt']===null) {
                        $state['startedAt']=$now;
                        $state['endsAt']=$now+self::WEEK;
                    }
                    $keys=$rule['enabled']&&!$state['paused']?[$key]:[];
                } else {
                    $keys=[];
                    foreach ($items as $key=>$item) {
                        if (!$item['rule']['enabled']) continue;
                        if (count($item['history'])>=500) continue;
                        $last=$item['history'][array_key_last($item['history'])]['at']??0;
                        if ($now-$last>=($worker?$item['rule']['intervalMinutes']*60:60)) $keys[]=$key;
                    }
                    if (!$keys) {
                        if ($worker) return [];
                        Http::fail(409,'Etkin ilan seçin veya son kontrolden sonra bir dakika bekleyin.');
                    }
                    $rows=($this->readRows)($company,$provider,$keys);
                }
                foreach ($keys as $key) {
                    $row=$rows[$key]??[];
                    $item=$items[$key];
                    if (isset($row['sku']) && $row['sku']!==$item['sku']) $row['blocked']='İlanın stok kodu değişti.';
                    $history=&$items[$key]['history'];
                    // Reserve enough space for the rest of the scheduled pilot.
                    if (!$worker && count($history)>=500-(int)ceil(($state['endsAt']-$now)/1800))
                        Http::fail(429,'Manuel kontrol sınırına ulaşıldı. Planlanan kontroller devam eder.');
                    if (count($history)>=500) Http::fail(409,'Bu ilan için pilot kayıt sınırına ulaşıldı.');
                    $decision=SmartPriceEngine::decide($row,$item['rule'],$history,$now);
                    $history[]=$decision+['at'=>$now,'actor'=>$actor,'priceCents'=>$row['priceCents']??null,
                        'competitorCents'=>$row['competitorCents']??null,'competitorAt'=>$row['competitorAt']??null,
                        'ruleRevision'=>$item['editedAt'],'strategy'=>$item['rule']['strategy']];
                    unset($history);
                }
                $state['channels'][$provider]=$items;
            }
            if (!$worker) {
                ++$state['revision'];
                $state['updatedBy']=$actor;
                $state['updatedAt']=$now;
            }
            $this->write($path,$state);
            return $worker?[]:$this->view($state,$company,$provider);
        } finally {
            fclose($lock);
        }
    }

    /** All work is bounded and separate from the live pricing pipeline. */
    public function tick(int $now): void
    {
        if (!is_dir($this->directory)) return;
        $deadline=microtime(true)+3;
        foreach (glob($this->directory.'/*.json')?:[] as $path) {
            $company=(int)basename($path,'.json');
            if ($company<1) continue;
            try {
                $state=$this->load($path);
                if ($state['paused']||$now>=($state['endsAt']??0)) continue;
                foreach (array_keys($state['channels']) as $provider) {
                    if (microtime(true)>=$deadline) return;
                    $due=false;
                    foreach ($state['channels'][$provider] as $item) {
                        $last=$item['history'][array_key_last($item['history'])]['at']??0;
                        if ($item['rule']['enabled'] && $now-$last>=$item['rule']['intervalMinutes']*60) {
                            $due=true;
                            break;
                        }
                    }
                    if (!$due) continue;
                    $this->process($company,$provider,['action'=>'tick'],0,$now);
                }
            } catch (\Throwable $e) {
                error_log('Smart price simulation skipped: '.get_class($e));
            }
        }
    }
}

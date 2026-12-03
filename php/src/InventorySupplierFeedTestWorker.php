<?php
declare(strict_types=1);
namespace Omnigo;

/** Periodic, test-only XML snapshots. Product tables and connector credentials are only read. */
final class InventorySupplierFeedTestWorker
{
    public function __construct(
        private Database $db,private string $storage,private \Closure $source,private ?\Closure $clock=null
    ){}

    public function run(array $profile):string
    {
        if(($profile['enabled']??false)!==true)return 'disabled';
        $company=$profile['company']??null;$feed=$profile['id']??null;$interval=$profile['interval']??900;
        if(($profile['mode']??null)!=='test'||!is_int($company)||$company<1||!is_string($feed)||!preg_match('/^[a-z0-9][a-z0-9_-]{0,31}$/D',$feed)||!is_int($interval)||$interval<300||$interval>86400||!is_array($profile['mapping']??null))
            throw new \InvalidArgumentException('XML kaynağı için test firması, kimliği, periyot ve alan eşleştirmesi gerekir.');
        InventorySupplierFeed::mapping($profile['mapping']);
        if(!$this->db->one('SELECT id FROM companies WHERE id=?',[$company]))throw new \OutOfBoundsException('XML test firması bulunamadı.');
        if(!is_dir($this->storage)&&!mkdir($this->storage,0700,true)&&!is_dir($this->storage))throw new \RuntimeException('XML test çalışma alanı oluşturulamadı.');
        $stem=$this->storage.DIRECTORY_SEPARATOR.$company.'-'.$feed;
        $lock=fopen($stem.'.lock','c');
        if(!$lock)throw new \RuntimeException('XML test kilidi açılamadı.');
        try{
            if(!flock($lock,LOCK_EX|LOCK_NB))return 'locked';
            return $this->runLocked($stem.'.json',$profile,$company,$interval);
        }finally{fclose($lock);}
    }

    private function runLocked(string $statusFile,array $profile,int $company,int $interval):string
    {
        $now=$this->clock?($this->clock)():time();
        $revision=hash('sha256',json_encode($profile,JSON_THROW_ON_ERROR));
        $status=is_file($statusFile)?json_decode(file_get_contents($statusFile),true,20,JSON_THROW_ON_ERROR):[];
        if(($status['revision']??null)===$revision&&($status['nextRun']??0)>$now)return 'waiting';
        $same=($status['revision']??null)===$revision;
        $last=$same?($status['lastSuccess']??null):null;
        try{
            $bytes=($this->source)($profile);
            $rows=InventorySupplierFeed::parse($bytes,$profile['mapping']);
            $digest=hash('sha256',json_encode($rows,JSON_THROW_ON_ERROR));
            $preview=$this->preview($company,$rows);
            $outcome=($last['digest']??null)===$digest?'unchanged':'updated';
            $last=['checkedAt'=>$now,'digest'=>$digest,'total'=>count($rows),'preview'=>$preview];
            $next=['revision'=>$revision,'state'=>$outcome,'nextRun'=>$now+$interval,'failures'=>0,'lastSuccess'=>$last];
        }catch(\RuntimeException|\InvalidArgumentException|\DomainException $error){
            $failures=min(8,($same?($status['failures']??0):0)+1);
            $retry=max(60,min($interval,60*(2**($failures-1))));
            $next=['revision'=>$revision,'state'=>'failed','nextRun'=>$now+$retry,'failures'=>$failures,'lastSuccess'=>$last,
                'error'=>$error instanceof \DomainException?'XML kaynağını veya belge biçimini kontrol edin.':'XML test aktarımı tamamlanamadı.'];
        }
        $bytes=json_encode($next,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
        $tmp=$statusFile.'.'.bin2hex(random_bytes(8)).'.tmp';
        try{
            if(file_put_contents($tmp,$bytes,LOCK_EX)!==strlen($bytes)||!rename($tmp,$statusFile))throw new \RuntimeException('XML test sonucu kaydedilemedi.');
        }finally{if(is_file($tmp))unlink($tmp);}
        return $next['state'];
    }

    private function preview(int $company,array $rows):array
    {
        $sample=array_slice($rows,0,50);$input=[];
        foreach($sample as $index=>$row)if($row['state']===null)$input[$index]=(object)['sku'=>$row['sku'],'barcode'=>$row['barcode']];
        $matches=$input?array_combine(array_keys($input),(new InventorySupplierXmlPreview($this->db))->compare($company,array_values($input))):[];
        foreach($sample as $index=>&$row){
            if(isset($matches[$index]))$row=[...$row,...$matches[$index]];
        }unset($row);
        return $sample;
    }
}

<?php
declare(strict_types=1);

use Omnigo\{SmartPriceSimulation,HttpError,Security};
require dirname(__DIR__).'/bootstrap.php';

$directory=sys_get_temp_dir().'/smart-sandbox-'.bin2hex(random_bytes(10));
$key=str_repeat('a',64);
$base=1750000000;
$calls=0;
$clock=$base;
$source=static function(int $store,string $provider,array $keys)use(&$calls,&$clock,$key):array{
    ++$calls;
    if ($store!==2||$provider!=='Trendyol'||$keys!==[$key]) return [];
    return [$key=>['name'=>'Example','sku'=>'ABC','active'=>true,'blocked'=>'','priceCents'=>10000,
        'competitorCents'=>9800,'competitorAt'=>gmdate('c',$clock),'buyboxWon'=>false]];
};
$sim=new SmartPriceSimulation($directory,$source);
$assert=static function(bool $ok):void{if(!$ok)throw new RuntimeException('Simulation assertion failed');};
$reject=static function(Closure $fn,int $status)use($assert):void{
    try{$fn();}catch(HttpError $e){$assert($e->getCode()===$status);return;}
    throw new RuntimeException('Unexpected action accepted');
};
$rule=['strategy'=>'below','enabled'=>true,'costCents'=>6000,'expenseCents'=>200,'commissionBps'=>1000,
    'floorCents'=>7500,'ceilingCents'=>12000,'marginBps'=>800,'maxDropBps'=>400,'differenceCents'=>100,
    'intervalMinutes'=>30,'maxChanges'=>3];
$save=['action'=>'save','rule'=>$rule,'listingKey'=>$key,'revision'=>0];
try{
    $reject(fn()=>Security::admin(['role'=>'client']),403);
    $assert($sim->process(2,'Trendyol',[],1,$base)['startedAt']===null);
    $reject(fn()=>$sim->process(3,'Trendyol',$save,1,$base),409);
    $reject(fn()=>$sim->process(2,'n11',$save,1,$base),409);
    $reject(fn()=>$sim->process(2,'Trendyol',['action'=>'publish'],1,$base),400);
    $reject(fn()=>$sim->process(2,'Trendyol',['rule'=>$rule+['send'=>true]]+$save,1,$base),422);
    $result=$sim->process(2,'Trendyol',$save,1,$base);
    $assert($result['simulationOnly']&&$result['endsAt']===$base+604800&&$result['items'][0]['history'][0]['suggestedCents']===9700);
    $reject(fn()=>$sim->process(2,'Trendyol',$save,1,$base),409);
    $assert(!$sim->process(3,'Trendyol',[],1,$base)['items']&&!$sim->process(2,'n11',[],1,$base)['items']);
    $count=$calls;
    $sim->tick($base+1799);
    $assert($calls===$count);
    $sim->process(2,'Trendyol',['action'=>'pause','revision'=>1],1,$base+1799);
    $sim->tick($base+1800);
    $assert($calls===$count);
    $sim->process(2,'Trendyol',['action'=>'resume','revision'=>2],1,$base+1800);
    for($i=1;$i<336;$i++){
        $clock=$base+1800*$i;
        $sim->tick($clock);
    }
    $count=$calls;
    $sim->tick($base+604800);
    $sim->tick($base+900000);
    $assert($calls===$count);
    $report=$sim->process(2,'Trendyol',[],1,$base+604800);
    $assert(count($report['items'][0]['history'])===336&&$report['endsAt']===$base+604800);
    foreach(['save','run','resume'] as $action)
        $reject(fn()=>$sim->process(2,'Trendyol',['revision'=>3,'action'=>$action]+$save,1,$base+604800),409);
    echo "Simulation only: 336 intervals, tenant and channel isolation, revisions, pause and seven-day hard stop passed.\n";
} finally {
    foreach (glob($directory.'/*')?:[] as $file) unlink($file);
    if(is_dir($directory))rmdir($directory);
}

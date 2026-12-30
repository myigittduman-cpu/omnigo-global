<?php
declare(strict_types=1);
use Omnigo\{CommerceFailure,FiestaParasutWatch};
require dirname(__DIR__).'/bootstrap.php';
function checkWatch(bool $ok):void{if(!$ok)throw new RuntimeException('Inventory watch check failed');}
$dir=sys_get_temp_dir().'/watch-'.bin2hex(random_bytes(12));
if(!mkdir($dir,0700))throw new RuntimeException('Test directory unavailable');
$file=$dir.'/state.json';
try{
    $watch=new FiestaParasutWatch($file);
    $start=time();
    $snapshot=['company'=>4,'warehouse'=>'991','time'=>$start-2000,'stats'=>['total'=>644,'archived'=>149]];
    $calls=[];$changed='a';$products=495;
    $probe=static function(string $resource)use(&$calls,&$changed,&$products):array{
        $calls[]=$resource;
        return ['page'=>1,'total'=>$resource==='products'?$products:30,'rows'=>array_fill(0,25,['sku'=>'PRIVATE','key'=>$changed])];
    };
    $refreshes=[];
    $refresh=static function(int $time)use(&$refreshes):void{$refreshes[]=$time;};
    checkWatch($watch->status($start)===null);
    try{$watch->check($start,['company'=>2]+$snapshot,$probe,$refresh);throw new RuntimeException('Foreign store read');}catch(CommerceFailure){}
    checkWatch($watch->check($start,$snapshot,$probe,$refresh)==='checked');
    checkWatch($watch->check($start+300,$snapshot,$probe,$refresh)==='recent');
    checkWatch($watch->check($start+900,$snapshot,$probe,$refresh)==='checked');
    checkWatch(!$refreshes&&$calls===['movements','products']);
    $changed='b';
    checkWatch($watch->check($start+1800,$snapshot,$probe,$refresh)==='updated');
    checkWatch($refreshes===[$snapshot['time']]);
    $products=496;
    checkWatch($watch->check($start+2700,$snapshot,$probe,$refresh)==='updated');
    $changed='c';
    checkWatch($watch->check($start+3600,$snapshot,$probe,$refresh)==='waiting');
    checkWatch(count($refreshes)===2&&$watch->status($start+3600)['state']==='waiting');
    checkWatch(!str_contains(file_get_contents($file),'PRIVATE'));
    $snapshot['time']=$start+3900;
    checkWatch($watch->check($start+4600,$snapshot,$probe,$refresh)==='waiting');
    checkWatch($watch->check($start+87000,$snapshot,$probe,$refresh)==='waiting');
    checkWatch($watch->check($start+90000,$snapshot,$probe,$refresh)==='updated');
    checkWatch($watch->status($start+90000)['state']==='ready'&&$watch->status($start+93000)['state']==='stale');
    try{$watch->check($start+93000,$snapshot,fn()=>['page'=>1,'total'=>5,'rows'=>[]],$refresh);
        throw new RuntimeException('Incomplete probe accepted');}catch(CommerceFailure){}
    checkWatch($watch->status($start+93001)['state']==='error'&&count($refreshes)===3);
    echo "Fiesta stock watch OK\n";
}finally{
    foreach([$file,$file.'.lock'] as $path)if(is_file($path))unlink($path);
    rmdir($dir);
}

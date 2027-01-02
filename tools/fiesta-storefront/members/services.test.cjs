'use strict';
// Validate the deployed service schemas on the server, without an account, provider or persistent write.
const fs=require('node:fs/promises');
const path=require('node:path');
const os=require('node:os');
const assert=require('node:assert/strict');
const {execFileSync}=require('node:child_process');
function sample(spec){
  const values={email:'test@example.invalid',host:'mail.example.invalid',id:'SAMPLE',chat:'-12345',days:'2',sender:'TEST',
    ga:'G-123ABC',ads:'AW-12345',digits:'12345',rate:'10',amount:'5.00',date:'2027-02-01',product:'sample'};
  return spec[2].map(([,type,choices])=>type==='multi'?[choices[0]]:type==='choice'?choices[0]:values[type]||'Example');
}
async function check(php,folder){
  const dir=await fs.mkdtemp(path.join(os.tmpdir(),'og-validation-'));
  try{
    const code=await fs.readFile(path.join(folder,'WebsiteRoutes.php'),'utf8');
    const start=code.indexOf('    private function serviceDraft('),end=code.indexOf('    public function ',start);
    assert(start>0&&end>start);
    const method=code.slice(start,end).replace('private function serviceDraft','public function serviceDraft');
    const definitions=JSON.parse(method.split("<<<'JSON'")[1].split('\nJSON,')[0]);
    const inputs=Object.entries(definitions).map(([id,spec])=>[id,sample(spec)]);
    assert.equal(inputs.length,19);
    const harness=`<?php
    declare(strict_types=1);
    namespace Omnigo;
    final class Http {
       public static array $request=[];
       public static function body(int $max):array{return self::$request;}
       public static function fail(int $n,string $msg):never{throw new \\RuntimeException($msg,$n);}
    }
    final class FiestaWebOrders {public static function matches(int $company,string $project):bool{return false;}}
    final class Routes {
    ${method}
    }
    $route=new Routes();
    foreach(json_decode(stream_get_contents(STDIN),true,20,JSON_THROW_ON_ERROR) as [$id,$input]){
        Http::$request=['revision'=>0,'validateOnly'=>true,'values'=>$input];
        $call=fn()=>$route->serviceDraft(8,str_repeat('a',32),$id,'PATCH',['payload'=>'{"catalog":[{"key":"sample"}]}']);
        if(!isset($call()['validation']))throw new \\RuntimeException('No diagnostic result');
        Http::$request['values'][0]=null;
        try{$call();throw new \\RuntimeException('Accepted an invalid value');}
        catch(\\RuntimeException $e){if($e->getCode()!==400)throw $e;}
    }
    echo "19 diagnostic forms validated, 19 invalid submissions blocked";
    `;
    const file=path.join(dir,'test.php');
    await fs.writeFile(file,harness);
    console.log(execFileSync(php,[file],{input:JSON.stringify(inputs),encoding:'utf8'}));
  }finally{
    await fs.rm(path.join(dir,'test.php'),{force:true});await fs.rmdir(dir);
  }
}
module.exports={sample};
if(require.main===module)check(...process.argv.slice(2)).catch(err=>{console.error(err.message.slice(0,300));process.exitCode=1;});

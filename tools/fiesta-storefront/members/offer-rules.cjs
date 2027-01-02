'use strict';
const fs=require('node:fs/promises');
const path=require('node:path');

function replace(value,from,to){
 if(value.split(from).length!==2)throw Error('Unexpected service revision near '+from.slice(0,38));
 return value.replace(from,()=>to);
}

function modules(text){
 text=replace(text,"'productSeo'=>[250,", "'productSeo'=>[1000,");
 for(const name of ['cartProducts','checkoutProducts']){
  const start="'"+name+"'=>[8,['product'=>'product','title'=>'short'";
  text=replace(text,start,start+",'start'=>'date?','end'=>'date?'");
 }
 text=replace(text,"'itemDiscount'=>[100,['product'=>'product',...$discount]]",
  "'itemDiscount'=>[100,['product'=>'product',...$discount,'rate'=>'percent?','fixedCents'=>'money?']]");
 // Existing records are left byte-for-byte compatible when no optional fields are supplied.
 text=replace(text,"                    $v=$record[$key]??'';",[
  "                    if($name==='itemDiscount'&&$key==='fixedCents'&&($record[$key]??'')==='')continue;",
  "                    if(in_array($name,['cartProducts','checkoutProducts'],true)&&in_array($key,['start','end'],true)&&($record[$key]??'')==='')continue;",
  "                    $v=$record[$key]??'';"
 ].join('\n'));
 const marker="                if(!empty($row['start'])";
 return replace(text,marker,[
  "                if($name==='itemDiscount'){",
  "                    $fixed=isset($row['fixedCents']);",
  "                    if($fixed===($row['rate']!=='')||($fixed&&$row['fixedCents']<1))Http::fail(400,'Yüzde veya sabit TL indiriminden yalnız birini girin.');",
  "                }",marker
 ].join('\n'));
}

function pricing(text){
 const marker="            $value=intdiv($base*$row['rate']+50,100);";
 return replace(text,marker,[
  "            if($type==='itemDiscount'&&isset($row['fixedCents'])){",
  "                // A single discount per matching line, never per unit or for an absent SKU.",
  "                $value=$row['fixedCents'];",
  "                if(!is_int($value)||$value<1||$value>=$base)continue;",
  "            }else{", '    '+marker, "            }"
 ].join('\n'));
}
async function build(source,output){
 for(const [file,apply] of [['WebsitePricing.php',pricing],['WebsiteModules.php',modules]]){
  const raw=await fs.readFile(path.join(source,file),'utf8');
  const eol=raw.includes('\r\n')?'\r\n':'\n';
  const result=apply(raw.replaceAll('\r\n','\n')).replaceAll('\n',eol);
  await fs.writeFile(path.join(output,file),result,{flag:'wx'});
 }
}
if(require.main===module)build(...process.argv.slice(2)).catch(error=>{console.error(error.message);process.exitCode=1;});
module.exports={modules,pricing};

<?php
declare(strict_types=1);
namespace Omnigo;
final class Http {
    public static function fail(int $code,string $message):never {throw new \DomainException($message,$code);}
}
final class WebsiteModel {
    public static function text(mixed $v,int $size):string {
        if(!is_string($v)||mb_strlen($v)>$size)throw new \DomainException('invalid text');
        return trim($v);
    }
}
function verify(bool $value):void {if(!$value)throw new \RuntimeException('Unexpected result at '.debug_backtrace()[0]['line']);}
function rejected(callable $fn):void {
    try{$fn();}catch(\DomainException $e){return;}
    throw new \RuntimeException('Expected refusal');
}
try {
    require $argv[1].'/WebsiteModules.php';
    require $argv[1].'/WebsitePricing.php';
    $products=$seo=[];
    for($i=0;$i<1001;$i++){
        $products[]=['title'=>'Test','sku'=>"SKU$i",'key'=>"product$i",'priceCents'=>10000];
        $seo[]=['product'=>"product$i",'title'=>"Başlık $i",'description'=>"Açıklama $i"];
    }
    $site=['shop'=>['pages'=>[]],'catalog'=>$products];
    $validate=fn($rows)=>WebsiteModules::validate($rows,$site);
    verify(count($validate(['productSeo'=>array_slice($seo,0,1000)])['productSeo'])===1000);
    rejected(fn()=>$validate(['productSeo'=>$seo]));
    rejected(fn()=>$validate(['productSeo'=>[$seo[0],$seo[0]]]));
    $base=['product'=>'product0','title'=>'Test'];
    $limited=$base+['start'=>'2026-01-01','end'=>'2026-01-02'];
    foreach(['cartProducts','checkoutProducts'] as $name){
        verify($validate([$name=>[$base,$limited]])===[$name=>[$base,$limited]]);
        rejected(fn()=>$validate([$name=>[['start'=>'2026-03-01']+$limited]]));
    }
    $row=$base+['threshold'=>0,'start'=>'','end'=>''];
    $percent=$base+['threshold'=>0,'rate'=>15,'start'=>'','end'=>''];
    $fixed=['rate'=>'','fixedCents'=>1250]+$row;
    $quote=function($offer,$items=['product0'=>2],$other=[],$coupon='')use($site,$validate){
        $data=$site+['modules'=>$validate(['itemDiscount'=>[$offer]]+$other)];
        $choices=WebsitePricing::options(['coupon'=>$coupon]);
        $q=WebsitePricing::quote($data,$items,'paytr',$choices);
        verify($q===WebsitePricing::quote($data,$items,'paytr',$choices,true));
        return $q['discountCents'];
    };
    verify($validate(['itemDiscount'=>[$percent]])===['itemDiscount'=>[$percent]]);
    verify($quote($percent)===3000);
    verify($quote($fixed)===1250);
    verify($quote($fixed,['product1'=>2])===0);
    verify($quote(['threshold'=>20001]+$fixed)===0);
    verify($quote(['end'=>'2023-01-01']+$fixed)===0);
    verify($quote(['fixedCents'=>20000]+$fixed)===0);
    $other=$percent;unset($other['product']);
    verify($quote($fixed,['product0'=>2],['offers'=>[$other]])===3000);
    verify($quote($fixed,['product0'=>2],['coupons'=>[['code'=>'ABC','rate'=>2]+$other]],'ABC')===400);
    foreach([$row,['fixedCents'=>-1]+$fixed,['rate'=>20]+$fixed,['fixedCents'=>0]+$fixed] as $bad)rejected(fn()=>$quote($bad));
    echo "Fixed discount, quote, dates, legacy campaign and SEO checks passed\n";
}catch(\Throwable $e){fwrite(STDERR,$e->getMessage().' @ '.$e->getLine());exit(1);}

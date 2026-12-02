<?php
declare(strict_types=1);
namespace Omnigo;

/** Biçimlendirme HTML olarak değil, sınırlandırılmış metin parçaları olarak saklanır. */
final class WebsiteRichText
{
    public const FONTS=['Segoe UI','Arial','Verdana','Tahoma','Trebuchet MS','Georgia','Times New Roman','Courier New'];
    public static function fields(array $site):array
    {
        $fields=[];
        foreach(['brand','tagline','heroTitle','heroText'] as $key)$fields[$key]=$site[$key];
        foreach(['catalog'=>['title','description','specifications'],'navigation'=>['label']] as $group=>$keys)
            foreach($site[$group] as $i=>$row)foreach($keys as $key)$fields["$group.$i.$key"]=$row[$key]??'';
        foreach(['categories'=>['label'],'pages'=>['title','body'],'advantages'=>['title','text'],'brands'=>['name','description'],'campaigns'=>['title','text','button'],'looks'=>['title','caption']] as $group=>$keys)
            foreach($site['shop'][$group] as $i=>$row)foreach($keys as $key)$fields["shop.$group.$i.$key"]=$row[$key]??'';
        foreach(['address','hours'] as $key)$fields['shop.contact.'.$key]=$site['shop']['contact'][$key];
        $fields['shop.footer.legalName']=$site['shop']['footer']['legalName'];
        return $fields;
    }
    public static function validate(mixed $input,array $site):array
    {
        if(is_object($input))$input=get_object_vars($input);
        if(!is_array($input)||count($input)>500)Http::fail(400,'Biçimlendirilmiş metin alanlarını kontrol edin.');
        $fields=self::fields($site);$result=[];$total=0;
        foreach($input as $path=>$document){
            if(!is_string($path)||!array_key_exists($path,$fields))Http::fail(400,'Metin biçimlendirmesi geçerli bir site alanına bağlı olmalı.');
            if(!is_array($document)||!array_is_list($document)||count($document)>150)Http::fail(400,'Metin paragraf sayısını kontrol edin.');
            $blocks=[];$plain=[];
            foreach($document as $block){
                if(is_object($block))$block=get_object_vars($block);
                if(!is_array($block))Http::fail(400,'Metin paragrafını kontrol edin.');
                $align=$block['align']??'left';$list=$block['list']??'none';$indent=$block['indent']??0;
                if(!in_array($align,['left','center','right','justify'],true)||!in_array($list,['none','bullet','number'],true)||!is_int($indent)||$indent<0||$indent>4)Http::fail(400,'Paragraf biçimini kontrol edin.');
                $runs=$block['runs']??[];if(!is_array($runs)||!array_is_list($runs)||count($runs)>500)Http::fail(400,'Metin parçası sayısını kontrol edin.');
                $safe=[];$text='';foreach($runs as $run){
                    if(is_object($run))$run=get_object_vars($run);
                    if(++$total>6000||!is_array($run))Http::fail(400,'Metin biçimlendirmesi çok ayrıntılı.');
                    $value=WebsiteModel::text($run['text']??'',6000);
                    // Parçalardaki boşluklar sözcük sınırlarını korur; alanın bütünü ayrıca karşılaştırılır.
                    $value=$run['text'];$font=$run['font']??null;$size=$run['size']??null;$script=$run['script']??'normal';
                    if(($font!==null&&!in_array($font,self::FONTS,true))||($size!==null&&(!is_int($size)||$size<10||$size>72))||!in_array($script,['normal','sub','super'],true))Http::fail(400,'Yazı tipi veya boyutunu kontrol edin.');
                    $entry=['text'=>$value,'font'=>$font,'size'=>$size,'script'=>$script];
                    foreach(['bold','italic','underline','strike'] as $flag){$v=$run[$flag]??false;if(!is_bool($v))Http::fail(400,'Metin vurgusunu kontrol edin.');$entry[$flag]=$v;}
                    foreach(['color','background'] as $key){$v=$run[$key]??null;if($v!==null&&(!is_string($v)||!preg_match('/^#[0-9a-fA-F]{6}$/D',$v)))Http::fail(400,'Metin rengini kontrol edin.');$entry[$key]=$v===null?null:strtolower($v);}
                    $safe[]=$entry;$text.=$value;
                }
                $plain[]=$text;$blocks[]=['align'=>$align,'list'=>$list,'indent'=>$indent,'runs'=>$safe];
            }
            if(trim(implode("\n",$plain))!==$fields[$path])Http::fail(400,'Metin ve biçimlendirmesi eşleşmiyor. Alanı yeniden düzenleyin.');
            $result[$path]=$blocks;
        }
        return $result;
    }
}

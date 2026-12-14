<?php
declare(strict_types=1);
namespace Omnigo;

/** Marketplace copy supports formatting while keeping executable markup out of listings. */
final class InventoryDescriptionMarkup
{
    private const TAGS=['div','p','br','b','strong','i','em','u','s','ul','ol','li','a','span','h2','h3','h4','blockquote','img'];
    private const DROP=['script','style','iframe','object','embed','svg','math','template','noscript','form','input','button'];
    private const FONTS=['Arial','Georgia','Tahoma','Verdana','Segoe UI'];

    public static function clean(string $html):string
    {
        if(!preg_match('/<[a-z!\/]/i',$html))return $html;
        $source=new \DOMDocument('1.0','UTF-8');
        if(!@$source->loadHTML('<!doctype html><html><head><meta charset="UTF-8"></head><body>'.$html.'</body></html>',LIBXML_NONET))
            throw new \InvalidArgumentException('Açıklama biçimi geçersiz.');
        $body=$source->getElementsByTagName('body')->item(0);
        if(!$body)return '';
        $output='';
        foreach($body->childNodes as $node)$output.=self::node($node);
        if(mb_strlen($output)>8000)throw new \InvalidArgumentException('Biçimlendirilmiş açıklama en fazla 8.000 karakter olmalı.');
        return $output;
    }

    private static function node(\DOMNode $node,int $depth=0):string
    {
        if($depth>48)throw new \InvalidArgumentException('Açıklamanın iç içe biçimlendirmesini azaltın.');
        if($node instanceof \DOMText)return htmlspecialchars($node->nodeValue,ENT_NOQUOTES|ENT_SUBSTITUTE,'UTF-8');
        if(!$node instanceof \DOMElement||in_array($node->tagName,self::DROP,true))return '';
        $children='';
        foreach($node->childNodes as $child)$children.=self::node($child,$depth+1);
        $tag=strtolower($node->tagName);
        if(!in_array($tag,self::TAGS,true))return $children;
        if($tag==='br')return '<br>';
        if($tag==='img'){
            $url=self::url($node->getAttribute('src'));
            return $url===null?'':'<img src="'.self::attribute($url).'" alt="'.self::attribute(mb_substr($node->getAttribute('alt'),0,200)).'">';
        }
        $style=self::styles($node);
        $attributes=$style!==''?' style="'.self::attribute($style).'"':'';
        if($tag==='a'&&($url=self::url($node->getAttribute('href')))!==null)$attributes.=' href="'.self::attribute($url).'"';
        return '<'.$tag.$attributes.'>'.$children.'</'.$tag.'>';
    }

    private static function styles(\DOMElement $node):string
    {
        $entries=[];
        foreach(explode(';',$node->getAttribute('style')) as $rule){
            [$property,$value]=array_pad(explode(':',$rule,2),2,'');
            $property=strtolower(trim($property));
            $value=trim($value," \t\r\n\"'");
            $valid=match($property){
                'color','background-color'=>preg_match('/^#[0-9a-f]{6}$/iD',$value)===1,
                'text-align'=>in_array($value,['left','center','right','justify'],true),
                'font-family'=>in_array($value,self::FONTS,true),
                'font-size'=>in_array($value,['12px','14px','16px','18px','20px','24px'],true),
                'margin-left'=>in_array($value,['0px','16px','32px','48px'],true),
                default=>false
            };
            if($valid)$entries[$property]=$value;
        }
        return implode(';',array_map(static fn($key,$value)=>$key.':'.$value,array_keys($entries),$entries));
    }

    private static function url(string $value):?string
    {
        if(!InventoryImageCandidates::valid($value)||str_contains($value,'\\'))return null;
        return $value;
    }

    private static function attribute(string $value):string
    {
        return htmlspecialchars($value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
    }
}

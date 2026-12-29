<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
use Omnigo\VizyonaWebXml;

$item='<order_product><or_no>0078</or_no><product_code>SKU7</product_code><name><![CDATA[Ürün & örnek]]></name><qty>1</qty><currency>TL</currency></order_product>';
$order='<order><or_no>0078</or_no><or_total>26549.0000</or_total><or_status>Onaylandı</or_status>'.
    '<or_last_status>Entegraya Düştü</or_last_status><or_type>Kapıda Ödeme</or_type><or_datetime>29.12.2026 - 12:16</or_datetime>'.
    '<buyer>discard</buyer><order_products>'.$item.'</order_products></order>';
$xml='<orders>'.$order.'</orders>';
$expected=['externalId'=>'0078','orderNo'=>'0078','date'=>'2026-12-29T12:16:00+03:00','totalCents'=>2654900,'status'=>'approved',
    'items'=>[['sku'=>'SKU7','name'=>'Ürün & örnek','quantity'=>1]]];
if(VizyonaWebXml::parse($xml)!==[$expected])throw new RuntimeException('Order projection');
$second=str_replace(['0078','26549.0000','Onaylandı'],['78','1.9950','Beklemede'],$order);
$rows=VizyonaWebXml::parse('<orders>'.$order.$second.'</orders>');
if(count($rows)!==2||$rows[1]['totalCents']!==200||$rows[1]['status']!=='pending')throw new RuntimeException('Separate identities and integer rounding');
foreach([['Onaylandı','İptal Edildi'],['Entegraya Düştü','İPTAL'],['Entegraya Düştü','İade'],['Onaylandı','Yeni Durum']] as [$from,$to]){
    if(VizyonaWebXml::parse(str_replace($from,$to,$xml))[0]['status']!=='unknown')throw new RuntimeException('Unsafe status');
}
foreach(['','<orders/>','<html/>',substr($xml,0,-2),'<!DOCTYPE orders>'.$xml,
    '<!DOCTYPE orders [<!ENTITY x SYSTEM "file:///invalid">]>'.$xml,
    '<orders>'.$order.$order.'</orders>','<orders>'.$order.'<error/></orders>',
    str_replace($item,'',$xml),str_replace($item,str_replace('0078','8',$item),$xml),
    str_replace('<or_no>0078</or_no>','<or_no>0078</or_no><or_no>2</or_no>',$xml),
    str_replace('26549.0000','1e4',$xml),str_replace('29.12','31.02',$xml),
    str_replace('TL','USD',$xml),str_replace('<qty>1','<qty>0',$xml)] as $index=>$bad){
    try{VizyonaWebXml::parse($bad);}catch(UnexpectedValueException){continue;}
    throw new RuntimeException('Unexpected XML accepted: '.$index);
}
echo "Vizyona web XML OK\n";

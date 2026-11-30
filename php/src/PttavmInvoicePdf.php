<?php
declare(strict_types=1);
namespace Omnigo;

/** Preserve uploaded PDFs; wrap a sanitized JPEG as one PDF page without rasterizing text PDFs. */
final class PttavmInvoicePdf
{
    public static function convert(array $document):string
    {
        $bytes=base64_decode($document['bytes']??'',true);if($bytes===false)throw new \DomainException('Fatura belgesi okunamadı.');
        if(($document['mime']??null)==='application/pdf'){ShipmentPdf::validate($bytes,ShipmentPdf::INVOICE_MAX_BYTES);return $bytes;}
        $size=@getimagesizefromstring($bytes);
        if(($document['mime']??null)!=='image/jpeg'||!$size||$size['mime']!=='image/jpeg')throw new \DomainException('Fatura PDF veya JPEG olmalı.');
        [$w,$h]=$size;$scale=min(555/$w,802/$h);$width=$w*$scale;$height=$h*$scale;
        $draw=sprintf("q %.4F 0 0 %.4F %.4F %.4F cm /Im0 Do Q",$width,$height,(595-$width)/2,(842-$height)/2);
        $objects=['<< /Type /Catalog /Pages 2 0 R >>','<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /XObject << /Im0 4 0 R >> >> /Contents 5 0 R >>',
            "<< /Type /XObject /Subtype /Image /Width $w /Height $h /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode /Length ".strlen($bytes)." >>\nstream\n".$bytes."\nendstream",
            '<< /Length '.strlen($draw)." >>\nstream\n".$draw."\nendstream"];
        $pdf="%PDF-1.4\n";$offsets=[0];foreach($objects as $i=>$object){$offsets[]=strlen($pdf);$pdf.=($i+1)." 0 obj\n$object\nendobj\n";}
        $xref=strlen($pdf);$pdf.="xref\n0 6\n0000000000 65535 f \n";foreach(array_slice($offsets,1) as $offset)$pdf.=sprintf("%010d 00000 n \n",$offset);
        return $pdf."trailer\n<< /Size 6 /Root 1 0 R >>\nstartxref\n$xref\n%%EOF\n";
    }
}

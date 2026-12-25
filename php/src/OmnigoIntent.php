<?php
declare(strict_types=1);
namespace Omnigo;

final class OmnigoIntent
{
    private static function asksListingCoverage(string $text): bool
    {
        // Keep stock codes searchable without rerouting stock levels or other reports.
        $text=preg_replace('/\bstok\s+kod[a-z]*\b/', 'sku', $text);
        if (preg_match('/\b(?:stok[a-z]*|stog[a-z]*|fiyat[a-z]*|rakip[a-z]*|buybox|siparis[a-z]*|ciro[a-z]*|hakedis[a-z]*|karli[a-z]*|satis(?!ta\b|a acik\b)[a-z]*|satti[a-z]*|satildi[a-z]*|aktarim[a-z]*|baglanti[a-z]*|sorun[a-z]*|hata[a-z]*)\b/', $text)) return false;
        if (preg_match('/\b(?:ac|kapat|sil|degistir|guncelle|ekle|yayinla|olustur|gonder)\b/', $text)) return false;

        $listing=preg_match('/\bilan[a-z]*\b/', $text);
        $market=preg_match('/\b(?:pazar\s*yer[a-z]*|kanal[a-z]*|hepsiburada|trendyol|n11|amazon|idefix|ptt\s*avm|pazarama|koctas|teknosa|mediamarkt|ciceksepeti|shopify)\b/', $text);
        $product=preg_match('/\b(?:urun[a-z]*|sku|barkod[a-z]*|model[a-z]*|[a-z0-9_.-]*[0-9][a-z0-9_.-]{2,}|[a-z]{2,}[0-9])\b/', $text);
        $missing=preg_match('/\b(?:eksik[a-z]*|olmayan[a-z]*|yok|bulunmayan[a-z]*|listelenmeyen[a-z]*|acilmamis[a-z]*)\b/', $text);
        if ($listing && $missing) return true;
        if (!$market) return false;
        if (!$listing && !$product && !preg_match('/\bhangi (?:pazar\s*yer|kanal)[a-z]* (?:var|yok|satista|yayinda)/',$text)) return false;
        return $missing || preg_match('/\b(?:hangi[a-z]*|kac|var|mevcut|yayinda[a-z]*|satista[a-z]*|listelen[a-z]*|acik|kapali|bulunuyor|durum[a-z]*)\b/', $text);
    }

    public static function predict(string $question): string
    {
        if (strlen($question)>1600 || preg_match('/şifre|parola|telefon|adres|api key|değiştir|güncelle(?!me)|satışa aç(?!ık)|sil\b|kapat\b|indirim yap|zam yap|fiyatı düşür/iu',$question)) return 'unknown';
        $text=strtolower(strtr($question,['İ'=>'i','ı'=>'i','Ğ'=>'g','ğ'=>'g','Ü'=>'u','ü'=>'u','Ş'=>'s','ş'=>'s','Ö'=>'o','ö'=>'o','Ç'=>'c','ç'=>'c','â'=>'a','î'=>'i','û'=>'u']));
        if (self::asksListingCoverage($text)) return 'listing_coverage';
        static $model;
        if (!isset($model)) {
            $raw=gzuncompress(base64_decode(OmnigoIntentWeights::DATA,true),250000);
            $model=json_decode($raw,true,8,JSON_THROW_ON_ERROR);
            $model[0]=array_flip($model[0]);
        }
        [$index,$labels,[$weights,$scale],[$out,$factor]]=$model;
        preg_match_all('/[a-z0-9]+/',$text,$matches);
        $active=[];
        foreach ($matches[0] as $word) {
            $word='^'.$word.'$';
            foreach ([3,4] as $n) {
                for ($i=0;$i<=strlen($word)-$n;$i++) {
                    $feature=$index[substr($word,$i,$n)]??null;
                    if ($feature!==null) $active[$feature]=true;
                }
            }
        }
        if (count($active)<3) return 'unknown';
        $hidden=array_fill(0,count($out),0);
        foreach ($active as $id=>$_) foreach ($weights[$id] as $i=>$weight) $hidden[$i]+=$weight;
        $norm=$scale/sqrt(count($active));
        $scores=array_fill(0,count($labels),0.);
        foreach ($hidden as $i=>$sum) {
            $activation=tanh($sum*$norm)*$factor;
            foreach ($out[$i] as $j=>$value) $scores[$j]+=$activation*$value;
        }
        arsort($scores);
        $best=array_key_first($scores);
        $mass=0.;
        foreach ($scores as $score) $mass+=exp($score-$scores[$best]);
        return 1/$mass>=0.45?$labels[$best]:'unknown';
    }
}

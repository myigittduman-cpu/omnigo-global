<?php
declare(strict_types=1);
namespace Omnigo;

final class OmnigoIntent
{
    public static function predict(string $question): string
    {
        if (strlen($question)>1600 || preg_match('/şifre|parola|telefon|adres|api key|değiştir|güncelle(?!me)|satışa aç|sil\b|kapat\b|indirim yap|zam yap|fiyatı düşür/iu',$question)) return 'unknown';
        static $model;
        if (!isset($model)) {
            $raw=gzuncompress(base64_decode(OmnigoIntentWeights::DATA,true),250000);
            $model=json_decode($raw,true,8,JSON_THROW_ON_ERROR);
            $model[0]=array_flip($model[0]);
        }
        [$index,$labels,[$weights,$scale],[$out,$factor]]=$model;
        $text=strtolower(strtr($question,['İ'=>'i','ı'=>'i','Ğ'=>'g','ğ'=>'g','Ü'=>'u','ü'=>'u','Ş'=>'s','ş'=>'s','Ö'=>'o','ö'=>'o','Ç'=>'c','ç'=>'c','â'=>'a','î'=>'i','û'=>'u']));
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

<?php
declare(strict_types=1);
namespace Omnigo;

/** Rank a single candidate for review. Scores cannot authorize a listing link or a price change. */
final class CompetitorProductMatch
{
    private const UNIT = '(?:kg|gr|lt|l|ml|cm|mm|gb|tb|w|adet|kisilik|programli|devir)';

    /**
     * Input fields: title, brand, model, gtin or barcode, variant (label or attribute map).
     * The result never contains raw input or seller data.
     * @return array{status:'candidate'|'review'|'rejected',score:int,reason:string}
     */
    public static function evaluate(array $product, array $candidate): array
    {
        try {
            $a = self::features($product);
            $b = self::features($candidate);
        } catch (\InvalidArgumentException) {
            return self::reject('invalid_input');
        }
        foreach (['gtin','brand','model'] as $field) {
            if ($a[$field] !== '' && $b[$field] !== '' && $a[$field] !== $b[$field]) {
                return self::reject($field.'_conflict');
            }
        }
        foreach (array_intersect_key($a['variant'], $b['variant']) as $key => $value) {
            if ($value !== $b['variant'][$key]) return self::reject('variant_conflict');
        }
        foreach (['colors','units','codes'] as $field) {
            if ($a[$field] && $b[$field] && $a[$field] !== $b[$field]) {
                return self::reject($field === 'codes' ? 'model_conflict' : 'variant_conflict');
            }
        }
        if ($a['accessories'] !== $b['accessories']) return self::reject('accessory_conflict');

        $score = self::similarity($a['title'], $b['title']);
        $status = 'review';
        $reason = 'insufficient_evidence';
        $gtin = $a['gtin'] !== '' && $a['gtin'] === $b['gtin'];
        $model = $a['brand'] !== '' && $a['brand'] === $b['brand']
            && $a['model'] === $b['model'] && strlen($a['model']) >= 4 && preg_match('/[0-9]/', $a['model']);
        if ($a['variant'] !== $b['variant'] || $a['colors'] !== $b['colors'] || $a['units'] !== $b['units']) {
            $reason = 'variant_incomplete';
        } elseif (($gtin && $score >= 45) || ($model && $score >= 75)) {
            $status = 'candidate';
            $reason = $gtin ? 'gtin_and_title' : 'brand_model_and_title';
        }
        return compact('status','score','reason');
    }

    private static function reject(string $reason): array
    {
        return ['status'=>'rejected','score'=>0,'reason'=>$reason];
    }

    private static function features(array $row): array
    {
        $gtin = '';
        foreach (['gtin','barcode'] as $key) {
            $value = $row[$key] ?? '';
            if ($value === '') continue;
            if (!is_string($value) && !is_int($value)) throw new \InvalidArgumentException();
            $id = InventoryProductMatch::barcode(trim((string)$value));
            if ($id === '' || ($gtin !== '' && $gtin !== $id)) throw new \InvalidArgumentException();
            $gtin = $id;
        }
        $title = self::normalize($row['title'] ?? '');
        $title = preg_replace('/(?<=\d) +(?='.self::UNIT.'\b)/u', '', $title);
        $brand = self::normalize($row['brand'] ?? '');
        $model = str_replace(' ', '', self::normalize($row['model'] ?? ''));
        $attributes = $row['variant'] ?? [];
        if (!is_array($attributes)) $attributes = $attributes === '' ? [] : ['variant'=>$attributes];
        if (count($attributes) > 32) throw new \InvalidArgumentException();
        $variant = [];
        foreach ($attributes as $key => $value) {
            if (!is_string($key)) throw new \InvalidArgumentException();
            $key = self::normalize($key);
            $value = self::normalize($value);
            if ($key === '' || $value === '' || isset($variant[$key])) throw new \InvalidArgumentException();
            $variant[$key] = $value;
        }
        ksort($variant);
        $colors = self::terms($title, '/\b(?:siyah|beyaz|kirmizi|mavi|gri|inox|antrasit|gumus|yesil|bej|krem|pembe)\b/u');
        $units = self::terms($title, '/\b\d+(?:\.\d+)?'.self::UNIT.'\b/u');
        $accessories = self::terms($title, '/\b(?:uyumlu|yedek|kilif|aparat|aksesuar|seti|paketi|filtresi|kapagi)\b/u');
        $codes = self::terms($title, '/\b(?:[0-9]{3,7}|(?=[a-z0-9]*[a-z])(?=[a-z0-9]*[0-9])[a-z0-9]{4,})\b/u');
        $codes = array_values(array_diff($codes, $units));
        return compact('gtin','brand','model','title','variant','colors','units','codes','accessories');
    }

    private static function normalize(mixed $value): string
    {
        if (!is_string($value) && !is_int($value)) throw new \InvalidArgumentException();
        $value = (string)$value;
        if (strlen($value) > 1024 || !mb_check_encoding($value, 'UTF-8')) throw new \InvalidArgumentException();
        $text = mb_strtolower(str_replace('İ', 'i', $value), 'UTF-8');
        $text = strtr($text, ['ı'=>'i','ş'=>'s','ğ'=>'g','ç'=>'c','ö'=>'o','ü'=>'u']);
        $text = preg_replace('/(?<=\d),(?=\d)/', '.', $text);
        return trim(preg_replace('/(?<!\d)\.|\.(?!\d)|[^\p{L}\p{N}.]+/u', ' ', $text));
    }

    private static function terms(string $text, string $pattern): array
    {
        preg_match_all($pattern, $text, $matches);
        $values = array_unique(str_replace(' ', '', $matches[0]));
        sort($values, SORT_STRING);
        return $values;
    }

    /** Binary TF and smoothed IDF over the two titles. Repeated keywords cannot inflate the score. */
    private static function similarity(string $left, string $right): int
    {
        if ($left === '' || $right === '') return 0;
        $a = array_fill_keys(explode(' ', $left), true);
        $b = array_fill_keys(explode(' ', $right), true);
        $shared = count(array_intersect_key($a, $b));
        $weight = (1 + log(3 / 2)) ** 2;
        $normA = $shared + (count($a) - $shared) * $weight;
        $normB = $shared + (count($b) - $shared) * $weight;
        return (int)round(100 * $shared / sqrt($normA * $normB));
    }
}

<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/bootstrap.php';

use Omnigo\CompetitorProductMatch as MatchScore;

$checks = 0;
$expect = static function (array $a, array $b, string $status, string $reason, ?int $score=null) use (&$checks): void {
    $result = MatchScore::evaluate($a, $b);
    if ($result !== MatchScore::evaluate($b, $a) || $result['status'] !== $status || $result['reason'] !== $reason
        || !is_int($result['score']) || $result['score'] < 0 || $result['score'] > 100
        || ($score !== null && $score !== $result['score']) || count($result) !== 3) {
        throw new RuntimeException('Unexpected comparison: '.$reason.' '.json_encode($result));
    }
    ++$checks;
};
$item = ['title'=>'Örnek ABC1234 Çamaşır Makinesi 9 kg Beyaz','gtin'=>'4006381333931',
    'brand'=>'Örnek','model'=>'ABC-1234','variant'=>['renk'=>'Beyaz','devir'=>1200]];
$same = ['title'=>'BEYAZ ORNEK ABC1234 9 kg camasir makinesi','barcode'=>'04006381333931',
    'brand'=>'ORNEK','model'=>'abc1234','variant'=>['devir'=>'1200','Renk'=>'BEYAZ']];
$expect($item, $same, 'candidate', 'gtin_and_title', 100);
$expect($item, ['barcode'=>'5901234123457']+$same, 'rejected', 'gtin_conflict');
$expect($item, ['brand'=>'Diğer']+$same, 'rejected', 'brand_conflict');
$expect($item, ['model'=>'ABC-1235']+$same, 'rejected', 'model_conflict');
$expect($item, ['variant'=>['renk'=>'inox']] + $same, 'rejected', 'variant_conflict');
$expect($item, ['variant'=>['renk'=>'Beyaz']] + $same, 'review', 'variant_incomplete');
foreach (['ABC1234'=>'ABC1235','9 kg'=>'10 kg','Beyaz'=>'Siyah','Makinesi'=>'Makinesi Yedek Kapağı'] as $from=>$to) {
    $expect($item, ['title'=>str_replace($from,$to,$item['title'])]+$item, 'rejected',
        $from === 'ABC1234' ? 'model_conflict' : ($from === 'Makinesi' ? 'accessory_conflict' : 'variant_conflict'));
}
$expect($item, ['title'=>'Örnek 9 kg Beyaz ABC1234 Makinesi Çamaşır Çamaşır']+$same, 'candidate', 'gtin_and_title', 100);
$expect(['title'=>'Buzdolabı'], ['title'=>'Buzdolabı'], 'review', 'insufficient_evidence', 100);
$expect([], [], 'review', 'insufficient_evidence', 0);
$expect(['title'=>'Kamera','gtin'=>$item['gtin']], ['title'=>'Eldiven','gtin'=>$item['gtin']], 'review', 'insufficient_evidence', 0);
$expect(['title'=>'1,5 kg'], ['title'=>'15 kg'], 'rejected', 'variant_conflict');
$expect(['title'=>'DFS 46760 WH'], ['title'=>'DFS 46770 WH'], 'rejected', 'model_conflict');
$expect(['title'=>'ABC-123'], ['title'=>'ABC-124'], 'rejected', 'model_conflict');
$expect($item, ['gtin'=>'5901234123457']+$same, 'rejected', 'invalid_input');
foreach (['00000000','4006381333932',true,['invalid']] as $invalid) {
    $expect($item, ['gtin'=>$invalid]+$item, 'rejected', 'invalid_input');
}
foreach (['title'=>"\xff",'model'=>str_repeat('a',1025),'brand'=>false,'variant'=>['color'=>['nested']]] as $field=>$invalid) {
    $expect($item, [$field=>$invalid]+$item, 'rejected', 'invalid_input');
}
unset($item['gtin'], $same['barcode']);
$expect($item, $same, 'candidate', 'brand_model_and_title', 100);
$expect($item, ['brand'=>'']+$same, 'review', 'insufficient_evidence');
$expect($item, ['title'=>str_replace('9 kg', '9kg', $item['title'])]+$item, 'candidate', 'brand_model_and_title');
echo "Product candidate scoring: $checks checks passed.\n";

<?php
declare(strict_types=1);
require dirname(__DIR__).'/bin/idefix-access-watch.php';
foreach ([['resultSizeEstimate'=>0],['messages'=>[['id'=>'abcd1234']]],['messages'=>[['id'=>'abcd1234']],'nextPageToken'=>'private']] as $i=>$page) {
    $result = idefixWatchStatus(static function(string $method,string $url) use ($page):array {
        if ($method !== 'GET' || !str_starts_with($url,'messages?')) throw new LogicException();
        parse_str(explode('?',$url)[1], $params);
        if (!str_contains($params['q'],'after:123 from:idefix.com') || !str_contains($params['q'],'954')) throw new LogicException();
        return $page;
    },123);
    if ($result !== ['state'=>$i?'review':'waiting','matches'=>min(1,$i),'more'=>$i===2]) throw new LogicException();
}
foreach ([[], ['messages'=>[['id'=>'?']]],['resultSizeEstimate'=>1]] as $bad) {
    try { idefixWatchStatus(fn()=>$bad,123); throw new LogicException(); } catch (UnexpectedValueException) {}
}
echo "OK\n";

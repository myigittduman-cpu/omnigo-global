<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
use Omnigo\{AmazonRefundLedger as Ledger,DirectMarketplaceReadClient as Client};
function checkRefund(bool $ok):void{if(!$ok)throw new RuntimeException('Refund verification failed');}
$tx=['transactionType'=>'Refund','transactionStatus'=>'RELEASED','sellingPartnerMetadata'=>['marketplaceId'=>Client::AMAZON_TURKEY],
'relatedIdentifiers'=>[['relatedIdentifierName'=>'REFUND_ID','relatedIdentifierValue'=>'a'],['relatedIdentifierName'=>'ORDER_ID','relatedIdentifierValue'=>'b']],
'breakdowns'=>[['breakdownType'=>'Refunded Expenses','breakdownAmount'=>['currencyCode'=>'TRY','currencyAmount'=>15]],['breakdownType'=>'Refunded Sales','breakdownAmount'=>['currencyCode'=>'TRY','currencyAmount'=>-100.25]]]];
$s=['from'=>time()-864000,'through'=>time()-240];
$raw=fn($r)=>['payload'=>['transactions'=>[$r]]];
Ledger::capture($s,$raw([...$tx,'transactionStatus'=>'DEFERRED_RELEASED']),0,false);
checkRefund(!isset($s['refundLedger']));
Ledger::capture($s,$raw($tx),1,true);
checkRefund(array_values($s['refundLedger']['events'])===[['b',10025]]);
Ledger::capture($s,$raw($tx),0,true);
checkRefund(count($s['refundLedger']['events'])===1);
$state=['refundLedger'=>[...$s['refundLedger'],'totals'=>['b'=>10025]]];
$o=['createdAt'=>gmdate('c',time()-172800),'grossCents'=>10025,'cancelCents'=>0,'externalId'=>'b'];
checkRefund(Ledger::apply($state,$o)['returnCents']===10025);
checkRefund(Ledger::apply($state,[...$o,'externalId'=>'c'])['returnCents']===0);
$state['refundLedger']['through']=time()-20000;
checkRefund(!isset(Ledger::apply($state,$o)['returnCents']));
Ledger::capture($s,$raw([...$tx,'breakdowns'=>[]]),0,true);
checkRefund(!empty($s['refundUnverified']));
$linked=[...$tx,'transactionStatus'=>'DEFERRED_RELEASED'];
$conflict=$linked;
$conflict['breakdowns'][1]['breakdownAmount']['currencyAmount']=-99.99;
$prior=$s['refundLedger'];
Ledger::capture($s,$raw($conflict),0,false);
Ledger::capture($s,$raw($linked),1,false);
Ledger::capture($s,$raw($tx),2,true);
checkRefund(!empty($s['refundUnverified'])&&$s['refundLedger']===$prior);
foreach($tx['relatedIdentifiers'] as $id){
    $ambiguous=$tx;
    array_unshift($ambiguous['relatedIdentifiers'],[...$id,'relatedIdentifierValue'=>'different']);
    Ledger::capture($s,$raw($ambiguous),0,true);
    checkRefund(!empty($s['refundUnverified'])&&$s['refundLedger']===$prior);
    $same=$tx;
    $same['relatedIdentifiers'][]=$id;
    Ledger::capture($s,$raw($same),0,true);
    checkRefund(empty($s['refundUnverified'])&&$s['refundLedger']===$prior);
}
Ledger::capture($s,['payload'=>['transactions'=>[$linked,$linked,$tx]]],0,true);
checkRefund(empty($s['refundUnverified'])&&$s['refundLedger']===$prior);
echo "Amazon refund verification OK\n";

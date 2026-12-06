<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
use Omnigo\{AmazonPayoutRead,DirectMarketplaceReadClient};
function checkPayout(bool $check,string $message):void{if(!$check)throw new RuntimeException($message);}
$conf=['clientId'=>'test','clientSecret'=>'test','refreshToken'=>'test'];
$paid=['FundTransferStatus'=>'Succeeded','FundTransferDate'=>'2026-07-14T06:00:00Z',
    'OriginalTotal'=>['CurrencyCode'=>'TRY','CurrencyAmount'=>'5670.04']];
$testTransport=static function(string $url)use($paid):array{
    if(str_contains($url,'api.amazon.com/auth'))return ['access_token'=>'test'];
    if(str_contains($url,'financialEventGroups'))return ['payload'=>['FinancialEventGroupList'=>[
        $paid+['FinancialEventGroupId'=>'a'], $paid+['FinancialEventGroupId'=>'b'],
        ['FinancialEventGroupId'=>'c','FundTransferStatus'=>'Unknown'],
    ]]];
    parse_str(parse_url($url,PHP_URL_QUERY),$query);
    checkPayout(($query['relatedIdentifierName']??'')==='FINANCIAL_EVENT_GROUP_ID','İşlemler ödeme grubundan doğrulanmalı.');
    $tr=['sellingPartnerMetadata'=>['marketplaceId'=>DirectMarketplaceReadClient::AMAZON_TURKEY]];
    if($query['relatedIdentifierValue']==='a'&&!isset($query['nextToken']))return ['payload'=>['transactions'=>[],'nextToken'=>'next']];
    return ['payload'=>['transactions'=>$query['relatedIdentifierValue']==='a'?[[], $tr]:[$tr,['sellingPartnerMetadata'=>['marketplaceId'=>'A1PA6795UKMFR9']]]]];
};
$worker=new AmazonPayoutRead(new DirectMarketplaceReadClient($testTransport));
$state=[];
for($i=0;$i<4;$i++)$state=$worker->step($conf,$state,time()+20);
checkPayout(count($state['payoutItems'])===1&&$state['payoutItems'][0]['amountCents']===567004,
    'Yalnız tam taranmış Türkiye grubunun gönderildi bildirilen tutarı yayımlanmalı.');
checkPayout(isset($state['lastCompletedAt'])&&!isset($state['page']),'Tarama tamamlanınca kaynak güncellenmeli.');
echo "Amazon ödeme grubu, sayfalama ve pazaryeri ayrımı doğrulandı.\n";

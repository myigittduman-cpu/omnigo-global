<?php
declare(strict_types=1);
namespace Omnigo;

/** Funds Amazon reports sent, scoped through linked marketplace transactions. */
final class AmazonPayoutRead
{
    public function __construct(private DirectMarketplaceReadClient $client){}

    public function step(array $config,array $state,int $deadline):array
    {
        $scan=$state['payoutScan']??null;
        if(!$scan||time()-$scan['through']>21600){
            $through=time()-180;
            $scan=['from'=>$through-175*86400,'through'=>$through,'groups'=>[],'items'=>[],'seen'=>[]];
        }
        if(empty($scan['listed'])){
            $response=$this->client->amazonPayoutGroups($config,$scan['from'],$scan['through'],$scan['groupsCursor']??null,$deadline);
            $groups=$response['payload']['FinancialEventGroupList']??null;
            if(!is_array($groups)||!array_is_list($groups)||count($groups)>100)throw new SyncFailure(502);
            foreach($groups as $group){
                if(!is_array($group))throw new SyncFailure(502);
                if(($group['FundTransferStatus']??null)!=='Succeeded')continue;
                $amount=$group['ConvertedTotal']??$group['OriginalTotal']??null;
                if(($amount['CurrencyCode']??null)!=='TRY')continue;
                $id=self::cursor($group['FinancialEventGroupId']??null);
                if($id===null||isset($scan['groups'][$id])||count($scan['groups'])>=500)throw new SyncFailure(502);
                $date=FinanceMapper::date($group['FundTransferDate']??null);
                $cents=MarketplacePrice::cents($amount['CurrencyAmount']??null);
                if(!is_int($cents)||$cents<1)throw new SyncFailure(502);
                $scan['groups'][$id]=['date'=>$date,'amountCents'=>$cents];
            }
            $cursor=self::cursor($response['payload']['NextToken']??null);
            if($cursor===null)$scan['listed']=true;
            else{
                $scan['seen']=self::recordCursor($scan['seen'],$cursor);
                $scan['groupsCursor']=$cursor;
            }
        }elseif($scan['groups']){
            $id=(string)array_key_first($scan['groups']);
            $response=$this->client->amazonPayoutTransactions($config,$id,$scan['transactionsCursor']??null,$deadline);
            $transactions=$response['payload']['transactions']??null;
            if(!is_array($transactions)||!array_is_list($transactions)||count($transactions)>1000)throw new SyncFailure(502);
            foreach($transactions as $row){
                if(!is_array($row))throw new SyncFailure(502);
                $market=$row['sellingPartnerMetadata']['marketplaceId']??null;
                if($market!==null){
                    if(!is_string($market)||!preg_match('/^[A-Z0-9]{6,20}$/D',$market))throw new SyncFailure(502);
                    $scan['markets'][$market]=true;
                }
            }
            $cursor=self::cursor($response['payload']['nextToken']??null);
            if($cursor!==null){
                $scan['transactionTokens']=self::recordCursor($scan['transactionTokens']??[],$cursor);
                $scan['transactionsCursor']=$cursor;
            }else{
                if(($scan['markets']??[])===[DirectMarketplaceReadClient::AMAZON_TURKEY=>true]){
                    $scan['items'][hash('sha256',$id)]=$scan['groups'][$id];
                }
                unset($scan['groups'][$id],$scan['transactionsCursor'],$scan['transactionTokens'],$scan['markets']);
            }
        }
        if(!empty($scan['listed'])&&!$scan['groups']){
            $state['payoutItems']=array_values($scan['items']);
            $state['lastCompletedAt']=gmdate('c');
            unset($state['payoutScan'],$state['page']);
        }else{
            $state['payoutScan']=$scan;
            $state['page']=1;
        }
        return $state;
    }

    private static function cursor(mixed $value):?string
    {
        if($value===null)return null;
        if(!is_string($value)||$value===''||strlen($value)>4096)throw new SyncFailure(502);
        return $value;
    }

    private static function recordCursor(array $visited,string $value):array
    {
        $hash=hash('sha256',$value);
        if(isset($visited[$hash])||count($visited)>=100)throw new SyncFailure(502);
        $visited[$hash]=true;
        return $visited;
    }
}

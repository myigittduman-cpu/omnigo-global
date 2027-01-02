<?php
declare(strict_types=1);
namespace Omnigo;

/** Physical quantity is always the last value read back from the identified Ana Depo. */
final class FiestaCardEditor
{
    public static function flags(array $snapshot,array $card):array
    {
        $master=$card['master']??[];
        if(empty($snapshot['multi'])||empty($master['changed'])||!empty($card['archived'])||trim($card['sku'])===''
            ||array_diff($card['reasons'],['Negatif stok','Ana depoda miktar doğrulanamadı']))return [];
        return ['revision'=>FiestaDepotCatalog::revision($card),
            'stock'=>is_int($card['quantity'])&&$card['inWarehouse']===true,
            'purchase'=>in_array($master['purchaseUnit']??null,['TRL','TRY'],true),
            'sale'=>in_array($master['saleUnit']??null,['TRL','TRY'],true)];
    }

    public static function attach(Database $db,array $snapshot,array &$data):void
    {
        if(empty($snapshot['multi'])||!FiestaParasutInventory::current($snapshot,time())||
            ($data['sync']['lastSuccess']??null)!==gmdate('c',$snapshot['time']))return;
        $prices=FiestaWebPrice::listing($db,$snapshot);
        $channels=[];
        try{$channels=FiestaChannels::listing($db,$snapshot,array_column($data['items'],'key'));}
        catch(\Throwable){error_log('Fiesta channel options unavailable.');}
        foreach($data['items'] as &$item){
            $key=$item['key'];$card=$snapshot['rows'][$key]??null;
            if(!$card||$card['quantity']!==$item['quantity']||$card['sku']!==$item['sku']||
                ($card['master']['sale']??null)!==($item['sale']??null)||($card['master']['purchase']??null)!==($item['purchase']??null))continue;
            if($flags=self::flags($snapshot,$card))$item['mainEdit']=$flags;
            if(isset($prices[$key]))$item['webPrice']=$prices[$key];
            if(isset($channels[$key]))$item['channelPrices']=array_values($channels[$key]);
        }
        unset($item);
    }

    /** Only after the signed connector re-reads the exact product or warehouse level. */
    public static function confirmed(array $snapshot,string $key,string $field,int|float|string $value):array
    {
        if(!isset($snapshot['rows'][$key])||!is_numeric($value)||!in_array($field,['quantity','sale','purchase'],true))
            throw new CommerceFailure('Alan ve kart bilgisi doğrulanamadı.');
        $card=&$snapshot['rows'][$key];$stats=&$snapshot['stats'];
        if($field==='quantity'){
            $old=$card['quantity'];$warehouse=$snapshot['warehouse'];
            if(!is_int($old)||!is_int($value)||$value<0||$value>9999999||!$card['inWarehouse'])throw new CommerceFailure('Depo miktarı geçersiz.');
            --$stats[$old<0?'negative':($old===0?'zero':'positive')];
            ++$stats[$value===0?'zero':'positive'];
            $stats['units']+=$value-max($old,0);
            if(!isset($card['levels'][$warehouse]))++$stats['depotLevels'];
            $card['levels'][$warehouse]=$value;
            $stats['depotTotal']+=array_sum($card['levels'])-($card['depotTotal']??0);
            $card['depotTotal']=array_sum($card['levels']);
            $card['quantity']=$value;
            $issues=$card['reasons'];
            $card['reasons']=array_values(array_diff($issues,['Negatif stok']));
            if(mb_strtoupper($card['sku'])==='FA40109235'&&$value!==0&&!in_array('Fiziksel sayım kontrolü',$card['reasons'],true))
                $card['reasons'][]='Fiziksel sayım kontrolü';
            $stats['issues']+=(int)(bool)$card['reasons']-(int)(bool)$issues;
            $card['available']=$card['reasons']?0:$value;
        }else{
            $card['master'][$field]=(string)$value;
            $cents=(int)round((float)$value*100);
            $snapshot['prices'][$key][$field.'Cents']=in_array($card['master'][$field.'Unit'],['TRL','TRY'],true)&&$cents>0?$cents:null;
            $depot=array_intersect_key($snapshot['prices'],array_filter($snapshot['rows'],static fn($row)=>$row['inWarehouse']));
            $stats[$field.'Prices']=count(array_filter(array_column($depot,$field.'Cents')));
            $stats['bothPrices']=count(array_filter($depot,static fn($p)=>$p['purchaseCents']&&$p['saleCents']));
        }
        $snapshot['editId']=bin2hex(random_bytes(12));
        return $snapshot;
    }
}

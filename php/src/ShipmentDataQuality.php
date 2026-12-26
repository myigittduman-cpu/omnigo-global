<?php
declare(strict_types=1);
namespace Omnigo;

/** Exact source links only: never infer recipients from buyers or match by names/phones. */
final class ShipmentDataQuality
{
    // Same Vizyona workspace as the SKU/quantity shipment layout.
    private const VIZYONA_COMPANY_ID = 1;

    public function __construct(private Database $db,private DeliveryCipher $cipher){}
    public function enrich(int $company,array $items,?array $records=null,bool $includeProductIdentity=false,bool $includePaymentDetails=false,bool $forExport=false,bool $includeShippingLabels=false):array
    {
        $sources=[];$payloads=[];$groups=[];$linked=[];$codes=[];
        $includeInvoiceIdentity=$records!==null&&!$forExport;
        foreach($records??$this->records($company,$items) as [$row,$payload]){
            $payloads[$row['id']]=$payload;
            if(!$row['source_key'])continue;
            $linked[$row['id']]=$row['source_key'];
            foreach(self::links($payload) as $external)$groups[$row['provider']][$external]=true;
        }
        foreach($groups as $provider=>$keys)foreach(array_chunk(array_keys($keys),200) as $batch){
            $rows=$this->db->all('SELECT id,external_id,payload FROM delivery_orders WHERE company_id=? AND provider=? AND external_id IN ('.implode(',',array_fill(0,count($batch),'?')).')',[$company,$provider,...$batch]);
            $documents=[];
            foreach($rows as $row){
                $p=$this->cipher->open($company,'order:'.$provider.':'.$row['external_id'],$row['payload']);
                if(!empty($p['details']['superseded']))continue;
                if($company===self::VIZYONA_COMPANY_ID&&$forExport&&$includeShippingLabels){
                    unset($p['deliveryCode']);
                    $key=DeliveryDispatchScope::documentKey($p);
                    $documents[$key][(int)$row['id']]=$row['external_id'];
                }
                $sources[$provider][$row['external_id']]=$p;
                $codes[$provider][$row['external_id']]=ShipmentProductCode::index($p);
            }
            // Only reuse a code already issued for this exact document and source order.
            if($documents){
                $marks=implode(',',array_fill(0,count($documents),'?'));
                $tracking=$this->db->all('SELECT document_key,code,order_ids FROM '.DeliveryTrackingSchema::TABLE.
                    ' WHERE company_id=? AND document_key IN ('.$marks.')',[$company,...array_keys($documents)]);
                foreach($tracking as $record){
                    $members=$documents[$record['document_key']];
                    foreach(json_decode($record['order_ids'],true,16,JSON_THROW_ON_ERROR) as $id){
                        if(isset($members[$id]))$sources[$provider][$members[$id]]['deliveryCode']=$record['code'];
                    }
                }
            }
        }
        $productLines=[];$priceLinks=[];$pendingInvoices=[];$exportLines=[];
        $vizyona=$company===self::VIZYONA_COMPANY_ID;
        $items=array_map(function($item)use($payloads,$sources,$linked,$codes,$includeInvoiceIdentity,$includeProductIdentity,$includePaymentDetails,$forExport,$includeShippingLabels,$vizyona,&$exportLines,&$productLines,&$priceLinks,&$pendingInvoices){
            $p=$payloads[$item['id']]??[];$numbers=[];$recipients=[];$productCodes=[];$taxOffices=[];$invoiceOrders=[];
            $billingEdited=in_array('invoiceAddress',$p['source']['locked']??[],true);
            $sourceKey=$linked[$item['id']]??null;
            $prices=$includePaymentDetails&&$sourceKey!==null?ShipmentPaymentAmounts::clean($p['marketplaceAmounts']??[]):[];
            $invoiceRow=['source_key'=>$sourceKey,'row_status'=>$item['rowStatus']??'','invoiced'=>$item['invoiced']??false,'cancelled'=>$item['cancelled']??false];
            $readInvoice=$item['provider']==='Pazarama'&&!PazaramaShipmentInvoice::keepRecordedAmount($invoiceRow,$p);
            if($readInvoice)$item['invoiceCents']=PazaramaShipmentInvoice::read($invoiceRow,$p);
            $findInvoice=$readInvoice&&$item['invoiceCents']===null&&($p['invoiceBasis']??null)!=='buyer_product';
            $readIdefixInvoice=$vizyona&&$item['provider']==='idefix'&&$sourceKey!==null
                &&empty($item['invoiced'])&&!in_array($item['rowStatus']??'', ['invoiced','cancelled'],true)
                &&empty($p['invoiceWorkDone'])&&empty($p['documents']['invoice'])&&empty($item['cancelled'])
                &&empty($p['marketplaceReturn']['returnedQuantity'])
                &&empty($p['marketplaceCancellation']['cancelledQuantity'])
                &&!in_array(ShipmentSourceStatus::value($p), ['cancelled','undelivered'],true)
                &&!in_array('invoiceCents',$p['source']['locked']??[],true);
            $idefixAmounts=[];
            $packages=[];$shippingLabels=[];$postalCodes=[];$neighborhoods=[];$deliveryCodes=[];
            foreach($sourceKey!==null?self::links($p):[] as $key){
                $source=$sources[$item['provider']][$key]??[];
                if($source)$packages[]=$source;
                $productCodes+=($codes[$item['provider']][$key][$sourceKey]??[]);
                if(!$billingEdited){
                    $office=self::taxOffice($source['details']??[]);
                    if($office!=='')$taxOffices[$office]=true;
                }
                $number=trim($source['orderNumber']??'');if($number!=='')$numbers[$number]=true;
                $name=trim($source['details']['recipientName']??$source['recipientName']??'');if($name!=='')$recipients[$name]=true;
                if(($forExport||$includeInvoiceIdentity||$includeShippingLabels||($includePaymentDetails&&!$prices)||$findInvoice||$readIdefixInvoice)&&$number!=='')foreach($source['details']['products']??[] as $line){
                    if(DeliveryFulfillment::key($source,$line)!==$sourceKey)continue;
                    if($forExport)$exportLines[$item['id']][]=$line;
                    if($includeShippingLabels){
                        $shippingLabels[]=DeliveryShippingLabels::forProduct($source,$line,true);
                        if($forExport){
                            $postal=trim((string)($source['details']['postalCode']??''));
                            $neighborhood=trim((string)($source['details']['neighborhood']??''));
                            $deliveryCode=(string)($source['deliveryCode']??'');
                            if(preg_match('/^[0-9]{5}$/D',$postal))$postalCodes[$postal]=true;
                            if(preg_match('/^[0-9]{8}$/D',$deliveryCode))$deliveryCodes[$deliveryCode]=true;
                            if($neighborhood!=='')$neighborhoods[$neighborhood]=true;
                        }
                    }
                    $identity=$source['provider']==='Pazarama'?$source['externalId']:$number;
                    if($includeInvoiceIdentity)$invoiceOrders[$identity]=$number;
                    if($includeProductIdentity)$productLines[$item['id']][]=[$item['provider'],$line];
                    if($readIdefixInvoice&&($line['quantity']??null)===($p['quantity']??null)
                        &&is_int($line['amountCents']??null)&&$line['amountCents']>=0){
                        $idefixAmounts[$line['amountCents']]=true;
                    }
                    if($findInvoice&&array_key_exists('invoiceCents',$line)&&($line['quantity']??null)===($p['quantity']??null)){
                        $item['invoiceCents']=$line['invoiceCents'];$findInvoice=false;
                    }
                    if(($includePaymentDetails&&!$prices)||$findInvoice)$priceLinks[$item['id']][]=[$item['provider'],$identity,(string)$line['lineId'],$p['quantity']??null];
                }
            }
            if(count($idefixAmounts)===1)$item['invoiceCents']=array_key_first($idefixAmounts);
            $item=array_replace($item,ShipmentDeliveryLocation::fields($item,$p,$packages));
            $recordedCode=$sourceKey===null?ShipmentProductCode::legacyCode($p,$item['provider'])
                :ShipmentProductCode::normalize($p['sellerStockCode']??null);
            if($recordedCode!=='')$productCodes[$recordedCode]=true;
            $skuNames=[];
            foreach(array_keys($productCodes) as $code)$skuNames[InventoryLiveSkuIdentity::normalize((string)$code)]=(string)$code;
            $item['productCode']=count($skuNames)===1?reset($skuNames):'';
            $item['taxOffice']=$billingEdited?'':(count($taxOffices)===1?(string)array_key_first($taxOffices):trim((string)($p['taxOffice']??'')));
            // The known package recipient is authoritative only when linked sources agree.
            if(trim($item['recipientName']??'')===''&&count($recipients)===1)$item['recipientName']=(string)array_key_first($recipients);
            $item['orderNumber']=$numbers?implode(', ',array_keys($numbers)):trim($p['orderNumber']??'');
            if($prices)$item['marketplaceAmounts']=$prices;
            if($shippingLabels)$item['shippingLabels']=DeliveryShippingLabels::merge($shippingLabels);
            if(count($postalCodes)===1)$item['postalCode']=(string)array_key_first($postalCodes);
            if(count($neighborhoods)===1)$item['neighborhood']=(string)array_key_first($neighborhoods);
            if(count($deliveryCodes)===1)$item['deliveryCode']=(string)array_key_first($deliveryCodes);
            if($findInvoice)$pendingInvoices[$item['id']]=true;
            if($includeInvoiceIdentity&&count($invoiceOrders)===1){
                $item['invoiceOrderIdentity']=(string)array_key_first($invoiceOrders);
                $item['orderNumber']=reset($invoiceOrders);
            }
            // Keep operational/editing data intact; label imported PTT identities by their actual source.
            if($item['provider']==='PTT AVM'&&isset($linked[$item['id']])&&!in_array('customerName',$p['source']['locked']??[],true)){
                foreach(self::links($p) as $key){
                    $source=$sources['PTT AVM'][$key]??[];
                    if($source&&!isset($source['manualCorrections']['buyerName'])&&trim($item['customerName']??'')===trim($source['details']['recipientName']??''))$item['customerNameSource']='recipient';
                }
            }
            $item['dataIssues']=[];
            if(trim($item['recipientName']??'')==='')$item['dataIssues'][]='Alıcı adı eksik';
            if($item['orderNumber']==='')$item['dataIssues'][]='Sipariş numarası doğrulanamadı';
            return $item;
        },$items);
        if($priceLinks){
            $amounts=(new ShipmentPaymentSnapshots($this->db))->read($company,$priceLinks);
            foreach($items as &$item){
                $match=$amounts[$item['id']]??[];
                if(isset($pendingInvoices[$item['id']]))$item['invoiceCents']=$match['netProductCents']??null;
                if($includePaymentDetails&&$match)$item['marketplaceAmounts']=$match;
            }
            unset($item);
        }
        if($forExport){
            $output=[];
            foreach($items as $item){
                $line=ShipmentExportLine::project($item,$exportLines[$item['id']]??[]);
                if($line!==null)$output[]=$line;
            }
            return $output;
        }
        if(!$productLines)return $items;
        $identities=ShipmentInvoiceProducts::identities($productLines);
        foreach($items as &$item)if(isset($identities[$item['id']]))$item['invoiceProductIdentity']=$identities[$item['id']];
        unset($item);
        return $items;
    }
    private function records(int $company,array $items):\Generator
    {
        foreach(array_chunk(array_column($items,'id'),100) as $ids){
            $rows=$this->db->all('SELECT id,provider,payload,source_key FROM shipment_entries WHERE company_id=? AND id IN ('.implode(',',array_fill(0,count($ids),'?')).')',[$company,...$ids]);
            foreach($rows as $row)yield [$row,$this->cipher->open($company,'shipment:'.$row['id'],$row['payload'])];
        }
    }
    private static function taxOffice(array $contact):string
    {
        $office=trim((string)($contact['taxOffice']??''));
        if($office!==''||!preg_match('/(?:Vergi\\s*dairesi|V\\s*\\.\\s*D\\s*\\.?)\\s*[:：]\\s*([^\\r\\n]+)/iu',(string)($contact['invoiceAddress']??''),$match))return $office;
        return trim($match[1]);
    }
    private static function links(array $p):array{return array_values(array_unique(array_filter([$p['sourceDeliveryId']??null,...($p['sourceDeliveryIds']??[])])));}
}

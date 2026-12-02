<?php
declare(strict_types=1);
namespace Omnigo;

/** Kod teslimata aittir; tekrar baskıda korunur ve başka teslimata verilmez. */
final class DeliveryTrackingCodes
{
    public function __construct(private Database $db,private ?\Closure $generator=null) {}

    public function attach(int $company,array $documents): array
    {
        $write=function()use($company,$documents){
            if(!$this->db->one('SELECT id FROM companies WHERE id=?'.$this->db->lock(),[$company]))Http::fail(404,'Mağaza bulunamadı.');
            foreach($documents as &$document){
                $ids=array_values(array_unique(array_map('intval',$document['sourceOrderIds']??[$document['id']??0])));
                sort($ids,SORT_NUMERIC);
                if(!$ids||$ids[0]<1||count($ids)>250)throw new \LogicException('Teslimat kaydı doğrulanamadı.');
                $placeholders=implode(',',array_fill(0,count($ids),'?'));
                $rows=$this->db->all('SELECT id FROM delivery_orders WHERE company_id=? AND id IN ('.$placeholders.')',[$company,...$ids]);
                if(count($rows)!==count($ids))Http::fail(404,'Teslimat kaydı bulunamadı.');
                $document['deliveryCode']=$this->reserve($company,DeliveryDispatchScope::documentKey($document),$ids);
                unset($document['sourceOrderIds']);
            }
            unset($document);
            return $documents;
        };
        return $this->db->pdo->inTransaction()?$write():$this->db->transaction($write);
    }

    private function reserve(int $company,string $key,array $ids): string
    {
        for($attempt=0;$attempt<32;$attempt++){
            $prior=$this->db->one('SELECT code,order_ids FROM '.DeliveryTrackingSchema::TABLE.' WHERE company_id=? AND document_key=?'.$this->db->lock(),[$company,$key]);
            if($prior){
                $saved=json_decode($prior['order_ids'],true,16,JSON_THROW_ON_ERROR);
                $merged=array_values(array_unique([...$saved,...$ids]));sort($merged,SORT_NUMERIC);
                if(count($merged)>250)Http::fail(409,'Bu teslimattaki paket sayısı sorgulama sınırını aşıyor.');
                if($merged!==$saved)$this->db->run('UPDATE '.DeliveryTrackingSchema::TABLE.' SET order_ids=? WHERE code=? AND company_id=?',[json_encode($merged,JSON_THROW_ON_ERROR),$prior['code'],$company]);
                return (string)$prior['code'];
            }
            $code=$this->generator?($this->generator)():str_pad((string)random_int(0,99999999),8,'0',STR_PAD_LEFT);
            if(!is_string($code)||!preg_match('/^[0-9]{8}$/D',$code))throw new \LogicException('Teslimat kodu üretilemedi.');
            try{
                $this->db->run('INSERT INTO '.DeliveryTrackingSchema::TABLE.' (code,company_id,document_key,order_ids,created) VALUES(?,?,?,?,?)',[$code,$company,$key,json_encode($ids,JSON_THROW_ON_ERROR),gmdate('c')]);
                return $code;
            }catch(\PDOException $error){
                // Yalnız doğrulanmış kod çakışması yeniden denenir; diğer veritabanı hataları gizlenmez.
                if(!$this->db->one('SELECT code FROM '.DeliveryTrackingSchema::TABLE.' WHERE code=?',[$code]))throw $error;
            }
        }
        Http::fail(503,'Teslimat kodu şu anda oluşturulamıyor. Lütfen tekrar deneyin.');
    }
}

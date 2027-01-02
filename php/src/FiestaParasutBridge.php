<?php
declare(strict_types=1);
namespace Omnigo;

/** Restricted first-party reads and verified sales offers and individually authorized e-documents. Only the request signer is available to the portal. */
final class FiestaParasutBridge
{
    public const ENDPOINT='https://www.fiestaankastre.com/admin/parasut/kopru';
    private const KEY='fiesta-parasut-bridge-v1.enc';

    private function __construct(private CommerceTransport $http, private string $signer){}

    public static function installed(int $company):bool
    {
        return $company===4&&is_file(dirname(__DIR__).'/storage/'.self::KEY);
    }

    public static function connect(Database $db,int $company,CommerceTransport $http):self
    {
        if(!self::installed($company)||!FiestaPaytrPayouts::matches($db,$company))throw new CommerceFailure('Fiesta mağazası doğrulanamadı.',false,0,403);
        try{
            $dir=dirname(__DIR__).'/storage';
            $sealed=file_get_contents($dir.'/'.self::KEY);
            if(!is_string($sealed)||$sealed==='')throw new \RuntimeException();
            $entry=(new DeliveryCipher($dir.'/backup.key'))->open($company,'fiesta-parasut-bridge:v1',$sealed);
            if(!is_string($entry['privateKey']??null))throw new \RuntimeException();
            return new self($http,$entry['privateKey']);
        }catch(\Throwable){throw new CommerceFailure('Fiesta bağlantısı için sunucu ayarlarını kontrol edin.');}
    }

    private function read(array $input):array
    {
        try{
            $time=time();
            $nonce=bin2hex(random_bytes(24));
            $body=CommerceTransport::json(['company'=>4]+$input);
            if(!openssl_sign("fiesta-parasut-v1\n$time\n$nonce\n$body",$sig,$this->signer,OPENSSL_ALGO_SHA256))
                throw new \RuntimeException();
            $reply=$this->http->send('POST',self::ENDPOINT,[
                'Content-Type: application/json','X-Fiesta-Time: '.$time,'X-Fiesta-Nonce: '.$nonce,'X-Fiesta-Signature: '.base64_encode($sig)
            ],$body);
            $status=(int)$reply['status'];
            if($status!==200)throw new CommerceFailure(match($status){
                401=>'Fiesta sayfasından Paraşüt yetkisini yenileyin.',
                403=>'Fiesta bağlantı imzası veya firma erişimi doğrulanamadı.',
                404=>'Belge bağlı firmada bulunamadı.',
                409=>'Fiesta bağlantısı henüz hazır değil veya başka bir okuma sürüyor.',
                422=>'Sipariş, belge durumu, tarih veya tutar eşleşmedi.',
                429=>'Paraşüt istek sınırına ulaşıldı. Biraz sonra tekrar deneyin.',
                default=>'Fiesta bağlantısı doğrulanamadı.'
            },$status>=500||in_array($status,[429,409],true),30,$status);
            $data=$reply['body']['data']??null;
            if(!is_array($data))throw new \RuntimeException();
            return $data;
        }catch(CommerceFailure $e){throw $e;}
        catch(\Throwable){throw new CommerceFailure('Fiesta yanıtı okunamadı.');}
    }

    public function status():array
    {
        $s=$this->read(['action'=>'status']);
        if(($s['ok']??false)!==true||($s['mode']??null)!=='read'||!is_int($s['checked']??null))
            throw new CommerceFailure('Fiesta yetkisi doğrulanamadı.');
        return ['checked'=>$s['checked'],'mode'=>'read','offline'=>($s['offline']??false)===true];
    }

    public function page(string $action,int $page,?string $id=null):array
    {
        if(!in_array($action,['products','warehouses','levels','mainLevels'],true)||$page<1||$page>10000||
           ($action==='levels'?!preg_match('/^[1-9][0-9]{0,23}$/D',(string)$id):$id!==null))
            throw new CommerceFailure('Geçersiz ürün veya depo sorgusu.');
        $input=['action'=>$action,'page'=>$page];
        if($id!==null)$input['id']=$id;
        $r=$this->read($input);
        if(($r['page']??null)!==$page||!is_int($r['pages']??null)||$r['pages']<0||$r['pages']>10000||$page>max(1,$r['pages'])||
          !is_array($r['rows']??null)||!array_is_list($r['rows'])||count($r['rows'])>25||(!$r['pages']&&$r['rows']))
            throw new CommerceFailure('Paraşüt sayfa bütünlüğü doğrulanamadı.');
        return $r;
    }

    public function history(string $resource,int $page,bool $archived=false):array
    {
        if(!in_array($resource,FiestaParasutHistory::RESOURCES,true)||$page<1||$page>10000||($archived&&!in_array($resource,['sales','offers'],true)))
            throw new CommerceFailure('Geçersiz geçmiş sorgusu.');
        $input=['action'=>'history','resource'=>$resource,'page'=>$page];
        if($archived)$input['archived']=true;
        return $this->read($input);
    }

    public function offer(array $order,?string $verifyId=null):string
    {
        if(($order['confirmed']??false)!==true||($order['live']??false)!==true||isset($order['action'])||isset($order['company']))
            throw new CommerceFailure('Sipariş yetkisi doğrulanamadı.');
        $r=$this->read(['action'=>$verifyId===null?'createOffer':'verifyOffer','id'=>$verifyId]+$order);
        if(($r['kind']??'')!=='sales_offer'||($r['key']??null)!==$order['key']||($r['total']??null)!==$order['total']||
            !is_string($r['id']??null)||!preg_match('/^[1-9][0-9]{0,23}$/D',$r['id'])||($verifyId!==null&&$verifyId!==$r['id']))
            throw new CommerceFailure('Paraşüt teklifi doğrulanamadı.');
        return $r['id'];
    }

    public function document(string $action,array $payload):array
    {
        if(!in_array($action,['prepareDocument','issueDocument','checkDocument'],true)||
            ($payload['confirmed']??false)!==true||($payload['live']??false)!==true||
            isset($payload['action'])||isset($payload['company'])||!isset($payload['offer'],$payload['actor'],$payload['key'],$payload['total']))
            throw new CommerceFailure('Belge yetkisi doğrulanamadı.');
        $result=$this->read(['action'=>$action]+$payload);
        foreach(['key','total','offer'] as $field)if(($result[$field]??null)!==$payload[$field])
            throw new CommerceFailure('Belge yanıtı siparişle eşleşmedi.');
        return $result;
    }

    public function invoice(string $order,string $id,string $created,int $amount):array
    {
        if(!preg_match('/^[a-f0-9]{24}$/D',$order)||!preg_match('/^[1-9][0-9]{0,23}$/D',$id)||$amount<1||$created==='')
            throw new CommerceFailure('Sipariş doğrulanamadı.');
        try{$issued=(new \DateTimeImmutable($created))->setTimezone(new \DateTimeZone('Europe/Istanbul'))->format('Y-m-d');}
        catch(\Throwable){throw new CommerceFailure('Sipariş tarihi doğrulanamadı.');}
        $r=$this->read(['action'=>'match','id'=>$id,'reference'=>'OG-'.strtoupper($order),'issued'=>$issued,
          'approved'=>true,'state'=>'paid','total'=>$amount]);
        if(($r['id']??null)!==$id||($r['total']??null)!==$amount||!is_string($r['number']??null)||
           !preg_match('~^[a-zA-Z0-9][a-zA-Z0-9._/-]{1,63}$~D',$r['number'])||!is_string($r['date']??null)||
           $r['date']<$issued||!preg_match('/^\d{4}-\d\d-\d\d$/D',$r['date']))
            throw new CommerceFailure('Fiesta faturası doğrulanamadı.');
        return ['document'=>'invoice','reference'=>$r['number'],'issued'=>$r['date'],'amountCents'=>$amount,'parasutId'=>$id];
    }

    public function depotPage(string $action,int $page,?string $id=null,bool $nonzero=false):array
    {
        if(!in_array($action,['catalogProducts','depotLevels'],true)||$page<1||$page>100||
            ($action==='depotLevels'?!preg_match('/^[1-9]\d{0,23}$/D',(string)$id):$id!==null))
            throw new CommerceFailure('Depo isteği geçersiz.');
        $input=['action'=>$action,'page'=>$page];
        if($id!==null)$input['id']=$id;
        if($nonzero)$input['nonzero']=true;
        $r=$this->read($input);
        if($nonzero&&($r['compact']??null)!==true)throw new CommerceFailure('Depo filtresi eksik.');
        if(($r['page']??null)!==$page||!is_int($r['pages']??null)||$r['pages']<0||$r['pages']>100||!is_int($r['total']??null)||
          !is_array($r['rows']??null)||!array_is_list($r['rows'])||count($r['rows'])>25||(!$r['pages']&&$r['rows']))
            throw new CommerceFailure('Depo verileri eksik geldi.');
        return $r;
    }

    public function editCatalogField(array $fields):array
    {
        if(!isset($fields['id'],$fields['changed'],$fields['field'],$fields['value'])||!array_key_exists('before',$fields))
            throw new CommerceFailure('Kart değişikliği eksik.');
        return $this->read(['action'=>'catalogEdit','intent'=>'explicit-catalog-edit']+array_intersect_key($fields,
            array_flip(['field','id','before','value','changed','depot'])));
    }

}

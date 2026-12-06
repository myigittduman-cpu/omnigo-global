<?php
declare(strict_types=1);
namespace Omnigo;

/** Varsayılan kapalı; bu geliştirme sürümünde yalnız yönetici test işlemleri. */
final class CommerceRoutes
{
    private DeliveryCipher $cipher;
    private CommerceQueue $queue;
    public function __construct(private Database $db,private Security $security,private array $config)
    {$this->cipher=new DeliveryCipher($config['commerce']['key_path']??dirname(__DIR__).'/storage/backup.key');$this->queue=new CommerceQueue($db,$this->cipher);}
    public static function callbackPath(string $path):bool{return in_array($path,['/api/commerce/callback/paytr','/api/commerce/callback/iyzico'],true);}
    private function ready():void
    {if(empty($this->config['commerce']['enabled'])||!empty($this->config['store_review'])||!CommerceSchema::ready($this->db))Http::fail(404,'Test bağlantı alanı açık değil.');}
    public function callback(string $path,string $method):never
    {
        $this->ready();$expected=parse_url($this->config['origin']);$host=($expected['host']??'').(isset($expected['port'])?':'.$expected['port']:'');
        if(($_SERVER['HTTP_HOST']??'')!==$host||(($expected['scheme']??'')==='https'&&($_SERVER['HTTPS']??'')!=='on'))Http::fail(403,'Adres doğrulanamadı.');
        if(!self::callbackPath($path)||$method!=='POST')Http::fail(405,'Bildirim işlemi desteklenmiyor.');
        if(!str_starts_with($_SERVER['CONTENT_TYPE']??'','application/x-www-form-urlencoded'))Http::fail(415,'Ödeme bildirimi biçimi geçersiz.');
        $raw=file_get_contents('php://input',false,null,0,16385);if(strlen($raw)>16384)Http::fail(413,'Ödeme bildirimi çok büyük.');parse_str($raw,$post);
        header('Content-Type: text/plain; charset=utf-8');header('Cache-Control: no-store');header('X-Content-Type-Options: nosniff');header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'");
        $payments=new CommercePayments($this->db,$this->cipher);
        if($path==='/api/commerce/callback/paytr'){$payments->paytr($post);echo 'OK';exit;}
        $job=$_GET['job']??'';if(!is_string($job))Http::fail(400,'Ödeme işlemi geçersiz.');$payments->iyzico($job,$post);echo 'Ödeme sonucu doğrulanmak üzere sıraya alındı.';exit;
    }
    public function handle(string $path,string $method,array $user):void
    {
        if(!str_starts_with($path,'/api/commerce/'))return;
        if($path==='/api/commerce/parasut/connection-check'){
            Security::admin($user);
            PortalAccess::assertRole($this->config,'admin');
            if(!empty($this->config['store_review']))Http::fail(404,'Paraşüt bağlantı denemesi bu ortamda açık değil.');
            if($method!=='POST')Http::fail(405,'Paraşüt bağlantı denemesi işlemi desteklenmiyor.');
            $company=$this->security->company($user,$_GET['company']??null);
            $input=Http::body(8192);
            $mode=Validation::choice($input['mode']??null,['live','test']);
            $action=Validation::choice($input['action']??null,['start','complete']);
            $this->security->consumeAttempt(hash('sha256','parasut-check:'.$user['id'].':'.$company.':'.$action));
            $check=new ParasutConnectionCheck($this->db,$this->cipher,new CommerceTransport());
            Http::json($action==='start'?$check->start($company,$user,$mode,$this->config['origin'],$input):$check->complete($company,$user,$mode,$input));
        }
        $this->ready();Security::admin($user);
        $oauth=new CommerceOAuth($this->db,$this->cipher,$this->queue,$this->config['commerce']['parasut_redirect']??'',$this->config['origin']);
        if($path==='/api/commerce/oauth/context'){
            if($method==='GET')Http::json($oauth->context($user,$_GET['state']??null));
            if($method==='POST'){
                $input=Http::body(8192);
                Http::json($oauth->context($user,$input['state']??null,$input['mode']??null));
            }
        }
        $company=$this->security->company($user,$_GET['company']??null);
        $connections=new CommerceConnections($this->db,$this->cipher);$input=$method==='POST'||$method==='PUT'?Http::body(65536):[];
        if($path==='/api/commerce/connections'){
            if($method==='GET')Http::json(['items'=>array_map(fn($p)=>$connections->summary($company,$p),array_keys(CommerceConnections::FIELDS))]);
            if($method==='PUT')Http::json($connections->save($company,Validation::choice($input['provider']??null,array_keys(CommerceConnections::FIELDS)),$input,$user));
        }
        if($path==='/api/commerce/jobs'&&$method==='GET')Http::json($this->queue->read($company,Validation::text($_GET['key']??null,'Aktarım',32)));
        if($path==='/api/commerce/oauth/start'&&$method==='POST')Http::json($oauth->start($company,$user));
        if($path==='/api/commerce/oauth/complete'&&$method==='POST')Http::json($oauth->finish($company,$user,$input),202);
        if($path==='/api/commerce/parasut/inventory'&&$method==='POST'){
            if(!$connections->summary($company,'parasut')['authorized'])Http::fail(409,'Önce Paraşüt test hesabını yetkilendirin.');
            $payload=['productId'=>ParasutInventory::id($input['productId']??null),'warehouseId'=>ParasutInventory::id($input['warehouseId']??null)];
            $key=Validation::text($input['requestKey']??null,'İşlem kimliği',64);
            Http::json($this->queue->enqueue($company,'parasut','inventory_read',$key,$payload),202);
        }
        if($path==='/api/commerce/parasut/stock-preview'&&$method==='POST'){
            if(!$connections->summary($company,'parasut')['authorized'])Http::fail(409,'Önce Paraşüt test hesabını yetkilendirin.');
            $payload=['warehouseId'=>ParasutInventory::id($input['warehouseId']??null),'products'=>ParasutStockPreview::selection($input['products']??null)];
            $key=Validation::text($input['requestKey']??null,'İşlem kimliği',64);
            Http::json($this->queue->enqueue($company,'parasut','stock_preview',$key,$payload),202);
        }
        if($path==='/api/commerce/checkout'&&$method==='POST'){
            $provider=Validation::choice($input['provider']??null,['paytr','iyzico']);$order=CommerceCheckout::website($this->db,$company,$input);$order['ip']=CommerceCheckout::ip($_SERVER['REMOTE_ADDR']??'');
            Http::json($this->queue->enqueue($company,$provider,'checkout',Validation::text($input['requestKey']??null,'İşlem kimliği',64),$order),202);
        }
        if(in_array($path,['/api/commerce/invoices/preview','/api/commerce/invoices'],true)&&$method==='POST'){
            Validation::choice($input['source']??'marketplace',['website','marketplace']);
            $invoice=($input['source']??'marketplace')==='website'?CommerceInvoice::website($this->db,$this->cipher,$company,$input):CommerceInvoice::marketplace($this->db,$company,$input);$hash=hash('sha256',CommerceTransport::json($invoice));
            if($path==='/api/commerce/invoices/preview')Http::json(['preview'=>$invoice['document'],'hash'=>$hash,'testMode'=>true,'legalized'=>false]);
            if(($input['previewHash']??null)!==$hash)Http::fail(409,'Fatura önizlemesini yenileyip tekrar onaylayın.');
            Http::json($this->queue->enqueue($company,'parasut','invoice',CommerceInvoice::requestKey($invoice),$invoice),202);
        }
        Http::fail(405,'Test bağlantısı işlemi desteklenmiyor.');
    }
}

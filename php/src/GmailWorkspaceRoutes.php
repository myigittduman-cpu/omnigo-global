<?php
declare(strict_types=1);
namespace Omnigo;

final class GmailWorkspaceRoutes
{
    public function __construct(private Database $db,private Security $security,private array $config){}

    private function connector():GmailWorkspace
    {
        $settings=[];
        if(empty($this->config['store_review'])){
            $settings=$this->config['gmail']??[];
            $file=dirname(__DIR__).'/storage/gmail.config.php';
            if(is_file($file)){
                $private=require $file;
                if(is_array($private))$settings=array_replace($settings,$private);
            }
        }
        return new GmailWorkspace($this->db,$settings,$this->config['origin'],
            new DeliveryCipher(dirname(__DIR__).'/storage/backup.key'));
    }

    public function callback(string $path,string $method):void
    {
        if($path!=='/api/gmail/callback'||$method!=='GET')return;
        $connector=$this->connector();
        if(!empty($this->config['store_review']))Http::fail(404,'Gmail bağlantısı bu ortamda etkin değil.');
        $state=$_GET['state']??null;$code=$_GET['code']??null;
        if(!is_string($state)||!is_string($code))Http::fail(400,'Google bağlantısı tamamlanmadı.');
        $connector->accept($state,$code,$this->security);
        header('Content-Type: text/html; charset=utf-8');
        echo '<!doctype html><html lang="tr"><meta charset="utf-8"><title>Gmail bağlandı</title><p>Gmail hesabınız bağlandı. Bu sekmeyi kapatıp Omnigo’da Gelen kutusunu yenileyin.</p></html>';
        exit;
    }

    public function handle(string $path,string $method,array $user):void
    {
        if(!str_starts_with($path,'/api/gmail/'))return;
        if(!empty($this->config['store_review'])||!empty($user['websiteOnly']))Http::fail(404,'E-posta bu hesapta kullanılmıyor.');
        Security::admin($user);
        $connector=$this->connector();
        if(preg_match('~^/api/gmail/assignments/([1-9][0-9]*)$~D',$path,$match)){
            $target=$this->db->one("SELECT * FROM users WHERE id=? AND role IN ('admin','client')",[(int)$match[1]]);
            if(!$target||($target['company_id']!==null&&!PortalCompanies::find($this->db,(int)$target['company_id']))
                ||!$this->security->active((int)$target['id'])||WebsiteAccountScope::matches($this->db,$target))
                Http::fail(404,'Portal kullanıcısı bulunamadı.');
            $company=(int)$target['company_id'];
            $owner=(int)$target['id'];
            if($method==='GET')Http::json($connector->assignment($company,$owner));
            if($method==='PUT')Http::json($connector->assign($company,$owner,Http::body(8192,true)));
            Http::fail(404,'E-posta ayarı bulunamadı.');
        }
        $actor=(int)$user['id'];
        $store=self::field($_GET,'company');
        if($store!==''&&!preg_match('/^[1-9][0-9]{0,9}$/D',$store))Http::fail(400,'Mağaza seçimi geçersiz.');
        if($store!=='')$this->security->company($user,$store);
        if($path==='/api/gmail/mailboxes'&&$method==='GET'){
            $accounts=[['id'=>'shared','name'=>'Omnigo Global',...$connector->status(0,0)],
                ['id'=>'personal','name'=>'Kişisel posta kutusu','ownerId'=>$actor,...$connector->status((int)$user['company_id'],$actor)]];
            if($store!==''){
                foreach($this->db->all("SELECT id,name FROM users WHERE company_id=? AND role='client' ORDER BY name,id",[(int)$store]) as $target){
                    $owner=(int)$target['id'];
                    if(GmailWorkspace::managedOwner($this->db,$this->security,(int)$store,$owner))
                        $accounts[]=['id'=>'customer:'.$owner,'name'=>$target['name'],'ownerId'=>$owner,...$connector->status((int)$store,$owner)];
                }
            }
            Http::json(['accounts'=>$accounts]);
        }
        $selection=self::field($_GET,'mailbox','shared');
        $managed=false;
        if(preg_match('/^customer:([1-9][0-9]{0,9})$/D',$selection,$match)){
            $company=(int)$store;$owner=(int)$match[1];
            if(!GmailWorkspace::managedOwner($this->db,$this->security,$company,$owner))Http::fail(404,'Bu mağazanın posta kutusu bulunamadı.');
            $managed=true;
        }elseif(in_array($selection,['shared','personal'],true)){
            $company=$selection==='shared'?0:(int)$user['company_id'];
            $owner=$selection==='shared'?0:$actor;
        }else Http::fail(400,'Posta kutusu seçimi geçersiz.');
        if($path==='/api/gmail/status'&&$method==='GET'){
            $result=$connector->status($company,$owner);
            Http::json($result);
        }
        if($path==='/api/gmail/authorize'&&$method==='POST'){
            $emptyTrash=($_GET['purpose']??null)==='empty-trash';
            $this->security->consumeAttempt(hash('sha256','gmail-authorization:'.$actor));
            Http::json(['url'=>$connector->authorize($company,$owner,$user,$emptyTrash,$managed)]);
        }
        if($path==='/api/gmail/disconnect'&&$method==='POST'){
            if((Http::body(1024,true)['confirmed']??null)!==true)Http::fail(400,'Posta kutusundan çıkışı onaylayın.');
            $connector->disconnect($company,$owner);Http::json(['disconnected'=>true]);
        }
        $options=['/api/gmail/list'=>'GET','/api/gmail/thread'=>'GET','/api/gmail/send'=>'POST','/api/gmail/update'=>'POST',
            '/api/gmail/trash-selected'=>'POST','/api/gmail/empty-trash'=>'POST'];
        if(($options[$path]??null)!==$method)Http::fail(404,'Gmail işlemi bulunamadı.');
        if($path==='/api/gmail/empty-trash'){
            $body=Http::body(1024,true);
            if(($body['confirmed']??null)!==true)Http::fail(400,'Çöp kutusunu boşaltma işlemini onaylayın.');
            $previous=self::field($body,'previousBatch');
            if($previous!==''&&!preg_match('/^[a-f0-9]{64}$/D',$previous))Http::fail(400,'Silme işleminin durumu geçersiz.');
            Http::json((new GmailMessages($connector->gmail($company,$owner,true)))->emptyTrash($previous));
        }
        $mail=new GmailMessages($connector->gmail($company,$owner));
        if($path==='/api/gmail/list')Http::json($mail->list(self::field($_GET,'folder','inbox'),self::field($_GET,'q'),self::field($_GET,'page')));
        if($path==='/api/gmail/thread')Http::json($mail->thread(self::field($_GET,'id')));
        $body=Http::body(131072,true);
        if($path==='/api/gmail/trash-selected')Http::json($mail->trashSelected($body['ids']??null));
        if($path==='/api/gmail/send'){
            $email=$connector->status($company,$owner)['email'];
            if(!is_string($email))Http::fail(409,'Gmail hesabı bağlantısını yenileyin.');
            Http::json($mail->send($body,$email));
        }
        Http::json($mail->update(self::field($body,'id'),self::field($body,'action')));
    }

    private static function field(array $data,string $name,string $default=''):string
    {
        $value=$data[$name]??$default;
        if(!is_string($value))Http::fail(400,'Gmail isteği geçersiz.');
        return $value;
    }
}

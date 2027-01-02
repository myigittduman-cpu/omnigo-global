<?php
declare(strict_types=1);
namespace Omnigo;

/** A session that passed the global management lock is still not an ownership grant. */
final class WebsiteOwnerAccess
{
    public const LEVELS=[
        'viewer'=>'Görüntüleme', 'orders'=>'Sipariş işlemleri',
        'editor'=>'Taslak ve medya', 'manager'=>'Tam site yönetimi'
    ];

    public function __construct(private Database $db){}

    /** Account management is shared by active Omnigo admins on the management origin. */
    public static function canManageAccounts(Database $db,array $actor):bool
    {
        if(($actor['role']??'')!=='admin'||empty($actor['id'])||!empty($actor['websitePanel'])||!empty($actor['websiteOnly']))return false;
        $config=PortalConfiguration::load(dirname(__DIR__).'/config.php');
        $origin=$config['portals']['admin']??'';
        if(!empty($config['store_review'])||!$origin||'https://'.($_SERVER['HTTP_HOST']??'')!==$origin)return false;
        return (bool)$db->one("SELECT u.id FROM users u
            LEFT JOIN account_controls c ON c.user_id=u.id LEFT JOIN account_profiles p ON p.user_id=u.id
            WHERE u.id=? AND u.role='admin' AND u.company_id IS NULL AND COALESCE(c.active,1)=1 AND p.deleted_at IS NULL",[(int)$actor['id']]);
    }

    public static function requireAccountManager(Database $db,array $actor):void
    {
        if(!self::canManageAccounts($db,$actor))Http::fail(403,'Omnigo Yöneticisi hesabı gerekiyor.');
    }

    /** Domain, infrastructure and backup permissions remain exclusive to the pinned owner. */
    public static function allowed(Database $db,array $actor):bool
    {
        if(!self::canManageAccounts($db,$actor))return false;
        return self::isPinned($db,$actor);
    }

    private static function isPinned(Database $db,array $actor):bool
    {
        $pin=WebsitePanelMember::registry($db)?->one('SELECT user_id FROM website_panel_owner WHERE singleton=1');
        return $pin&&(int)$pin['user_id']===(int)$actor['id'];
    }

    public static function requireOwner(Database $db,array $actor):void
    {
        if(!self::allowed($db,$actor))Http::fail(403,'Web erişimini yalnız uygulama sahibi yönetebilir.');
    }

    public static function protectAccount(Database $db,array $actor,int $id):void
    {
        $pin=WebsitePanelMember::registry($db)?->one('SELECT user_id FROM website_panel_owner WHERE singleton=1');
        $user=$db->one('SELECT id,company_id,role FROM users WHERE id=?',[$id]);
        if((int)($pin['user_id']??0)===$id||($user&&WebsiteAccountScope::matches($db,$user)))self::requireOwner($db,$actor);
    }

    private function shop(int $company,bool $lock=false):array
    {
        $suffix=$lock?$this->db->lock():'';
        $shop=$this->db->one('SELECT id,name FROM companies WHERE id=?'.$suffix,[$company])??Http::fail(404,'Mağaza bulunamadı.');
        $profile=$this->db->one('SELECT payload FROM company_profiles WHERE company_id=?'.$suffix,[$company]);
        $primary=(int)(json_decode($profile['payload']??'{}',true,32,JSON_THROW_ON_ERROR)['websiteAccountId']??0);
        $user=$primary?$this->db->one("SELECT u.*,n.username,COALESCE(c.active,1) AS active,p.version AS profile_version,p.deleted_at
            FROM users u LEFT JOIN user_login_names n ON n.user_id=u.id LEFT JOIN account_controls c ON c.user_id=u.id
            LEFT JOIN account_profiles p ON p.user_id=u.id WHERE u.id=? AND u.company_id=? AND u.role='client'".$suffix,[$primary,$company]):null;
        $valid=$user&&$user['deleted_at']===null&&!WebsiteSession::isSiteOnlyAccount($user);
        return ['name'=>$shop['name'],'assigned'=>$primary,'user'=>$valid?$user:null];
    }

    public function overview(array $actor,int $company):array
    {
        self::requireAccountManager($this->db,$actor);
        $registry=WebsitePanelMember::registry($this->db)??Http::fail(503,'Web yetki kaydı açılamadı.');
        $shop=$this->shop($company);
        $primary=$shop['user'];
        $policy=WebsitePanelMember::control($registry,$company,'store');
        $ownerTools=self::isPinned($this->db,$actor);
        $members=[];
        if($primary&&$ownerTools){
            $rows=$registry->all('SELECT m.member_id,m.username,m.active,p.access_level,p.version FROM website_panel_members m
                LEFT JOIN website_panel_control p ON p.company_id=m.company_id AND p.subject=m.member_id
                WHERE m.company_id=? AND m.owner_id=? ORDER BY m.username',[$company,$primary['id']]);
            foreach($rows as $row)$members[]=['id'=>$row['member_id'],'username'=>$row['username'],'active'=>(bool)$row['active'],
                'level'=>$row['access_level']??'manager','revision'=>$row['version']??'initial'];
        }
        $events=$registry->all('SELECT action,subject,created FROM website_panel_events WHERE company_id=? ORDER BY id DESC LIMIT 12',[$company]);
        $entry=WebsitePanel::entryFor($this->db,$company);
        $schema=WebsiteSchema::ready($this->db)&&WebsiteSchema::sessionsReady($this->db);
        $workspace=$schema?$this->db->one('SELECT COUNT(*) AS total,COUNT(published_version) AS published
            FROM website_projects WHERE company_id=?',[$company]):null;
        $url=$schema&&$entry?WebsiteDomainLogin::loginUrl($this->db,$company):null;
        $issues=[];
        if(!$schema||!WebsitePortalAvailability::managementOpen())$issues[]='Web paneli hizmeti kapalı.';
        if(!$primary)$issues[]=$shop['assigned']?'Ana hesap bağlantısını kontrol edin.':'Mağaza için ana web hesabı oluşturun.';
        elseif(!(int)$primary['active']||CustomerInitialPassword::required($this->db,$primary))$issues[]='Ana hesap pasif veya şifre yenilemesi gerekiyor.';
        if(!$entry)$issues[]='Mağaza alan adı için güvenli panel yönlendirmesi kurulmamış.';
        elseif(!$url)$issues[]='Kayıtlı alan adında yayımlanmış bir site bulunamadı.';
        if(!(int)$policy['enabled'])$issues[]='Panel girişleri durduruldu.';
        return [
            'company'=>$company,'name'=>$shop['name'],'loginUrl'=>$url,'issues'=>$issues,
            'ownerTools'=>$ownerTools,
            'enabled'=>(bool)$policy['enabled'],'revision'=>$policy['version'],
            'canCreate'=>!$shop['assigned']&&!WebsiteSession::customerAccount($company),
            'primary'=>$primary?['id'=>(int)$primary['id'],'username'=>$primary['username']?:$primary['email'],
                'name'=>$primary['name'],'email'=>$primary['email'],
                'active'=>(bool)$primary['active'],'revision'=>AccountDirectory::revision($primary)]:null,
            'workspace'=>$workspace?['count'=>(int)$workspace['total'],'published'=>(int)$workspace['published']]:null,
            'levels'=>self::LEVELS,'members'=>$members,'events'=>$events
        ];
    }

    private static function name(mixed $raw):string
    {
        $name=LoginIdentity::validate($raw);
        if(strlen($name)>100||preg_match('/[\s@]/u',$name))Http::fail(400,'Boşluk ve @ içermeyen en fazla 100 baytlık bir kullanıcı adı seçin.');
        return $name;
    }

    private static function checkVersion(array $input,string $version):void
    {
        if(($input['revision']??null)!==$version)Http::fail(409,'Kayıt değişti. Listeyi yenileyip tekrar deneyin.');
    }

    private function primary(array $actor,int $company,array $input):void
    {
        $shop=$this->shop($company);
        if($shop['assigned']||WebsiteSession::customerAccount($company))Http::fail(409,'Mağazanın web hesabı zaten var.');
        $account=Validation::account($input,true);
        $account['username']=self::name($input['username']??null);
        $account['websiteOnly']=true;
        if($this->db->one('SELECT id FROM users WHERE email=?',[$account['email']]))Http::fail(409,'E-posta zaten kullanılıyor.');
        CustomerUserProvisioning::create($this->db,$actor,$company,$account);
    }

    private function editPrimary(array $actor,int $company,array $input):void
    {
        $shop=$this->shop($company);
        if(!$shop['user']||($input['owner']??null)!==$shop['assigned'])Http::fail(409,'Ana hesap değişti.');
        $user=$shop['user'];
        self::checkVersion($input,AccountDirectory::revision($user));
        (new AccountDirectoryWriter($this->db))->save($actor,$shop['assigned'],[
            'name'=>$input['name']??$user['name'],'email'=>$input['email']??$user['email'],
            'role'=>'client','companyId'=>$company,
            'username'=>self::name($input['username']??null),'active'=>$input['active']??null,
            'password'=>$input['password']??'','revision'=>$input['revision']
        ]);
    }

    public function change(array $actor,int $company,array $input):void
    {
        self::requireAccountManager($this->db,$actor);
        $action=$input['action']??'';
        if(!in_array($action,['primary','editPrimary','store','signout'],true))self::requireOwner($this->db,$actor);
        if(!in_array($action,['primary','editPrimary','add','edit','revoke','store','signout'],true))Http::fail(400,'Web işlemi geçersiz.');
        if($action==='editPrimary'){$this->editPrimary($actor,$company,$input);return;}
        if($action==='primary'){$this->primary($actor,$company,$input);return;}
        $registry=WebsitePanelMember::registry($this->db)??Http::fail(503,'Web yetki kaydı açılamadı.');
        $hash=null;
        if($action==='add'||($action==='edit'&&($input['password']??'')!=='')){
            $hash=Security::hashPassword(StoreAccountCredentials::validate($input['password']??null));
        }
        try{
            $this->db->transaction(function()use($registry,$actor,$company,$input,$action,$hash):void{
                $shop=$this->shop($company,true);
                if(!$shop['user']||($input['owner']??null)!==$shop['assigned'])Http::fail(409,'Ana web hesabını yeniden kontrol edin.');
                $save=function()use($registry,$actor,$company,$input,$action,$hash,$shop):void{
                    $store=WebsitePanelMember::control($registry,$company,'store');
                    if(($input['storeVersion']??null)!==$store['version'])Http::fail(409,'Mağaza erişimi değişti. Listeyi yenileyin.');
                    if(in_array($action,['store','signout'],true)){
                        $enabled=$action==='signout'?(bool)$store['enabled']:($input['enabled']??null);
                        if(!is_bool($enabled))Http::fail(400,'Giriş durumunu seçin.');
                        $event=$action==='signout'?'Tüm web oturumları kapatıldı':($enabled?'Panel girişleri açıldı':'Panel girişleri durduruldu');
                        self::record($registry,$company,(int)$actor['id'],'store',$enabled,'manager',$shop['name'],$event);
                        return;
                    }
                    $this->member($registry,$company,(int)$actor['id'],$input,$action,$hash);
                };
                if($registry===$this->db)$save();else $registry->transaction($save);
            });
        }catch(\PDOException $e){
            if((string)$e->getCode()==='23000')Http::fail(409,'Kullanıcı adı zaten kullanılıyor.');
            throw $e;
        }
    }

    private function member(Database $registry,int $company,int $actor,array $input,string $action,?string $hash):void
    {
        $owner=$input['owner'];
        $new=$action==='add';
        $id=$new?bin2hex(random_bytes(16)):($input['id']??null);
        if(!is_string($id)||!preg_match('/^[a-f0-9]{32}$/D',$id))Http::fail(400,'Web kullanıcısı seçin.');
        $existing=$new?null:$registry->one('SELECT username,password_hash,active FROM website_panel_members WHERE company_id=? AND owner_id=? AND member_id=?',[$company,$owner,$id]);
        if(!$new&&!$existing)Http::fail(404,'Web kullanıcısı bulunamadı.');
        $policy=WebsitePanelMember::control($registry,$company,$id);
        if(!$new)self::checkVersion($input,$policy['version']);
        if($action==='revoke'){
            self::record($registry,$company,$actor,$id,(bool)$existing['active'],$policy['access_level'],$existing['username'],'Web oturumları kapatıldı');
            return;
        }
        $name=self::name($input['username']??null);
        $level=$input['level']??null;
        $enabled=$input['active']??null;
        if(!is_bool($enabled)||!is_string($level)||!isset(self::LEVELS[$level]))Http::fail(400,'Yetki ve erişim durumunu kontrol edin.');
        if(LoginIdentity::find($this->db,'username',$name)||LoginIdentity::find($this->db,'email',$name))Http::fail(409,'Kullanıcı adı zaten kullanılıyor.');
        if($existing&&$hash&&Security::verifyPassword($input['password'],$existing['password_hash']))Http::fail(400,'Farklı bir şifre belirleyin.');
        $params=[LoginIdentity::key($name),$name,$hash??$existing['password_hash'],(int)$enabled,$company,$owner,$id];
        if($new)$registry->run('INSERT INTO website_panel_members(identity_hash,username,password_hash,active,company_id,owner_id,member_id,created) VALUES(?,?,?,?,?,?,?,?)',[...$params,time()]);
        else $registry->run('UPDATE website_panel_members SET identity_hash=?,username=?,password_hash=?,active=? WHERE company_id=? AND owner_id=? AND member_id=?',$params);
        $event=$new?'Kullanıcı oluşturuldu':'Kullanıcı güncellendi';
        if(!$new&&$hash)$event.=' · Şifre yenilendi';
        if($existing&&$existing['username']!==$name)$event.=' · Önceki ad '.$existing['username'];
        self::record($registry,$company,$actor,$id,$enabled,$level,$name,$event.' · '.($enabled?self::LEVELS[$level]:'Pasif'));
    }

    private static function record(Database $registry,int $company,int $actor,string $id,bool $enabled,string $level,string $name,string $event):void
    {
        $registry->run('INSERT INTO website_panel_control(company_id,subject,version,enabled,access_level) VALUES(?,?,?,?,?)
            ON CONFLICT(company_id,subject) DO UPDATE SET version=excluded.version,enabled=excluded.enabled,access_level=excluded.access_level',
            [$company,$id,bin2hex(random_bytes(16)),(int)$enabled,$level]);
        $registry->run('INSERT INTO website_panel_events(company_id,actor_id,subject,action,created) VALUES(?,?,?,?,?)',[$company,$actor,$name,$event,time()]);
    }
}

<?php
declare(strict_types=1);
namespace Omnigo;

/** Each member has a private web identity. Only the assigned shop account supplies the scope. */
final class WebsitePanelMember
{
    public static function registry(Database $db,bool $init=false):?Database
    {
        if(!$db->mysql())return $db;
        $path=dirname(__DIR__).'/storage/website-panel-members.sqlite';
        if(!is_file($path)&&!$init)return null;
        if($init&&PHP_SAPI!=='cli')throw new \LogicException();
        if(is_link($path))throw new \RuntimeException();
        return new Database(['dsn'=>'sqlite:'.$path]);
    }

    public static function install(Database $db):void
    {
        $db=self::registry($db,true);
        $db->run('CREATE TABLE IF NOT EXISTS website_panel_members (
            member_id CHAR(32) PRIMARY KEY, identity_hash CHAR(64) NOT NULL UNIQUE, username VARCHAR(100) NOT NULL,
            company_id INT NOT NULL, owner_id INT NOT NULL, password_hash VARCHAR(255) NOT NULL,
            active INT NOT NULL DEFAULT 1, created BIGINT NOT NULL
        )');
        $db->run('CREATE TABLE IF NOT EXISTS website_panel_owner (singleton INTEGER PRIMARY KEY CHECK(singleton=1), user_id INTEGER NOT NULL)');
        $db->run('CREATE TABLE IF NOT EXISTS website_panel_control (
            company_id INTEGER NOT NULL, subject TEXT NOT NULL, version TEXT NOT NULL, enabled INTEGER NOT NULL,
            access_level TEXT NOT NULL, PRIMARY KEY(company_id,subject))');
        $db->run('CREATE TABLE IF NOT EXISTS website_panel_events (
            id INTEGER PRIMARY KEY, company_id INTEGER NOT NULL, actor_id INTEGER NOT NULL,
            subject TEXT NOT NULL, action TEXT NOT NULL, created INTEGER NOT NULL)');
        $db->run('CREATE INDEX IF NOT EXISTS panel_events_store ON website_panel_events(company_id,id)');
    }

    public static function pinOwner(Database $db):void
    {
        if(PHP_SAPI!=='cli')throw new \LogicException();
        $actor=AdminLoginProfiles::applicationOwner($db)??throw new \DomainException();
        $registry=self::registry($db)??throw new \RuntimeException();
        $registry->transaction(static function()use($registry,$actor){
            $registry->run('INSERT OR IGNORE INTO website_panel_owner(singleton,user_id) VALUES(1,?)',[$actor['id']]);
            if((int)$registry->one('SELECT user_id FROM website_panel_owner WHERE singleton=1')['user_id']!==(int)$actor['id'])
                throw new \DomainException();
        });
    }

    public static function control(Database $registry,int $company,string $subject):array
    {
        return $registry->one('SELECT version,enabled,access_level FROM website_panel_control WHERE company_id=? AND subject=?',[$company,$subject])
            ??['version'=>'initial','enabled'=>1,'access_level'=>'manager'];
    }

    public static function storeKey(Database $db,int $company,string $hash):string
    {
        $registry=self::registry($db)??throw new \RuntimeException();
        $policy=self::control($registry,$company,'store');
        if(!(int)$policy['enabled'])Http::fail(401,'Web paneli erişimi durduruldu.');
        return $policy['version']==='initial'?$hash:hash_hmac('sha256','web-store:'.$company.':'.$policy['version'],$hash);
    }

    public static function enforce(string $level,string $operation,string $method,mixed $desk):void
    {
        if($level==='manager')return;
        if(in_array($level,['viewer','orders','editor'],true)&&$method==='GET'
            &&in_array($operation,['manage','manage/orders','manage/media'],true))return;
        if($level==='orders'&&(($operation==='manage/orders'&&$method==='PATCH')
            ||($operation==='manage'&&$method==='POST'&&in_array($desk,['previewOrder','orderEntry'],true))))return;
        if($level==='editor'&&(($operation==='manage'&&$method==='PUT'&&$desk===null)
            ||($operation==='manage/media'&&$method==='POST')))return;
        Http::fail(403,'Bu işlem için web hesabınızın yetkisi yetersiz.');
    }

    public static function provision(Database $db,int $company,int $owner,string $name,string $hash):void
    {
        $name=LoginIdentity::validate($name);
        if(strlen($name)>100||password_get_info($hash)['algoName']!=='bcrypt')throw new \InvalidArgumentException();
        $db->transaction(static function()use($db,$company,$owner,$name,$hash):void{
            $user=$db->one('SELECT * FROM users WHERE id=? AND company_id=?'.$db->lock(),[$owner,$company]);
            if(!$user||!WebsiteAccountScope::matches($db,$user)||!WebsiteAccess::available($db,$company,true)
                ||LoginIdentity::find($db,'auto',$name))throw new \DomainException();
            $registry=self::registry($db)??throw new \LogicException();
            $registry->run('INSERT INTO website_panel_members(member_id,identity_hash,username,company_id,owner_id,password_hash,created)
                VALUES (?,?,?,?,?,?,?)',[bin2hex(random_bytes(16)),LoginIdentity::key($name),$name,$company,$owner,$hash,time()]);
        });
    }

    private static function lookup(Database $db,string $field,string $value):?array
    {
        $registry=self::registry($db);
        if(!$registry)return null;
        return $registry->one("SELECT m.*,p.version AS access_version,COALESCE(p.access_level,'manager') AS access_level
            FROM website_panel_members m LEFT JOIN website_panel_control p ON p.company_id=m.company_id AND p.subject=m.member_id
            WHERE m.$field=? AND m.active=1 AND COALESCE(p.enabled,1)=1",[$value]);
    }

    public static function byName(Database $db,string $name):?array
    {
        return self::lookup($db,'identity_hash',LoginIdentity::key($name));
    }

    public static function byId(Database $db,string $id):?array
    {
        return self::lookup($db,'member_id',$id);
    }

    public static function sessionKey(array $user,string $ownerHash,array $member):string
    {
        if((int)$member['owner_id']!==(int)$user['id']||(int)$member['company_id']!==(int)$user['company_id'])
            Http::fail(401,'Site hesabı doğrulanamadı.');
        return hash_hmac('sha256','web-member:'.$member['member_id'].':'.$member['password_hash'].($member['access_version']??''),$ownerHash);
    }
}

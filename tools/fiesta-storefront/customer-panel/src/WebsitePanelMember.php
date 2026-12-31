<?php
declare(strict_types=1);
namespace Omnigo;

/** Each member has a private web identity. Only the assigned shop account supplies the scope. */
final class WebsitePanelMember
{
    private static function registry(Database $db,bool $init=false):?Database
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

    public static function byName(Database $db,string $name):?array
    {
        return self::registry($db)?->one('SELECT * FROM website_panel_members WHERE identity_hash=? AND active=1',[LoginIdentity::key($name)]);
    }

    public static function byId(Database $db,string $id):?array
    {
        return self::registry($db)?->one('SELECT * FROM website_panel_members WHERE member_id=? AND active=1',[$id]);
    }

    public static function sessionKey(array $user,string $ownerHash,array $member):string
    {
        if((int)$member['owner_id']!==(int)$user['id']||(int)$member['company_id']!==(int)$user['company_id'])
            Http::fail(401,'Site hesabı doğrulanamadı.');
        return hash_hmac('sha256','web-member:'.$member['member_id'].':'.$member['password_hash'],$ownerHash);
    }
}

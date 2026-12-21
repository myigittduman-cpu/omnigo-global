<?php
declare(strict_types=1);
namespace Omnigo;

/** Temporary credentials are admin-only, hash-only and unusable for customer data until changed. */
final class CustomerInitialPassword
{
    private const KEY='customer-initial-password';
    public static function suggestion(Database $db,int $company): array
    {
        return StoreAccountCredentials::suggestion($db,$company);
    }
    public static function validate(mixed $password): string
    {
        return StoreAccountCredentials::validate($password);
    }
    public static function account(array $data): array
    {
        return [...Validation::account($data,true),'temporaryPassword'=>true,'passwordSequence'=>$data['passwordSequence']??null];
    }
    public static function mark(Database $db,int $id,string $hash): void
    {
        $key=hash('sha256',self::KEY);$db->run('DELETE FROM user_preferences WHERE user_id=? AND profile_key=?',[$id,$key]);
        $db->run('INSERT INTO user_preferences(user_id,profile_key,payload,version,updated) VALUES(?,?,?,1,?)',[$id,$key,json_encode(['credentialTag'=>hash('sha256',$hash)],JSON_THROW_ON_ERROR),time()]);
    }
    public static function required(Database $db,array $user): bool
    {
        if(($user['role']??'')!=='client')return false;
        $row=$db->one('SELECT payload FROM user_preferences WHERE user_id=? AND profile_key=?',[$user['id'],hash('sha256',self::KEY)]);
        return $row&&hash_equals(json_decode($row['payload'],true,8,JSON_THROW_ON_ERROR)['credentialTag']??'',hash('sha256',$user['password']));
    }
    public static function set(Database $db,array $actor,int $company,int $id,array $data): void
    {
        Security::admin($actor);$password=self::validate($data['password']??null);$hash=Security::hashPassword($password);
        TransactionRetry::run($db,function()use($db,$actor,$company,$id,$hash,$password){
            $management=new CustomerManagement($db);$current=$db->one('SELECT password FROM users WHERE id=?'.$db->lock(),[$id]);$management->customer($company,$id);
            if ($current && Security::verifyPassword($password,$current['password'])) Http::fail(400,'Yeni şifreniz mevcut şifrenizden farklı olmalı.');
            $db->run('UPDATE users SET password=? WHERE id=?',[$hash,$id]);self::mark($db,$id,$hash);
            PasswordAge::record($db,$id,$hash);$management->revoke($id);
            $db->run('UPDATE notification_devices SET enabled=0 WHERE user_id=?',[$id]);
            $management->audit($actor,$company,'Müşteri için geçici şifre belirlendi',$id);
        });
    }
    public static function complete(Database $db,array $user,array $data,array $config=[]): void
    {
        $account=Validation::account(['email'=>$user['email'],'name'=>$user['name'],'password'=>$data['password']??null]);
        if(!is_string($data['currentPassword']??null)||!Security::verifyPassword($data['currentPassword'],$user['password']))Http::fail(401,'Mevcut şifrenizi kontrol edin.');
        if(Security::verifyPassword($account['password'],$user['password']))Http::fail(400,'Mevcut şifrenizden farklı bir şifre seçin.');
        $hash=Security::hashPassword($account['password']);
        TransactionRetry::run($db,function()use($db,$user,$hash,$config){
            $current=$db->one('SELECT * FROM users WHERE id=?'.$db->lock(),[$user['id']]);
            if(!$current||!hash_equals($current['password'],$user['password']))Http::fail(409,'Şifre bilgisi değişti. Yeniden giriş yapın.');
            if (!self::required($db,$current)) {
                $mfa=new AdminMfaStore($db,$config);
                if (!$mfa->mandatory() || !PasswordAge::due($db,$config,$current)
                    || !$db->one('SELECT token FROM sessions WHERE token=? AND user_id=? AND expires>?',[$user['token']??'',$current['id'],time()]))
                    Http::fail(409,'Şifre yenileme isteği geçersiz. Yeniden giriş yapın.');
                $mfa->assertSession($user);
            }
            $db->run('UPDATE users SET password=? WHERE id=?',[$hash,$user['id']]);
            PasswordAge::record($db,(int)$user['id'],$hash);
            $db->run('DELETE FROM user_preferences WHERE user_id=? AND profile_key=?',[$user['id'],hash('sha256',self::KEY)]);
            (new CustomerManagement($db))->revoke((int)$user['id']);
        });
    }
}

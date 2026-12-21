<?php
declare(strict_types=1);

use Omnigo\{AccountDirectorySchema,AccountSettingsSchema,AdminMfaSchema,ApplicationAdditiveSchema,Database,DeliveryCipher,MailQueue,PasswordAge,Security,StorageKey};

require dirname(__DIR__).'/bootstrap.php';

function expectContinuity(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException($message);
}

function verifyLoginWithoutStorage(string $role, bool $mandatory): void
{
    $db = new Database(['dsn'=>'sqlite::memory:']);
    $schema = file_get_contents(__DIR__.'/schema.sqlite.sql');
    if ($schema === false) throw new RuntimeException('Fixture schema unavailable');
    $db->pdo->exec($schema);
    AdminMfaSchema::install($db);
    AccountSettingsSchema::install($db);
    ApplicationAdditiveSchema::ensure($db);
    AccountDirectorySchema::ensure($db);
    $db->run("INSERT INTO companies VALUES(1,'Fixture')");
    $email = $role.'@example.test';
    $password = bin2hex(random_bytes(12)).'!';
    $hash = Security::hashPassword($password);
    $db->run("INSERT INTO users VALUES(1,?,'Test',?,?,?)",[$email,$hash,$role,$role==='client'?1:null]);
    PasswordAge::record($db,1,$hash);
    $config = [
        'origin'=>"https://$role.example.test", 'portal_role'=>$role, 'admin_mfa'=>true,
        'require_portal_mfa'=>$mandatory, 'require_password_expiry'=>true,
        'mail'=>['enabled'=>true,'from'=>'no-reply@example.test','transport'=>'mail','key'=>base64_encode(random_bytes(32))]
    ];
    $security = new Security($db,$config);
    $result = $security->login(['email'=>$email,'password'=>$password]);
    if ($mandatory) {
        expectContinuity(!empty($result['mfaRequired']) && !$db->one('SELECT token FROM sessions'),'MFA must precede session creation');
        $code = null;
        (new MailQueue($db,$config))->runOne(static function($to,$subject,$body) use ($email,&$code): bool {
            expectContinuity($to===$email && preg_match('/\b([0-9]{6})\b/',$body,$m)===1,'Missing synthetic verification message');
            $code = $m[1];
            return true;
        });
        $result = $security->confirmMfa(['challenge'=>$result['challenge'],'code'=>$code]);
        expectContinuity(!empty($result['mfaEnabled']) && (bool)$db->one('SELECT token FROM admin_mfa_sessions WHERE user_id=1'),'Missing verified session');
    }
    expectContinuity($result['user']['role']===$role && !$result['user']['mustChangePassword'],'Incorrect portal login state');
    expectContinuity((bool)$db->one('SELECT token FROM sessions WHERE user_id=1 AND csrf=? AND expires>?',[$result['csrf'],time()]),'Missing portal session');
}

$path = tempnam(sys_get_temp_dir(),'og-login-');
if ($path === false) throw new RuntimeException('Temporary file creation failed');
$before = getenv('OMNIGO_STORAGE_KEY_SHA256',true);
try {
    $key = random_bytes(32);
    expectContinuity(file_put_contents($path,$key)===32,'Temporary key creation failed');
    putenv('OMNIGO_STORAGE_KEY_SHA256='.hash('sha256',$key));
    expectContinuity(StorageKey::read($path)===$key,'Synthetic key unavailable before outage');
    putenv('OMNIGO_STORAGE_KEY_SHA256='.hash('sha256',random_bytes(32)));
    $blocked = false;
    try {
        (new DeliveryCipher($path))->seal(1,'fixture',['synthetic'=>true]);
    } catch (RuntimeException) {
        $blocked = true;
    }
    expectContinuity($blocked,'Encrypted storage must reject the mismatched key');
    foreach (['admin','client'] as $role) {
        foreach ([false,true] as $mandatory) verifyLoginWithoutStorage($role,$mandatory);
    }
    echo "Storage key outage: both roles passed with optional and mandatory MFA.\n";
} finally {
    putenv($before===false?'OMNIGO_STORAGE_KEY_SHA256':'OMNIGO_STORAGE_KEY_SHA256='.$before);
    unlink($path);
}

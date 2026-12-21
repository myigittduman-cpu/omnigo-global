<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
use Omnigo\MailTransport;
function check(bool $condition,string $message):void{if(!$condition)throw new RuntimeException($message);}
function option(array $settings,string $name):mixed{return (new ReflectionMethod(MailTransport::class,$name))->invoke(new MailTransport($settings));}
$dir=sys_get_temp_dir().'/omnigo-mail-'.bin2hex(random_bytes(8));
if(!mkdir($dir,0700)) throw new RuntimeException();
try {
    $path=$dir.'/config.php';
    $mailPath=$dir.'/mail.config.php';
    check(file_put_contents($path,'<?php return ["mail"=>["enabled"=>false],"keep"=>true];')!==false,'Config fixture');
    check(\Omnigo\PortalConfiguration::load($path)['mail']['enabled']===false,'Inline config');
    check(file_put_contents($mailPath,'<?php return ["enabled"=>true];')!==false,'Mail fixture');
    check(\Omnigo\PortalConfiguration::load($path)===['mail'=>['enabled'=>true],'keep'=>true],'Adjacent mail override');
    check(file_put_contents($mailPath,'<?php throw new RuntimeException("private");')!==false,'Invalid fixture');
    try {
        \Omnigo\PortalConfiguration::load($path);
        throw new RuntimeException('Invalid config accepted');
    } catch (RuntimeException $e) {
        check($e->getMessage()==='Portal configuration unavailable.','Configuration failure must be redacted');
    }
} finally {
    foreach([$path,$mailPath] as $file) if(is_file($file)) unlink($file);
    rmdir($dir);
}
$before=getenv('OMNIGO_SMTP_HOST');
try{
 putenv('OMNIGO_SMTP_HOST');
 check(option(['from'=>'example@example.invalid'],'smtpHost')==='srvc78.trwww.com','Eski kurulumun SMTP sunucusu ayar değişikliği gerektirmeden korunmalı.');
 putenv('OMNIGO_SMTP_HOST=smtp.environment.invalid');
 check(option([],'smtpHost')==='smtp.environment.invalid','Yeni kurulum ortam ayarını kullanmalı.');
 check(option(['host'=>'smtp.explicit.invalid'],'smtpHost')==='smtp.explicit.invalid','Açık sunucu ayarı öncelikli olmalı.');
 check(option(['from'=>'legacy@example.invalid'],'smtpUser')==='legacy@example.invalid','Eski oturum adı korunmalı.');
 check(option(['username'=>'new@example.invalid','from'=>'legacy@example.invalid'],'smtpUser')==='new@example.invalid','Açık kullanıcı adı uygulanmalı.');
 check(option([],'smtpPort')===465&&option(['port'=>587],'smtpPort')===587,'Eski ve yeni bağlantı portları korunmalı.');
 check(option([],'smtpSecure')==='smtps'&&option(['secure'=>'tls'],'smtpSecure')==='tls','Şifreli bağlantı türü korunmalı.');
 check((new MailTransport(['transport'=>'mail']))->ready(),'Mevcut yerel e-posta taşıması kullanılabilir kalmalı.');
}finally{$before===false?putenv('OMNIGO_SMTP_HOST'):putenv('OMNIGO_SMTP_HOST='.$before);}
$variable='OMNIGO_SMTP_PASSWORD';
$prior=getenv($variable,true);
try {
 $settings=['transport'=>'smtp','host'=>'smtp.example.invalid','from'=>'sender@example.invalid'];
 $transport=new MailTransport($settings);
 $_SERVER[$variable]='request';
 putenv($variable.'=REPLACE_TEST');
 check(!$transport->ready(),'Örnek parola kabul edilmemeli.');
 putenv($variable.'='.bin2hex(random_bytes(20)));
 check($transport->ready() && class_exists(\PHPMailer\PHPMailer\SMTP::class,false),'Composer posta bağımlılığı doğrulanmalı.');
 check(!(new MailTransport([...$settings,'host'=>'SMTP.EXAMPLE.COM']))->ready(),'Örnek sunucu kabul edilmemeli.');
 check(!(new MailTransport([...$settings,'from'=>'invalid']))->ready(),'Geçersiz gönderici reddedilmeli.');
 check(!(new MailTransport([...$settings,'username'=>' ']))->ready(),'Boş kullanıcı reddedilmeli.');
 putenv($variable.'=   ');
 check(!$transport->ready(),'Boş parola kabul edilmemeli.');
} finally {
 unset($_SERVER[$variable]);
 putenv($prior===false?$variable:$variable.'='.$prior);
}
echo "E-posta: eski kurulum uyumu, açık ayar önceliği, ortam seçimi ve şifreli bağlantı kontrolü geçti.\n";

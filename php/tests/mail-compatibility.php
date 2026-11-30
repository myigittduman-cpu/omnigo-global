<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
use Omnigo\MailTransport;
function check(bool $condition,string $message):void{if(!$condition)throw new RuntimeException($message);}
function option(array $settings,string $name):mixed{return (new ReflectionMethod(MailTransport::class,$name))->invoke(new MailTransport($settings));}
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
echo "E-posta: eski kurulum uyumu, açık ayar önceliği, ortam seçimi ve şifreli bağlantı kontrolü geçti.\n";

<?php
declare(strict_types=1);
namespace Omnigo;

final class MailTransport
{
    public function __construct(private array $config) {}

    private function password(): string
    {
        $password=getenv('OMNIGO_SMTP_PASSWORD',true);
        if ($password!==false) return $password;
        $file=dirname(__DIR__).'/mail-password.txt';
        try {
            if (!is_file($file) || !is_readable($file)) return '';
            $bytes=@file_get_contents($file);
            return is_string($bytes) ? rtrim($bytes,"\r\n") : '';
        } catch (\Throwable) {
            return '';
        }
    }

    private function loadMailer(): bool
    {
        try {
            $vendor=dirname(__DIR__).'/vendor/';
            if (is_file($vendor.'push/autoload.php')) require_once $vendor.'push/autoload.php';
            foreach (['Exception','PHPMailer','SMTP'] as $name) {
                $class='PHPMailer\\PHPMailer\\'.$name;
                if (class_exists($class)) continue;
                $legacy=$vendor.'phpmailer/'.$name.'.php';
                if (!is_readable($legacy)) return false;
                require_once $legacy;
                if (!class_exists($class,false)) return false;
            }
            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    private function smtpHost(): string
    {
        $host=(string)($this->config['host']??getenv('OMNIGO_SMTP_HOST',true)?:'srvc78.trwww.com');
        return trim($host);
    }

    private function smtpPort(): int
    {
        $raw=$this->config['port']??getenv('OMNIGO_SMTP_PORT',true)?:465;
        $port=(int)$raw;
        return $port>0&&$port<=65535 ? $port : 465;
    }

    private function smtpUser(): string
    {
        $user=(string)($this->config['username']??getenv('OMNIGO_SMTP_USER',true)?:($this->config['from']??''));
        return trim($user);
    }

    private function smtpSecure(): string
    {
        $secure=strtolower((string)($this->config['secure']??getenv('OMNIGO_SMTP_SECURE',true)?:'smtps'));
        if ($secure==='ssl') return 'smtps';
        return in_array($secure,['smtps','tls'],true) ? $secure : 'smtps';
    }

    public function ready(): bool
    {
        if (($this->config['transport']??'mail')!=='smtp') return true;
        $password=$this->password();
        $host=$this->smtpHost();
        return $host!=='' && !in_array(strtolower($host),['smtp.example.com','mail.example.com'],true)
            && $this->smtpUser()!=='' && filter_var($this->config['from']??'', FILTER_VALIDATE_EMAIL)!==false
            && trim($password)!=='' && !str_starts_with($password,'REPLACE_')
            && !preg_match('/[\r\n\x00]/',$password) && extension_loaded('openssl') && $this->loadMailer();
    }

    public function send(string $to,string $subject,string $body): bool
    {
        if (($this->config['transport']??'mail')!=='smtp') return mail($to,'=?UTF-8?B?'.base64_encode($subject).'?=',$body,['From'=>'Omnigo Global <'.$this->config['from'].'>','MIME-Version'=>'1.0','Content-Type'=>'text/plain; charset=UTF-8']);
        if (!$this->ready()) throw new \RuntimeException('SMTP ayarları hazır değil. Sunucu ve şifreyi ortam değişkeni veya yapılandırma ile tanımlayın.');
        $mailer=new \PHPMailer\PHPMailer\PHPMailer(true);
        $mailer->isSMTP();
        $mailer->Host=$this->smtpHost();
        $mailer->Port=$this->smtpPort();
        $mailer->SMTPSecure=$this->smtpSecure()==='tls'
            ? \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS
            : \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_SMTPS;
        $mailer->SMTPAuth=true;
        $mailer->Username=$this->smtpUser();
        $mailer->Password=$this->password();
        $mailer->Timeout=20; $mailer->Timelimit=30; $mailer->SMTPDebug=0;
        $mailer->CharSet='UTF-8'; $mailer->setFrom($this->config['from'],'Omnigo Global');
        $mailer->addAddress($to); $mailer->Subject=$subject; $mailer->Body=$body;
        return $mailer->send();
    }
}

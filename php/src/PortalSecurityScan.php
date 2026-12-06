<?php
declare(strict_types=1);
namespace Omnigo;

final class PortalSecurityScan
{
    private const PORTALS = [
        'admin' => ['OG Yönetici Portalı', 'https://yonetim.omnigoglobal.com'],
        'client' => ['OG İş Ortağım', 'https://portal.omnigoglobal.com'],
    ];

    public function __construct(private Database $db, private array $config, private string $storage) {}

    public function available(): bool
    {
        return ($this->config['portal_role'] ?? null) === 'admin'
            && ($this->config['origin'] ?? null) === self::PORTALS['admin'][1];
    }

    public function latest(): ?array
    {
        $file = $this->storage.'/portal-security-scan.json';
        if (!is_file($file)) return null;
        $data = json_decode((string)@file_get_contents($file, false, null, 0, 32768), true);
        return is_array($data) && isset($data['checkedAt'], $data['checks']) ? $data : null;
    }

    public function run(): array
    {
        if (!$this->available()) Http::fail(403,'Güvenlik taraması bu portalda kullanılamaz.');
        $lock = @fopen($this->storage.'/portal-security-scan.lock','c');
        if (!$lock) Http::fail(503,'Tarama kaydı açılamadı.');
        $temporary = null;
        try {
            if (!flock($lock, LOCK_EX | LOCK_NB)) Http::fail(409,'Güvenlik taraması sürüyor. Biraz sonra tekrar bakın.');
            $latest = $this->latest();
            if ($latest && (strtotime((string)$latest['checkedAt']) ?: 0) > time()-30) return $latest;
            $checks = [];
            foreach (self::PORTALS as [$label, $origin]) {
                $checks[] = $this->transport($label, $origin);
            }
            $checks[] = $this->mfa();
            $checks[] = $this->portalSeparation();
            $report = ['checkedAt'=>gmdate('c'),'checks'=>$checks];
            $file = $this->storage.'/portal-security-scan.json';
            $temporary = $file.'.'.bin2hex(random_bytes(6)).'.tmp';
            if (file_put_contents($temporary,json_encode($report,JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),LOCK_EX) === false
                || !chmod($temporary,0600) || !rename($temporary,$file)) {
                Http::fail(503,'Tarama sonucu kaydedilemedi.');
            }
            return $report;
        } finally {
            if ($temporary && is_file($temporary)) unlink($temporary);
            fclose($lock);
        }
    }

    private function transport(string $portal, string $origin): array
    {
        $context = stream_context_create([
            'http'=>['method'=>'HEAD','timeout'=>3,'follow_location'=>0],
            'ssl'=>['verify_peer'=>true,'verify_peer_name'=>true],
        ]);
        $headers = @get_headers($origin.'/',true,$context);
        if (!is_array($headers) || !preg_match('~^HTTP/\S+ 200\b~',(string)($headers[0] ?? ''))) {
            return $this->check($portal.' · HTTPS','warning','HTTPS yanıtı doğrulanamadı.');
        }
        $headers = array_change_key_case($headers,CASE_LOWER);
        $hsts = $headers['strict-transport-security'] ?? '';
        $missing = [];
        if (!is_string($hsts) || !preg_match('/^\s*max-age=(\d+)\s*(?:;|$)/i',$hsts,$match) || (int)$match[1]<31536000) $missing[] = 'HSTS';
        if (empty($headers['content-security-policy'])) $missing[] = 'İçerik Güvenlik Politikası';
        if (($headers['x-content-type-options'] ?? '') !== 'nosniff') $missing[] = 'İçerik türü koruması';
        return $this->check($portal.' · HTTPS',$missing?'warning':'healthy',$missing
            ?'İncelenecek başlıklar: '.implode(', ',$missing).'.'
            :'HTTPS, HSTS, içerik güvenlik politikası ve içerik türü başlıkları doğrulandı.');
    }

    private function mfa(): array
    {
        $label = 'Yönetici MFA kapsamı';
        if (!(new AdminMfaStore($this->db,$this->config))->available()) {
            return $this->check($label,'error','Yönetici MFA özelliği aktif görünmüyor.');
        }
        try {
            $row = $this->db->one("SELECT COUNT(*) AS total, COUNT(m.user_id) AS enabled
                FROM users u LEFT JOIN admin_mfa_accounts m ON m.user_id=u.id AND m.enabled=1
                LEFT JOIN account_controls c ON c.user_id=u.id
                WHERE u.role='admin' AND COALESCE(c.active,1)=1");
        } catch (\PDOException) {
            return $this->check($label,'warning','Yönetici MFA kayıtları doğrulanamadı.');
        }
        $total = (int)$row['total'];
        $enabled = (int)$row['enabled'];
        return $this->check($label,$total>0 && $total===$enabled?'healthy':'warning',
            $total.' aktif yönetici hesabının '.$enabled.' tanesinde e-posta ile iki aşamalı doğrulama kayıtlı.');
    }

    private function portalSeparation(): array
    {
        $portals = $this->config['portals'] ?? [];
        $separate = ($portals['admin'] ?? null) === self::PORTALS['admin'][1]
            && ($portals['client'] ?? null) === self::PORTALS['client'][1]
            && PortalAccess::cookieName(['portal_role'=>'admin']) !== PortalAccess::cookieName(['portal_role'=>'client']);
        return $this->check('Portal oturum yapılandırması',$separate?'healthy':'warning',$separate
            ?'Yönetici ve müşteri portalı ayrı adres ve oturum çerezi kullanıyor.'
            :'Yönetici ve müşteri portalının ayrı oturum yapılandırması doğrulanamadı.');
    }

    private function check(string $label, string $state, string $message): array
    {
        return ['label'=>$label,'state'=>$state,'message'=>$message];
    }
}

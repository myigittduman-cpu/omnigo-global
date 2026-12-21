<?php
declare(strict_types=1);
namespace Omnigo;

use Aws\Kms\KmsClient;

/** The encrypted data key is bound to one KMS key and one portal purpose. */
final class AwsStorageKey
{
    private const CONTEXT = ['application'=>'omnigo-portal','purpose'=>'storage-root-v1'];
    private const MAX_BLOB = 6144;

    public function __construct(private readonly KmsClient $kms, private readonly string $arn)
    {
        if ($kms->getRegion() !== self::region($arn)) throw new \RuntimeException('KMS bölgesi uyuşmuyor.');
    }

    private static function region(string $arn): string
    {
        if (!preg_match('/^arn:aws:kms:([a-z]{2}-[a-z]+-\d+):\d{12}:key\/(?:[a-f0-9]{8}-(?:[a-f0-9]{4}-){3}[a-f0-9]{12}|mrk-[a-f0-9]{32})$/D',$arn,$m))
            throw new \RuntimeException('KMS anahtar tanımı geçersiz.');
        return $m[1];
    }

    public static function configured(): self
    {
        $arn = (string)getenv('OMNIGO_KMS_KEY_ARN',true);
        $region = self::region($arn);
        require_once dirname(__DIR__).'/vendor/push/autoload.php';
        return new self(new KmsClient([
            'region'=>$region, 'version'=>'2014-11-01',
            'endpoint'=>'https://kms.'.$region.'.amazonaws.com',
            'http'=>['connect_timeout'=>2,'timeout'=>4,'allow_redirects'=>false,'verify'=>true],
            'retries'=>0, 'debug'=>false
        ]),$arn);
    }

    private function unwrap(string $blob, string $pin): string
    {
        if ($blob==='' || strlen($blob)>self::MAX_BLOB || !preg_match('/^[0-9a-f]{64}$/D',$pin))
            throw new \RuntimeException('KMS yapılandırması geçersiz.');
        $result=$this->kms->decrypt([
            'KeyId'=>$this->arn, 'CiphertextBlob'=>$blob, 'EncryptionContext'=>self::CONTEXT,
            'EncryptionAlgorithm'=>'SYMMETRIC_DEFAULT'
        ]);
        $key=$result['Plaintext']??null;
        if (($result['KeyId']??null)!==$this->arn || !is_string($key) || strlen($key)!==32
            || !hash_equals($pin,hash('sha256',$key))) throw new \RuntimeException('KMS doğrulanamadı.');
        return $key;
    }

    public function read(string $file, string $pin): string
    {
        try {
            $blob=is_file($file) && !is_link($file) ? @file_get_contents($file,false,null,0,self::MAX_BLOB+1) : false;
            if (!is_string($blob)) throw new \RuntimeException();
            return $this->unwrap($blob,$pin);
        } catch (\Throwable) {
            throw new \RuntimeException('Depolama anahtarı KMS üzerinden doğrulanamadı.');
        }
    }

    /** Preparation never modifies the original file or enables the provider. */
    public function prepare(string $path, string $pin): void
    {
        if (PHP_SAPI!=='cli' || StorageKey::remote() || !preg_match('/^[0-9a-f]{64}$/D',$pin))
            throw new \RuntimeException('KMS hazırlık koşulları sağlanmadı.');
        $file=$path.'.kms';
        if (file_exists($file) || is_link($file)) throw new \RuntimeException('KMS dosyası zaten var.');
        try {
            $key=StorageKey::read($path);
            if (!hash_equals($pin,hash('sha256',$key))) throw new \RuntimeException();
            $result=$this->kms->encrypt([
                'KeyId'=>$this->arn,'Plaintext'=>$key,'EncryptionContext'=>self::CONTEXT,
                'EncryptionAlgorithm'=>'SYMMETRIC_DEFAULT'
            ]);
            $blob=$result['CiphertextBlob']??null;
            if (($result['KeyId']??null)!==$this->arn || !is_string($blob)
                || !hash_equals($key,$this->unwrap($blob,$pin))) throw new \RuntimeException();
            $stream=@fopen($file,'xb');
            if (!$stream) throw new \RuntimeException();
            try {
                if (fwrite($stream,$blob)!==strlen($blob) || !fflush($stream) || !fsync($stream))
                    throw new \RuntimeException();
            } finally {
                fclose($stream);
            }
            if (!hash_equals($key,$this->read($file,$pin))) throw new \RuntimeException();
        } catch (\Throwable) {
            throw new \RuntimeException('KMS hazırlığı doğrulanamadı. Mevcut anahtar korundu.');
        }
    }
}

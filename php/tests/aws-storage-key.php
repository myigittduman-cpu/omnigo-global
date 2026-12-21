<?php
declare(strict_types=1);
use Aws\{Kms\KmsClient,MockHandler,Result};
use Omnigo\{AwsStorageKey,StorageKey,DeliveryCipher};
require dirname(__DIR__).'/bootstrap.php';
require dirname(__DIR__).'/vendor/push/autoload.php';

function expectKms(bool $ok): void { if (!$ok) throw new LogicException('KMS assertion failed'); }
function rejectKms(callable $action): void {
    try { $action(); } catch(RuntimeException) { return; }
    throw new LogicException('KMS operation should have failed');
}
$stack=json_decode(file_get_contents(dirname(__DIR__,2).'/tools/operations/omnigo-storage-kms.json'),true,32,JSON_THROW_ON_ERROR);
$resource=$stack['Resources']['StorageKey'];
expectKms($resource['DeletionPolicy']==='Retain' && $resource['UpdateReplacePolicy']==='Retain');
$policies=array_column($resource['Properties']['KeyPolicy']['Statement'],null,'Sid');
expectKms($policies['PortalRole']['Action']===['kms:Decrypt'] && $policies['MigrationRole']['Action']===['kms:Encrypt','kms:Decrypt']);
$dir=sys_get_temp_dir().'/omnigo-kms-'.bin2hex(random_bytes(10));
if (!mkdir($dir,0700)) throw new RuntimeException('Fixture directory unavailable');
$path=$dir.'/backup.key';
$arn='arn:aws:kms:eu-central-1:111122223333:key/12345678-1234-1234-1234-123456789abc';
$key=random_bytes(32);
$pin=hash('sha256',$key);
$blob=random_bytes(120);
$handler=new MockHandler();
$client=new KmsClient(['region'=>'eu-central-1','version'=>'2014-11-01','credentials'=>false,'handler'=>$handler,'retries'=>0]);
try {
    putenv('OMNIGO_STORAGE_PROVIDER');
    putenv('OMNIGO_STORAGE_KEY_SHA256='.$pin);
    putenv('OMNIGO_KMS_KEY_ARN='.$arn);
    expectKms(file_put_contents($path,$key)===32);
    $old=DeliveryCipher::withKey($key)->seal(1,'old',['fixture'=>true]);
    $provider=new AwsStorageKey($client,$arn);
    $handler->append(new Result(['KeyId'=>$arn,'CiphertextBlob'=>$blob]));
    $decoded=new Result(['KeyId'=>$arn,'Plaintext'=>$key]);
    $handler->append($decoded,$decoded,$decoded);
    $provider->prepare($path,$pin);
    expectKms(file_get_contents($path)===$key && file_get_contents($path.'.kms')===$blob);
    $cmd=$handler->getLastCommand();
    expectKms($cmd->getName()==='Decrypt' && $cmd['KeyId']===$arn && $cmd['EncryptionContext']['purpose']==='storage-root-v1');
    foreach (['PortalRole','MigrationRole'] as $role) {
        foreach ($cmd['EncryptionContext'] as $field=>$value) {
            expectKms($policies[$role]['Condition']['StringEquals']['kms:EncryptionContext:'.$field]===$value);
        }
    }
    $verified=$provider->read($path.'.kms',$pin);
    expectKms(DeliveryCipher::withKey($verified)->open(1,'old',$old)===['fixture'=>true]);
    rejectKms(fn()=>$provider->prepare($path,$pin));
    $handler->append(new Result(['KeyId'=>$arn,'Plaintext'=>random_bytes(32)]));
    rejectKms(fn()=>$provider->read($path.'.kms',$pin));
    $handler->append(new Result(['KeyId'=>$arn.'0','Plaintext'=>$key]));
    rejectKms(fn()=>$provider->read($path.'.kms',$pin));
    putenv('OMNIGO_STORAGE_PROVIDER=aws-kms');
    putenv('OMNIGO_KMS_KEY_ARN=invalid');
    expectKms(StorageKey::available($path));
    rejectKms(fn()=>StorageKey::read($path));
    expectKms(file_get_contents($path)===$key);
    echo "AWS KMS simulated rewrap and historical read passed.\n";
} finally {
    foreach ([$path.'.kms',$path] as $file) if (is_file($file)) unlink($file);
    rmdir($dir);
}

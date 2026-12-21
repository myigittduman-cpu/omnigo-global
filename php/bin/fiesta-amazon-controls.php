<?php
declare(strict_types=1);

use Omnigo\{AmazonOrderDelivery,Database,DirectMarketplaceStore,DirectMarketplaceSyncAdapter,PortalConfiguration,UpcomingPayoutStore};

if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once dirname(__DIR__).'/bootstrap.php';

final class FiestaAmazonControls
{
    public static function inspect(string $root):array
    {
        $config=PortalConfiguration::load($root.'/config.php');
        $dsn=$config['database']['dsn']??'';
        if(!str_starts_with($dsn,'mysql:'))throw new RuntimeException();
        $db=new Database($config['database']);
        $db->pdo->exec('SET TRANSACTION READ ONLY');
        $db->pdo->beginTransaction();
        try{
            $id=(new UpcomingPayoutStore($db))->fiesta();
            if(!$id||!AmazonOrderDelivery::enabled($db,$id))throw new RuntimeException();
            $version=(new DirectMarketplaceStore($db))->version($id,'amazontr');
            $row=$db->one('SELECT preference_value FROM application_preferences WHERE preference_key=?',
                [DirectMarketplaceSyncAdapter::stateKey($id,'amazontr','orders')]);
            $state=json_decode($row['preference_value']??'{}',true,64,JSON_THROW_ON_ERROR);
            $status=$state['shippingReport']['status']??null;
            $private=file_get_contents($root.'/.htaccess');
            $public=file_get_contents($root.'/public/.htaccess');
            if($private===false||$public===false)throw new RuntimeException();
            return [
                'scope'=>'fiesta-amazon','checkedAt'=>gmdate('c'),
                'localDbConnection'=>(bool)preg_match('/(?:^mysql:|;)host=(?:localhost|127\.0\.0\.1|\[?::1\]?)(?:;|$)/i',$dsn),
                'privateDenyDirective'=>(bool)preg_match('/^\s*Require all denied\s*$/mi',$private),
                'hstsDirective'=>(bool)preg_match('/^\s*Header always set Strict-Transport-Security /mi',$public),
                'directoryIndexDisabled'=>(bool)preg_match('/^\s*Options -Indexes\s*$/mi',$public),
                'lastReportState'=>$version!==null&&($state['connectionVersion']??null)===$version
                    &&in_array($status,['requested','retry','permission_required','unavailable','matched','unmatched'],true)?$status:'unknown',
                'requiresIndependentEvidence'=>['network-boundary','device-management','incident-drill','remediation','release-controls']
            ];
        }finally{$db->pdo->rollBack();}
    }
}
if(realpath($_SERVER['SCRIPT_FILENAME']??'')!==__FILE__)return;
try{
    echo json_encode(FiestaAmazonControls::inspect(dirname(__DIR__)),JSON_THROW_ON_ERROR).PHP_EOL;
}catch(Throwable){
    fwrite(STDERR,"Fiesta Amazon yapılandırması doğrulanamadı.\n");
    exit(1);
}

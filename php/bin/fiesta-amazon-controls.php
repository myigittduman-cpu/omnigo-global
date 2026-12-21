<?php
declare(strict_types=1);

use Omnigo\{AmazonOrderDelivery,Database,DirectMarketplaceStore,DirectMarketplaceSyncAdapter,PortalConfiguration,UpcomingPayoutStore};

if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once dirname(__DIR__).'/bootstrap.php';

final class FiestaAmazonControls
{
    /** An order sync can complete without needing a shipping report. Never infer access from it. */
    public static function reportState(?int $version,?string $checkpoint):string
    {
        if($version===null)return 'connection_missing';
        if($checkpoint===null)return 'order_sync_missing';
        try{
            $state=json_decode($checkpoint,true,64,JSON_THROW_ON_ERROR);
        }catch(JsonException){
            return 'invalid_checkpoint';
        }
        if(!is_array($state)||!is_int($state['connectionVersion']??null))return 'invalid_checkpoint';
        if($state['connectionVersion']!==$version)return 'connection_version_mismatch';
        if(!array_key_exists('shippingReport',$state))return 'report_not_recorded';
        $status=$state['shippingReport']['status']??null;
        return in_array($status,['requested','retry','permission_required','unavailable','matched','unmatched'],true)
            ?$status:'invalid_report_status';
    }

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
            $pending=$db->one('SELECT COUNT(*) AS total FROM delivery_orders WHERE company_id=? AND provider=? AND active=1 AND city=? AND updated>=?',
                [$id,AmazonOrderDelivery::PROVIDER,'Diğer / Kontrol',gmdate('c',time()-30*86400)]);
            $private=file_get_contents($root.'/.htaccess');
            $public=file_get_contents($root.'/public/.htaccess');
            if($private===false||$public===false)throw new RuntimeException();
            return [
                'scope'=>'fiesta-amazon','checkedAt'=>gmdate('c'),
                'localDbConnection'=>(bool)preg_match('/(?:^mysql:|;)host=(?:localhost|127\.0\.0\.1|\[?::1\]?)(?:;|$)/i',$dsn),
                'privateDenyDirective'=>(bool)preg_match('/^\s*Require all denied\s*$/mi',$private),
                'hstsDirective'=>(bool)preg_match('/^\s*Header always set Strict-Transport-Security /mi',$public),
                'directoryIndexDisabled'=>(bool)preg_match('/^\s*Options -Indexes\s*$/mi',$public),
                'deliveryReviewCandidates'=>(int)$pending['total'],
                'lastReportState'=>self::reportState($version,$row['preference_value']??null),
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

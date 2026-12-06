<?php
declare(strict_types=1);
namespace Omnigo;

final class WebsiteDeploymentSettings
{
    private static ?array $settings=null;

    public static function value(string $environment,string $field):string
    {
        $environmentValue=getenv($environment);
        if($environmentValue!==false)return $environmentValue;
        if(self::$settings===null){
            $path=dirname(__DIR__).'/storage/website-management.json';
            $settings=is_file($path)?json_decode((string)file_get_contents($path),true,8):null;
            self::$settings=is_array($settings)?$settings:[];
        }
        $value=self::$settings[$field]??'';
        return is_string($value)?$value:'';
    }
}

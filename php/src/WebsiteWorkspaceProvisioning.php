<?php
declare(strict_types=1);
namespace Omnigo;

/** Reserve a private site for a store. Account assignment and publication are separate operations. */
final class WebsiteWorkspaceProvisioning
{
    public static function ensure(Database $db,int $company):?string
    {
        // A fresh installation can create its first company before the web migration.
        // Never run DDL here: on MySQL it would commit the enclosing transaction.
        if(!WebsiteSchema::ready($db)){
            if(!WebsitePortalAvailability::managementOpen()
                &&!IntegrationImportSchema::tableAvailable($db,'website_projects','project_key')
                &&!IntegrationImportSchema::tableAvailable($db,'website_media','asset_key'))return null;
            Http::fail(503,'Web alanı hazırlanamadı. Web altyapısını kontrol edin.');
        }
        $reserve=static function()use($db,$company):string{
            // Use the same company lock as WebsiteProjects::create and keep existing drafts intact.
            $store=PortalCompanies::find($db,$company,true)??Http::fail(404,'Mağaza bulunamadı.');
            $existing=$db->one('SELECT project_key FROM website_projects WHERE company_id=? ORDER BY created,project_key LIMIT 1',[$company]);
            if($existing)return $existing['project_key'];

            $site=WebsiteModel::blank();
            $site['brand']=mb_substr(trim($store['name']),0,100);
            $key=bin2hex(random_bytes(16));
            $now=gmdate('c');
            $db->run('INSERT INTO website_projects(project_key,company_id,payload,domain_token,created,updated) VALUES(?,?,?,?,?,?)',[
                $key,$company,json_encode($site,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),bin2hex(random_bytes(24)),$now,$now,
            ]);
            return $key;
        };
        return $db->pdo->inTransaction()?$reserve():TransactionRetry::run($db,$reserve);
    }
}

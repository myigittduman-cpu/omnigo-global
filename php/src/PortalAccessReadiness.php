<?php
declare(strict_types=1);
namespace Omnigo;

/** Aggregate only. A successful preflight cannot prove actual mail delivery. */
final class PortalAccessReadiness
{
    public static function inspect(Database $db, array $config, ?int $since=null): array
    {
        $now=time();
        $mfa=new AdminMfaStore($db,$config);
        $tables=[
            'admin_mfa_accounts'=>'enabled','admin_mfa_sessions'=>'expires',
            'admin_mfa_challenges'=>'token_hash','user_preferences'=>'profile_key',
            'mail_outbox'=>'payload','password_resets'=>'token_hash',
        ];
        $missing=[];
        foreach($tables as $table=>$column){
            if(!IntegrationImportSchema::tableAvailable($db,$table,$column)) $missing[]=$table;
        }
        $preferences=!in_array('user_preferences',$missing,true);
        $sessions=!in_array('admin_mfa_sessions',$missing,true);
        $params=[];
        $columns=$preferences?'p.updated,p.payload':'NULL AS updated,NULL AS payload';
        $join=$preferences?'LEFT JOIN user_preferences p ON p.user_id=u.id AND p.profile_key=?':'';
        if($preferences) $params[]=hash('sha256','portal-password-issued-at-v1');
        $verified=$sessions?'LEFT JOIN admin_mfa_sessions m ON m.token=s.token AND m.user_id=s.user_id AND m.expires>?':'';
        if($sessions) $params[]=$now;
        $where=$sessions?'AND m.token IS NULL':'';
        $params[]=$now;
        $loginColumns='';
        $loginJoin='';
        $logins=null;
        if($since!==null){
            if($since<=0 || $since>$now) throw new \InvalidArgumentException('Invalid login audit interval.');
            if(IntegrationImportSchema::tableAvailable($db,'account_audit','created')){
                $loginColumns=', l.success_count';
                $loginJoin='LEFT JOIN (SELECT target_id, COUNT(*) AS success_count FROM account_audit
                    WHERE action=? AND actor_id=target_id AND created BETWEEN ? AND ?
                    GROUP BY target_id) l ON l.target_id=u.id';
                array_push($params,AccountLoginActivity::ACTION,$since,$now);
                $totals=['events'=>0,'accounts'=>0];
                $logins=['since'=>$since,'until'=>$now,'admin'=>$totals,'client'=>$totals];
            }
        }
        $scope=PortalCompanies::related($db,'u.company_id');
        $rows=$db->run("SELECT u.id,u.role,u.company_id,u.email,u.password,$columns,cp.payload AS store_profile,
            COALESCE(t.unverified,0) AS unverified $loginColumns
            FROM users u LEFT JOIN account_controls c ON c.user_id=u.id
            LEFT JOIN account_profiles a ON a.user_id=u.id $join
            LEFT JOIN company_profiles cp ON cp.company_id=u.company_id
            LEFT JOIN (SELECT s.user_id, COUNT(*) AS unverified FROM sessions s $verified
                WHERE s.expires>? $where GROUP BY s.user_id) t ON t.user_id=u.id $loginJoin
            WHERE COALESCE(c.active,1)=1 AND a.deleted_at IS NULL AND u.role IN ('admin','client') AND $scope",$params);
        $counts=['active'=>0,'invalidEmail'=>0,'unknownAge'=>0,'expired'=>0,'unverifiedSessions'=>0];
        $roles=['admin'=>$counts,'client'=>$counts];
        $mail=(new MailQueue($db,$config))->ready();
        $blocked=!$mail||!$mfa->available()||$missing!==[];
        while($row=$rows->fetch()){
            if(WebsiteSession::isSiteOnlyAccount($row)||WebsiteAccountScope::matchesProfile($row,$row['store_profile'])) continue;
            $role=$row['role'];
            ++$roles[$role]['active'];
            if($logins!==null && (int)$row['success_count']>0){
                ++$logins[$role]['accounts'];
                $logins[$role]['events']+=(int)$row['success_count'];
            }
            $roles[$role]['unverifiedSessions']+=(int)$row['unverified'];
            if(!filter_var($row['email'],FILTER_VALIDATE_EMAIL)
                ||preg_match('/\.(invalid|test|example|localhost)$/i',$row['email'])) ++$roles[$role]['invalidEmail'];
            $status=PasswordAge::status($row,$row,$now);
            if ($status!=='current') ++$roles[$role][$status];
        }
        foreach($roles as $row){
            if ($row['invalidEmail']>0) $blocked=true;
        }
        return [
            'blockingConditions'=>$blocked||!$roles['admin']['active'],
            'mailConfigured'=>$mail,'mailDeliveryVerified'=>false,'missingTables'=>$missing,
            'mfaAvailable'=>$mfa->available(),'mfaMandatory'=>$mfa->mandatory(),
            'expiryMandatory'=>empty($config['store_review']) &&
                ($config['require_password_expiry']??(getenv('OMNIGO_REQUIRE_PASSWORD_EXPIRY')==='1'))===true,
            'roles'=>$roles,
            ...($since===null?[]:['successfulLogins'=>$logins]),
        ];
    }
}

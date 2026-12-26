<?php
declare(strict_types=1);
namespace Omnigo;

/** Report access is tenant-scoped; commission settings remain administrator-only. */
final class FinanceOverviewRoutes
{
    public function __construct(private Database $db, private Security $security) {}

    public function handle(string $path, string $method, array $user): void
    {
        if($path==='/api/finance/profitability/invoice-link'){
            Security::admin($user);
            if($method!=='POST')Http::fail(405,'İşlem desteklenmiyor.');
            $data=Http::body(4096);
            $company=$this->security->company($user,$data['company']??null);
            Http::json((new InvoiceOrderLinks($this->db,new DeliveryCipher(dirname(__DIR__).'/storage/backup.key')))->save($user,$company,$data));
        }
        if($path==='/api/finance/profitability/expenses'){
            Security::admin($user);
            if($method!=='POST')Http::fail(405,'İşlem desteklenmiyor.');
            $data=Http::body(4096);
            $company=$this->security->company($user,$data['company']??null);
            Http::json((new OrderExpenseLedger($this->db,new DeliveryCipher(dirname(__DIR__).'/storage/backup.key')))->save($user,$company,$data));
        }
        if ($path==='/api/finance/profitability/commission-rates') {
            Security::admin($user);
            $rates=new ProfitabilityCommissionRates($this->db);
            if (in_array($method,['GET','POST'],true)) {
                $data=$method==='POST'?Http::body(4096):$_GET;
                $company=$this->security->company($user,$data['company']??null);
                $active=array_intersect(Repository::CHANNELS,OrderList::PROVIDERS,
                    array_filter(CustomerMarketplaces::activeNames($this->db,$company),MarketplaceVisibility::visible(...)));
                if($method==='POST'){
                    if(!in_array($data['channel']??null,$active,true))Http::fail(403,'Bu pazaryeri mağazada etkin değil.');
                    $rates->save($company,$data);
                }
                Http::json(['rates'=>array_values(array_filter($rates->all($company),static fn(array $rate):bool=>in_array($rate['channel'],$active,true)))]);
            }
            Http::fail(405,'İşlem desteklenmiyor.');
        }
        if (!in_array($path, ['/api/finance/deductions', '/api/finance/refunds', '/api/finance/profitability'], true)) return;
        if(($user['role']??'')!=='admin'&&(($user['role']??'')!=='client'||empty($user['company_id'])))Http::fail(403,'Bu rapora erişim yetkiniz yok.');
        if($path!=='/api/finance/profitability')Security::admin($user);
        if ($method !== 'GET') Http::fail(405, 'Bu rapor yalnızca görüntülenebilir.');

        $company = $this->security->company($user, $_GET['company'] ?? null);
        if($path==='/api/finance/profitability'){
            $policy=new CustomerPermissions($this->db,$company);
            $policy->require($user,'financeProfitability');
            if(($_GET['export']??null)==='1')$policy->require($user,'financeProfitability','export');
        }
        $channel = Validation::choice($_GET['channel'] ?? 'all', ['all', ...Repository::CHANNELS]);
        MarketplaceVisibility::requireVisible($channel);
        $filters = [
            ...array_intersect_key($_GET, array_flip(['page', 'pageSize', 'orderNumber'])),
            'from' => Validation::date($_GET['from'] ?? null),
            'to' => Validation::date($_GET['to'] ?? null),
            'channel' => $channel,
        ];
        Http::json(match($path){
            '/api/finance/profitability'=>(new ProfitabilityReport($this->db))->read($user,$company,$filters),
            '/api/finance/deductions'=>(new FinanceDeductionsReport($this->db))->read($user,$company,$filters),
            '/api/finance/refunds'=>(new FinanceRefundsReport($this->db))->read($company,$filters),
        });
    }
}

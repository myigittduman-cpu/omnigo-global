<?php
declare(strict_types=1);
namespace Omnigo;

final class OmnigoAssistant
{
    public function __construct(private readonly Database $db) {}

    public function ask(array $user,int $company,string $question,string $previous=''): array
    {
        $admin=($user['role']??'')==='admin';
        if ($company<1 || (int)($user['id']??0)<1 || !empty($user['websiteOnly'])
            || (!$admin && (($user['role']??'')!=='client'||(int)($user['company_id']??0)!==$company))) {
            Http::fail(403,'Bu mağazaya erişemezsiniz.');
        }
        $question=trim($question);
        if ($question===''||mb_strlen($question)>400||mb_strlen($previous)>400) Http::fail(400,'Sorunuzu en fazla 400 karakterle yazın.');
        $policy=new CustomerPermissions($this->db,$company);
        $access=$admin?[]:$policy->access($user);
        $view=static fn(string $page):bool=>$admin||!empty($access['grants'][$page]['view']);
        $amounts=$admin||CustomerTurnoverDisplay::canView($access);
        $protected=$policy->protectsLifecycle($user);
        $inventory=$view('inventory')&&($admin||(!empty($access['grants']['inventory']['viewSales'])&&!empty($access['grants']['inventory']['viewMarketplaceStocks'])));
        $suggestions=['Bugün öncelikle hangi sorunlarla ilgilenmeliyim?'];
        if ($view('analytics')) $suggestions[]='Bugün hangi pazaryerinde ne kadar satış yaptık?';
        if ($admin&&empty($user['company_id'])) $suggestions[]='Mağazaları karşılaştır';
        if ($inventory&&$view('analytics')) $suggestions[]='Hangi ürünlerin stoğu tükenmek üzere?';
        if ($amounts&&$view('payments')) $suggestions[]='Bu hafta ne kadar hakediş bekliyoruz?';
        if ($inventory&&!$protected) $suggestions[]='Rakip fiyatlarına göre hangi ürünleri incelemeliyim?';
        if ($amounts&&!$protected&&$view('financeProfitability')) $suggestions[]='Kârlılığımız nasıl?';
        if ($admin) $suggestions[]='Hangi bağlantılarda aktarım sorunu var?';
        if ($view('analytics')) $suggestions[]='Olağandışı bir durum var mı?';
        if ($inventory&&!$protected&&($admin||!empty($access['grants']['inventory']['viewPurchasePrice']))) $suggestions[]='Fiyat önerisi';
        if ($inventory&&!$protected) $suggestions[]='Fiyat sapmaları';

        $intent=OmnigoIntent::predict($question);
        if ($previous!=='' && preg_match('/^(?=[a-z0-9_.-]*\d)[a-z0-9_.-]{3,64}$/iD',$question)
            && OmnigoIntent::predict($previous)==='price') $intent='price';
        // A follow-up can select an existing report, never change its access scope.
        if ($previous!==''&&preg_match('/^(?:peki\s+)?(?:dün|bugün|bu ay|geçen ay|bu hafta|geçen hafta|son \d{1,2} gün)(?: nasıldı| nasıl)?[.?! ]*$/iu',$question)) {
            $last=OmnigoIntent::predict($previous);
            $intent=in_array($last,['sales','compare','profit','anomaly'],true)?$last:'unknown';
        }
        $sales=new AssistantSales($this->db);
        $stock=new AssistantInventory($this->db);
        $status='ok';
        $bars=[];
        $open=false;
        if ($intent==='listing_coverage') {
            $answer=(new AssistantCoverage($this->db))->answer($user,$company,$question,$open);
        } elseif (in_array($intent,['summary','priorities'],true)) {
            $parts=array_filter([
                AssistantHealth::answer($user,$company,true),
                $inventory?$stock->answer($user,$company,'summary',$question):'',
                $sales->answer($user,$company,'summary',$question),
                $intent==='priorities'&&$view('payments')&&$amounts?$sales->answer($user,$company,'payouts',$question):''
            ]);
            $answer=implode("\n\n",$parts);
        } elseif ($intent==='health') {
            $answer=AssistantHealth::answer($user,$company,false);
        } elseif (in_array($intent,['stock','price','competitors','price_anomaly'],true)) {
            $answer=$stock->answer($user,$company,$intent,$question);
        } elseif (in_array($intent,['sales','anomaly','compare','payouts','profit'],true)) {
            $answer=$protected&&$intent==='profit'?'':$sales->answer($user,$company,$intent,$question,$bars);
        } else {
            if ($intent!=='help') $status='unknown';
            $answer=($status==='unknown'?'Soruyu bir raporla eşleştiremedim. ':'').'Seçili mağazanın yetkili olduğunuz raporlarını analiz edebilirim. İşlem yapmam veya fiyat değiştirmem. Aşağıdaki sorulardan birini seçebilirsiniz.';
        }
        if ($answer==='') {
            $status='denied';
            $answer='Bu rapor mevcut erişim kapsamınızda kullanılamıyor.';
        }
        $response=compact('intent','answer','status','suggestions')+['model'=>'Omnigo TR MLP 1'];
        if($status==='ok'&&$amounts&&$view('analytics')&&in_array($intent,['sales','anomaly'],true)&&$bars){
            $response['bars']=$bars;
        }
        if ($open) $response['openMarketplaceAnalysis']=true;
        return $response;
    }
}

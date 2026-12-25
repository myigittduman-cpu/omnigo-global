<?php
declare(strict_types=1);
namespace Omnigo;

final class AssistantCoverage
{
    public function __construct(private readonly Database $db) {}

    private static function product(string $question): string
    {
        if (preg_match('/["“]([^"”]{1,120})["”]/u',$question,$m)) return trim($m[1]);
        if (preg_match('/(?<![\pL\d])(?!n11\b)(?=[\pL\d_.-]*\d)[\pL\d][\pL\d_.-]{2,119}(?![\pL\d])/iu',$question,$m)) return rtrim($m[0],'.');
        if (preg_match('/^(.+?)\s+hangi\s+(?:pazar\s*yer|kanal)/iu',$question,$m)){
            $name=trim(preg_replace('/^.*?\biçin\s+|\s+ürünü(?:müz)?$/iu','',$m[1]));
            if (!preg_match('/\b(?:hangi|tüm|kaç|ürün\pL*|ilan\pL*|eksik|mağaza\pL*)\b/iu',$name)) return mb_substr($name,0,120);
        }
        return '';
    }

    public function answer(array $user,int $company,string $question,bool &$open): string
    {
        $open=false;
        $admin=($user['role']??'')==='admin';
        $policy=new CustomerPermissions($this->db,$company);
        if (!$admin && ($policy->protectsLifecycle($user)||!CustomerPermissions::storeOverview($this->db,$user,$company)
            ||!$policy->allows($user,'inventory')||!$policy->allows($user,'inventory','viewMarketplaceStocks'))) return '';
        $query=self::product($question);
        $report=(new InventoryMarketplaceStatus($this->db))->listing($company,
            $query===''?['filter'=>'active']:['presence'=>'all','query'=>$query]);
        if (!$report['providers']) return 'Bu mağaza için karşılaştırılabilecek bağlı pazaryeri bulunamadı.';
        $store=$this->db->one('SELECT name FROM companies WHERE id=?',[$company])['name']??'';
        if ($query===''){
            $lines=["$store · Pazaryeri özeti","{$report['cardCount']} stok kartından {$report['total']} tanesi en az bir pazaryerinde satışa açık görünüyor."];
            foreach ($report['providers'] as $channel){
                $count=$channel['activeCount'];
                $lines[]=$channel['name'].' · '.($count===null?'Doğrulanamadı':$count.' satışa açık'.(!$channel['complete']?' (kısmi katalog)':''));
            }
            $open=$admin;
            if ($open) $lines[]='Ayrıntılar için Pazaryeri Analizi’ni kullanabilirsiniz.';
            return implode("\n",$lines);
        }
        $items=$report['items'];
        if (!$items) return 'Bu aramayla eşleşen ilan kaydı bulunamadı. Stok kodunu veya barkodu kontrol edin.';
        $exact=array_filter($items,static fn(array $item):bool=>in_array(mb_strtolower($query),array_map('mb_strtolower',[(string)$item['sku'],(string)$item['barcode']]),true));
        if ($report['total']>count($items)||count($exact?:$items)>3) return $report['total'].' stok kartı eşleşti. Tek ürün için tam barkodu yazın.';
        $lines=["$store · İlan durumu"];
        foreach ($exact?:$items as $item){
            $lines[]=$item['name'].' · '.$item['sku'];
            $groups=[];
            foreach ($item['markets'] as $market=>$cell){
                $label=match($cell['presence']){
                    'present'=>match($cell['status']){
                        'active'=>'İlan var (satışa açık)','closed'=>'İlan var (kapalı)',
                        'out_of_stock'=>'İlan var (stok yok)',default=>'İlan var (satış durumu belirsiz)'
                    },'missing'=>'İlan yok','review'=>'Eşleşme incelenmeli',default=>'Doğrulanamadı'
                };
                $groups[$label][]=$market;
            }
            foreach ($groups as $label=>$names) $lines[]=$label.' · '.implode(', ',$names);
        }

        return implode("\n",$lines);
    }
}

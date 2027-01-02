'use strict';

function orders(text,replace) {
  text=replace(text,"https://portal.omnigoglobal.com/website.html?site='.self::SITE.'","https://www.fiestaankastre.com/");
  const requireMembers="require_once __DIR__.'/WebsiteShoppers.php';";
  text=replace(text,'$quote=WebsitePricing::quote($site,',
    requireMembers+"\n        $quote=WebsiteShoppers::calculate((int)$row['company_id'],$project,$site,");
  text=replace(text,'$pricing=WebsitePricing::quote($site,',
    requireMembers+"\n            $pricing=WebsiteShoppers::calculate($company,$project,$site,");
  text=replace(text,"$expected!==null||$pricing['shippingCents']", "$expected!==null||isset($pricing['regionalCity'])||$pricing['shippingCents']");
  text=replace(text,"$buyer=WebsiteCheckout::buyer($input['buyer']??null);",`$buyer=WebsiteCheckout::buyer($input['buyer']??null);
        if($project===FiestaWebOrders::PROJECT&&(($input['country']??'TR')!=='TR'||(((array)$input['buyer'])['country']??'TR')!=='TR')) {
            Http::fail(422,'Teslimat yalnızca Türkiye içindeki adreslere yapılabilir.');
        }`);
  const start=text.indexOf('        $limit=$detail?20:500;'),end=text.indexOf('        $groups=[];',start);
  if(start<0||end<=start)throw Error('Order report source changed');
  return replace(text,text.slice(start,end),`        if($detail){
            $records=$this->db->all('SELECT project_key,order_key,method,status,total_cents,created FROM website_orders WHERE project_key=?'.$filter.' ORDER BY created DESC,order_key DESC LIMIT 21 OFFSET '.($page*20),[$project]);
            return ['rows'=>array_map(fn($row)=>$this->summary($row),array_slice($records,0,20)),'more'=>count($records)>20];
        }
        ${requireMembers}
        $records=WebsiteShoppers::orders($this->db,$project);
        $more=false;
`);
}

function reports(text,replace) {
  text=replace(text,"AND action IN ('Web sitesi taslağı kaydedildi'", "AND (action IN ('Web sitesi taslağı kaydedildi'");
  text=replace(text,"'Panel siparişi oluşturuldu') AND after_value LIKE ?",`'Panel siparişi oluşturuldu',
                'Web siparişi işlem adımı','Web siparişi belge kaydı','Ürün fotoğrafları güncellendi','Mağaza teması güncellendi',
                'Görseller yenilendi','PayTR bağlantı kontrolü') OR action LIKE 'Site üyeliği · %'
                OR action LIKE 'Bölge ve dil ayarları · %' OR action LIKE 'Web hizmet taslağı %') AND after_value LIKE ?`);
  text=replace(text,"?WebsiteCheckout::methods($live):[];","?FiestaPaytr::methods($project,$live):[];");
  const start=text.indexOf("        $items=$this->db->all('SELECT order_key,status,method"),end=text.indexOf('        $rows=[];',start);
  if(start<0||end<=start)throw Error('Desk source changed');
  text=replace(text,text.slice(start,end),`        require_once __DIR__.'/WebsiteShoppers.php';
        $items=WebsiteShoppers::orders($this->db,$project);
        $more=false;
`);
  text=replace(text,"$method=$r['method']==='bankTransfer'?'Havale/EFT':'Kapıda ödeme';",
    "$method=match($r['method']){'bankTransfer'=>'Havale/EFT','paytr'=>'PayTR','cashOnDelivery'=>'Kapıda ödeme',default=>'Diğer'};");
  text=replace(text,'        foreach($rows as &$out){',`        if(in_array($name,['guests','customersSheet'],true)&&FiestaWebOrders::matches($company,$project)&&($actor['websiteLevel']??'manager')==='manager'){
            $rows=WebsiteShoppers::open($company,$project)->customerSheet($rows,$name==='guests');
        }
        foreach($rows as &$out){`);
  return replace(text,'        if($report&&!$spec)return $report;',`        if($name==='birthdays'&&FiestaWebOrders::matches($company,$project)&&($actor['websiteLevel']??'manager')==='manager'){
            require_once __DIR__.'/WebsiteShoppers.php';
            $report=WebsiteShoppers::open($company,$project)->birthdays($report);
        }
        if($report&&!$spec)return $report;`);
}

function checkout(text,replace,provinces) {
  text=replace(text,'<input name="city" autocomplete="address-level1" maxlength="80" required>',
    '<select name="city" autocomplete="address-level1" required><option value="">İl seçin · Türkiye</option>'+provinces.map(c=>'<option>'+c+'</option>').join('')+'</select>');
  text=replace(text,'<strong>${money(p.priceCents*quantity)}</strong>','<strong data-quoted-line="${esc(p.key)}">${money(p.priceCents*quantity)}</strong>');
  text=replace(text,'<span>Ara toplam</span><span>', '<span>Ara toplam</span><span data-subtotal>');
  text=replace(text,'<div data-quote aria-live','<p class="fa-region" hidden></p><div data-quote aria-live');
  text=replace(text,'const addressMatters=Boolean(modules.regions?.length||modules.locations?.length);','const addressMatters=true;');
  return replace(text,'  const showPrice=q=>{',`  const showPrice=q=>{
   const city=form.querySelector('.fa-region');
   city.hidden=!q.regionalCity;
   city.textContent=q.regionalCity?q.regionalCity+' teslimat fiyatı uygulandı.':'';
   const units=q.unitPrices||{};
   const lines=new Map(products.map(p=>[p.key,p.quantity]));
   let subtotal=0;
   for(const line of form.querySelectorAll('[data-quoted-line]')){
    const key=line.dataset.quotedLine,price=units[key]??store.items.get(key)?.priceCents;
    const amount=price*lines.get(key);
    if(!Number.isSafeInteger(amount)||amount<=0)throw Error('Invalid regional quote');
    line.textContent=money(amount);subtotal+=amount;
   }
   if(q.subtotalCents!==undefined&&q.subtotalCents!==subtotal)throw new ServiceError('Fiyat değişti. Sepeti tekrar kontrol edin.');
   form.querySelector('[data-subtotal]').textContent=money(subtotal);`);
}
module.exports={orders,reports,checkout};

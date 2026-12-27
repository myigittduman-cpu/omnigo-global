export function setupMarkets(catalog){
 return [...catalog.items,...(catalog.directConnections??[]).map(item=>({...item,direct:true}))];
}

export function missingConnection(market,plan){
 if(!market.storeName?.trim())return market.configured?'Pazaryeri ayarlarında mağaza adını kaydedin.':'Mağaza adını kaydedin.';
 if(market.configured)return '';
 if(!plan.has(market.provider))return 'API bilgilerini hazırlayın.';
 if(!plan.matches(market))return 'Mağaza bilgileri değişti. API bilgilerini yeniden hazırlayın.';
 return '';
}

export function transferReady(markets,plan,configuration){
 const selected=markets.filter(m=>m.selected);
 return Number.isSafeInteger(configuration?.version)&&selected.length>0&&selected.every(m=>!missingConnection(m,plan));
}

export function createTransferPlan({start,companyId}){
 const entries=new Map();
 let sending=false;
 return {
  get count(){return entries.size;},
  has:provider=>entries.has(provider),
  matches:market=>entries.get(market.provider)?.marketVersion===market.version,
  reconcile(markets){
   for(const key of entries.keys()){
    const current=markets.find(m=>m.provider===key);
    if(!current?.selected||current.configured)entries.delete(key);
   }
  },
  prepare(provider,credentials){entries.set(provider,credentials);},
  discard(provider){entries.delete(provider);},
  clear(){entries.clear();},
  async send(profileVersion){
   if(sending)throw new Error('Aktarım isteği zaten gönderildi.');
   sending=true;
   try{
    const connections=Object.fromEntries(entries);
    const result=await start({profileVersion,connections});
    if(Number(result.companyId)!==companyId)throw new Error('Aktarımın müşterisi doğrulanamadı.');
    for(const [provider,row] of Object.entries(result.markets)){
     if(row.state==='scheduled'&&entries.get(provider)===connections[provider])entries.delete(provider);
    }
    return result;
   }finally{sending=false;}
  },
 };
}

export function transferStartFeedback(result){
 const states=Object.values(result.markets??{}).map(market=>market.state);
 const scheduled=states.includes('scheduled')||result.inventory==='scheduled';
 const needsAttention=states.some(state=>!['active','scheduled'].includes(state))||['error','waiting_connections'].includes(result.inventory);
 if(scheduled)return {kind:'pending',message:needsAttention?'Bazı bağlantılar sıraya alındı. Diğerlerini son kontrolde inceleyin.':'Canlı aktarım sıraya alındı.'};
 if(needsAttention)return {kind:'error',message:states.includes('active')?'Mevcut aktarımlar korunuyor. Eksik bağlantıları ve stok durumunu inceleyin.':'Canlı aktarım başlatılamadı. Son kontroldeki bağlantı durumlarını inceleyin.'};
 if(result.setupRun?.state==='complete')return {kind:'success',message:'Canlı aktarımın tamamlandığı doğrulandı.'};
 if(states.includes('active')||result.inventory==='active')return {kind:'info',message:'Aktarım görevleri kayıtlı. Sonraki kontrol zamanı korunuyor.'};
 return {kind:'error',message:'Canlı aktarım başlatılamadı. Son kontroldeki bağlantı durumlarını inceleyin.'};
}

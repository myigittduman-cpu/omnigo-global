(() => {
  const {clean,day,cents,finalize} = globalThis.omnigoPayoutFormat;
  const text = el => clean(el?.innerText);
  const visible = (selector,root=document) => [...root.querySelectorAll(selector)].filter(el=>el.getClientRects().length);
  const hasLabel = (selector,label,root=document) => visible(selector,root).find(el=>text(el)===label);
  const abort = message => { throw new Error(message); };
  const wait = async (get,message,timeout=8000) => {
    const until=Date.now()+timeout;
    do {
      const result=get();
      if (result) return result;
      await new Promise(resolve=>setTimeout(resolve,125));
    } while (Date.now()<until);
    return abort(message);
  };

  const hosts = {
    pttavm:'https://merchant.pttavm.com/accounting/payoff/future-payments',
    pttavmIdentity:'https://merchant.pttavm.com/',
    idefix:'https://satici.idefix.com/finance/future-estimated-payments',
    koctas:'https://satisortagim.koctas.com.tr/pazaryerisatici/odeme-ve-finans/odemeler/gelecek-odemelerim',
    n11:'https://so.n11.com/settlement/futureSettlement',
  };
  const exactPage = (provider) => {
    if (location.origin+location.pathname!==hosts[provider]) abort('Satıcı panelinde oturum açın.');
  };

  // PTT uses an ASCII I in this seller's registered uppercase display name.
  const hasPttSeller = (selector,expected,root=document) =>
    hasLabel(selector,expected,root) ||
    (expected==='Terzioğlu Shop' && hasLabel(selector,'TERZIOĞLU SHOP',root));

  async function pttavmIdentity(expected) {
    const cards=await wait(()=> {
      const list=visible('[class*="_store-card-body_"]');
      return list.length ? list : null;
    },'PTT AVM mağaza kimliği okunamadı.');
    if (cards.length!==1 || !hasPttSeller('p',expected,cards[0])) abort('PTT AVM mağazasını doğrulayın.');
    return true;
  }

  async function pttavm(expected) {
    let emptySince = null;
    const cards=await wait(()=> {
      const container=document.querySelector('main');
      if (!container || !hasLabel('h3','Hakediş Ödemeleri')) {
        emptySince = null;
        return null;
      }
      const summary = text(container);
      const count=/Toplam (\d+) ödemenizden (\d+) tanesini görüntülüyorsunuz/u.exec(summary);
      const entries=visible('[class*="_payoff-item_"]',container);
      const empty = !count && !entries.length && summary.includes('Ödeme kaydı bulunmuyor');
      if (empty) {
        // The page briefly reports no payments while it fetches the schedule.
        emptySince ??= Date.now();
        return Date.now()-emptySince>=3000 ? [] : null;
      }
      emptySince = null;
      if (!count) return null;
      return Number(count[1])===Number(count[2]) && Number(count[2])===entries.length ? entries : null;
    },'PTT AVM ödeme listesi tamamlanmadı.');
    if (!hasPttSeller('button p',expected)) abort('PTT AVM ödeme hesabını doğrulayın.');
    return cards.map(card=> {
      const lines=card.innerText.split('\n').map(clean).filter(Boolean);
      const label=lines.indexOf('Ödeme Günü:');
      const amounts=lines.filter(line=>/^[-−]?₺/u.test(line));
      if (label<0 || amounts.length!==1) abort('PTT AVM ödeme kartı okunamadı.');
      const amount=cents(amounts[0].replace(/^([-−])₺/u,'₺$1'));
      if(amount<0 && !lines.includes('Sonraki döneme devredecek')) abort('PTT AVM negatif tutarın devreden bakiye olduğunu doğrulayamadı.');
      return {date:day(lines[label+1]),amountCents:amount};
    });
  }

  async function koctas(expected) {
    const table=await wait(()=> {
      if (!hasLabel('h4','Gelecek Ödemelerim')) return null;
      return visible('table').find(el=>text(el.tHead).includes('Tahmini Ödeme (Devreden Bakiye Dahil)'));
    },'Koçtaş gelecek ödemeler ekranı yüklenemedi.');
    if (!hasLabel('button',expected)) abort('Koçtaş mağazasını doğrulayın.');
    const headers=[...table.tHead.rows[0].cells].map(text);
    const dates=headers.indexOf('Ödeme Tarihi');
    const amounts=headers.indexOf('Tahmini Ödeme (Devreden Bakiye Dahil)');
    if (dates<0 || amounts<0) abort('Koçtaş net ödeme sütunu bulunamadı.');
    const noData = row => /^(?:Kayıt|Veri) bulunamadı\.?$/iu.test(text(row));
    const rows=await wait(()=>{
      const entries=[...table.tBodies].flatMap(body=>[...body.rows]).filter(row=>row.getClientRects().length);
      const payments=entries.filter(row=>text(row.cells[dates])!=='Devreden Bakiye');
      if (payments.length===1 && noData(payments[0])) return payments;
      // The table renders an empty placeholder row before its dated payments arrive.
      return payments.length && payments.every(row=>text(row.cells[dates])&&text(row.cells[amounts]))
        ? payments : null;
    },'Koçtaş ödeme listesi tamamlanmadı.',20000);
    if (rows.length===1 && noData(rows[0])) return [];
    return rows.map(row=>({
      date:day(text(row.cells[dates])),amountCents:Math.max(0,cents(text(row.cells[amounts]))),
    }));
  }

  async function n11(expected) {
    const title = await wait(()=>hasLabel('h2','Tahmini Hak Edişler'),'n11 tahmini hakediş ekranı açılmadı.');
    const account = '.accountDropdown_list_username';
    const opener = visible('.accountDropdown_button')[0];
    const opened = !visible(account).length && opener;
    if (opened) opener.click();
    try {
      const identity = await wait(()=>visible(account)[0],'n11 mağaza adı okunamadı.');
      if (text(identity).toLocaleLowerCase('tr-TR')!==expected.toLocaleLowerCase('tr-TR')) abort('n11 mağazasını doğrulayın.');
    } finally {
      if (opened && visible(account).length) opener.click();
    }
    const panel = title.closest('.estimated-settlements');
    if (!panel) abort('n11 ödeme listesi bulunamadı.');
    const cards = () => visible('button.settlement-row__header',panel);
    const pageButtons = () => visible('.estimated-settlements__pagination .button-group button',panel)
      .filter(button=>/^\d+$/u.test(text(button)));
    const pageSize = () => Number(/^(\d+) Ödeme$/u.exec(text(visible('.simpleSelect-btn',panel)[0]))?.[1]);
    await wait(()=>cards().length&&pageButtons().length&&pageSize(),'n11 ödeme listesi yüklenmedi.');
    if (cards().length>=pageSize() || pageButtons().length!==1 || text(pageButtons()[0])!=='1') {
      visible('.estimated-settlements__per-page button.dropdown-btn',panel)[0]?.click();
      const sizeOption = hasLabel('.estimated-settlements__per-page .simpleSelect-content button','50 Ödeme',panel);
      if (!sizeOption) abort('n11 tam ödeme listesi açılamadı.');
      sizeOption.click();
      await wait(()=>pageSize()===50&&cards().length&&pageButtons().length===1&&text(pageButtons()[0])==='1',
        'n11 ödeme listesinin tamamı doğrulanamadı.');
    }
    if (cards().length>=pageSize()) abort('n11 ödeme listesi tamamlanmadı.');
    return cards().map(card=>{
      const date = text(visible('.settlement-row__date-text strong',card)[0]);
      const amount = cents(text(visible('.settlement-row__amount',card)[0]));
      if (amount<0) abort('n11 tahmini ödeme tutarı negatif.');
      return {date:day(date),amountCents:amount};
    });
  }

  function chooseOption(input) {
    if (input.getAttribute('aria-expanded')==='true') return;
    input.focus({preventScroll:true});
    input.dispatchEvent(new KeyboardEvent('keydown',{key:'ArrowDown',bubbles:true,cancelable:true}));
  }

  async function idefix(expected) {
    const heading=await wait(()=>hasLabel('h3','Gelecek Tahmini Ödemeler'),'idefix ödeme ekranı yüklenemedi.');
    const links=visible('a[href^="https://www.idefix.com/satici/"]');
    if (links.length!==1 || !links[0].pathname.endsWith('-'+expected)) abort('idefix mağazasını doğrulayın.');
    const amountLabel=await wait(()=>hasLabel('label','Tutar Bilgisi'),'idefix net tutar alanı bulunamadı.');
    const form=amountLabel.parentElement.parentElement;
    const total=()=> {
      const phrase='Toplam Gelecek Tahmini Ödeme:';
      const line=form.innerText.split('\n').map(clean).find(item=>item.startsWith(phrase));
      return cents(line?.slice(phrase.length));
    };
    const expectedCents=(await wait(()=>{
      try{return {value:total()};}catch{return null;}
    },'idefix toplam tutarı yüklenemedi.')).value;
    const field=visible('[role="combobox"]',form)[0];
    if (!field || !heading.isConnected) abort('idefix ödeme seçimi okunamadı.');
    const selected=()=>visible('[aria-label^="Remove "]',form).filter(el=>/^Remove \d{1,2}[./]\d{1,2}[./]\d{4}$/.test(el.getAttribute('aria-label')));
    for (const button of selected()) button.click();
    chooseOption(field);
    const menu=await wait(()=> {
      const list=document.getElementById(field.getAttribute('aria-controls'));
      return list?.getClientRects().length ? list : null;
    },'idefix ödeme tarihleri açılmadı.');
    const options=visible('[role="option"]',menu).map(text);
    if (!options.length && expectedCents===0 && /no options|kayıt bulunamadı|seçenek yok/iu.test(text(menu))) return [];
    if (!options.length || options.length>120) abort('idefix ödeme tarihleri eksik.');
    const rows=[];
    for (const label of options) {
      chooseOption(field);
      const option=await wait(()=>hasLabel('[role="option"]',label),'idefix ödeme tarihi açılamadı.');
      option.click();
      const amount=await wait(()=> {
        if (selected().length!==1 || selected()[0].getAttribute('aria-label')!=='Remove '+label) return null;
        const fragment=amountLabel.parentElement.innerText.split('\n').map(clean).find(line=>line.endsWith(' TL'));
        return fragment || null;
      },'idefix seçili tarihin tutarını vermedi.');
      rows.push({date:day(label),amountCents:cents(amount)});
      selected()[0].click();
    }
    if (rows.reduce((sum,row)=>sum+row.amountCents,0)!==expectedCents || total()!==expectedCents) {
      abort('idefix tarihli tutarlar panel toplamıyla eşleşmedi.');
    }
    return rows.map(row=>({...row,amountCents:Math.max(0,row.amountCents)}));
  }

  const readers = {pttavm,pttavmIdentity,idefix,koctas,n11};
  globalThis.omnigoReadPayouts=async (provider,expected)=> {
    try {
      exactPage(provider);
      const result=await readers[provider](expected);
      return {ok:true,rows:Array.isArray(result) ? finalize(result) : null,
        observedAt:Math.floor(Date.now()/1000)};
    } catch (error) {
      return {ok:false,message:error instanceof Error ? error.message : 'Ödeme ekranı okunamadı.'};
    }
  };
})();

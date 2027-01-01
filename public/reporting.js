import {pageSnapshot} from './workspace-page-cache.js';
import {bindWebOrdersEntry} from './vizyona-web-orders.js';
import {paintContent} from './content-paint.js';
import {preserveTablePosition,scrollTableStart} from './table-page-scroll.js';
import {syncManualDateFilters} from './manual-date-filters.js';
import {workspaceRange} from './workspace-date-range.js';
import {openDocumentPrint} from './document-print.js';
import {customerSensitiveVisibility} from './customer-sensitive-visibility.js';
import {customerCan} from './customer-access.js';
import {t as i18nT,text as i18nText,html as i18nHtml} from './i18n.js';
import {openPaymentDetail} from './payment-details.js';
import {api} from './api.js';
import {esc,now,openDialog,toast} from './ui.js';
import {workspaceToken,sameWorkspace} from './workspace-context.js';
import {analysisShell,analysisResult,analysisOutputActions,dailyManagerAllowed,dailyManagerFigures,managerRange} from './report-view.js';
import {salesTurnoverVisible,salesPolicyActive,withSalesPolicyAccess} from './sales-turnover.js';
import {mountPriceVolume} from './price-volume.js';
import {bindStockInsights} from './report-stock-insights.js';
import {bindSalesMap} from './sales-map.js';
import {analysisPeriodButtons,analysisPeriodRange,emptyMonthlyTotals,futureMonthReport} from './analysis-periods.js';
import {productPageData,reportProducts} from './report-products.js';
import {salesChart} from './report-chart.js';
import {calendarShell,paymentCalendar,paymentCalendarView,paymentFilterChannels} from './payment-calendar.js';
import {webChannel} from './marketplace-branding.js';
import {currentPaymentForecast,upcomingPaymentFilename,upcomingPaymentModel} from './upcoming-payment-model.js';
import {openPreparedPdfShare,openUpcomingPaymentShare} from './upcoming-payment-share.js';
import {openUpcomingPaymentEntry} from './upcoming-payment-entry.js';
import {openUpcomingPaymentAdjustment} from './upcoming-payment-adjustment.js';
import {openUpcomingPaymentReceipt} from './upcoming-payment-receipt.js';
import {manualPaymentForm} from './payment-form.js';
import {reviewUpcomingPayout} from './upcoming-payout-review.js';
import {openUpcomingPeriodPicker,upcomingPayments} from './upcoming-payments.js';
import {healthShell,healthResult,selectHealthSection,selectHealthMatrixCell} from './connection-health.js';
import {bindHealthActions} from './connection-health-actions.js';
import {openCatalogNotices} from './catalog-notices.js';
import {recordForm} from './forms.js';
import {openPaymentDay} from './payment-day-dialog.js';
import {paymentReceiptForm} from './payment-receipt-form.js';
import {receivedPaymentsDialog} from './received-payments-dialog.js';
import {downloadStatus,prepareReportSave,saveReportFile} from './report-download.js';
import {fileCenterRecorder} from './file-center-archive.js';
import {contentError} from './content-state.js';
import {customerWorkContent} from './customer-work.js';
import {isShipmentDocumentPage} from './shipment-document-pages.js';
import {bindShipmentDocumentTracking,shipmentDocumentTrackingContent} from './shipment-document-tracking.js';
import {isFinanceReportPage} from './finance-report-pages.js';
import {financeReportContent,bindFinanceReport} from './finance-report.js';
export function reportingContent(state){
 if(isShipmentDocumentPage(state.view))return shipmentDocumentTrackingContent(state.view,state.user.role==='admin');
 if(state.view==='overviewWork')return customerWorkContent(state);
 if(isFinanceReportPage(state.view))return financeReportContent(state);
 if(state.view==='payments')return calendarShell(state.user.role==='admin',state.data?.channels?.map(channel=>channel.name),state.data?.company,customerCan(state,'payments'));
 return state.view==='analytics'?analysisShell(state):healthShell();
}
// The management comparison never writes to report filters, page snapshots or exports.
export function managerComparison(state,current,host,read=api){
 const token=workspaceToken(state);
 let pending=null,markup='',dateKey='',expires=0,visibility=false;
 const active=()=>current()&&sameWorkspace(state,token)&&dailyManagerAllowed(state);
 const unavailable=i18nHtml('<p class="report-note">Günlük karşılaştırma verisi alınamadı.</p>');
 function paint(){
  const target=host();
  if(!target)return;
  if(!active()){target.closest('[data-manager-summary]')?.remove();return;}
  const valid=dateKey===managerRange().to&&visibility===salesTurnoverVisible(state.data);
  paintContent(target,valid&&markup?markup:i18nHtml('<p class="report-note">Günlük karşılaştırma hazırlanıyor…</p>'));
 }
 async function update(report,force=false){
  if(!active()){pending?.abort();pending=null;return;}
  const range=managerRange();
  const visible=salesTurnoverVisible(state.data);
  if(range.to!==dateKey||visibility!==visible){
   pending?.abort();pending=null;dateKey=range.to;visibility=visible;expires=0;markup='';
   paint();
  }
  const covers=report?.channel==='all'&&report.from<=range.from&&report.to>=range.to;
  if(!covers&&(pending||!force&&expires>Date.now()))return;
  pending?.abort();
  const request=new AbortController();
  pending=request;
  const relevant=()=>active()&&request===pending&&managerRange().to===range.to&&salesTurnoverVisible(state.data)===visible;
  try{
   const data=covers?report:await read('/analytics/report?'+new URLSearchParams({company:token.company,...range}),'GET',undefined,{signal:request.signal});
   if(!relevant())return;
   markup=dailyManagerFigures(state,data,range)||unavailable;
   expires=Date.now()+60_000;
   paint();
  }catch{
   if(relevant()){markup=unavailable;expires=Date.now()+15_000;paint();}
  }finally{
   if(pending===request)pending=null;
  }
 }
 return {paint,update};
}

export function bindReporting(app,state,{navigate}={}){
 const shopify=state.view==='shopify';
 const root=app.querySelector('[data-reporting]');if(!root)return;
 if(state.view==='analytics'&&root.dataset.reporting==='analytics')bindWebOrdersEntry(root,state,()=>state.reportFilters,navigate);
 if(isFinanceReportPage(root.dataset.reporting)){bindFinanceReport(root,state);return;}
 if(isShipmentDocumentPage(root.dataset.reporting)){bindShipmentDocumentTracking(root,state);return;}
 const actionHost=app.querySelector('.page-heading-actions');
 const view=root.dataset.reporting,token=workspaceToken(state);let revision=0,report=null,busy=false,productPage=1;
 const recordFinance=fileCenterRecorder(state,token,'finance');
 const snapshot=pageSnapshot(state,shopify?'shopify-'+view:view,['report']);report=null;const remembered={report:null};snapshot.restore(remembered);report=remembered.report;
 let paymentChannel=shopify?'Shopify':report?.channel||'all',changingPaymentChannel=false,changingPaymentPeriod=false;
 // Re-enter on the current period; an archived selection belongs to this visit only.
 if(view==='payments')report=null;
 let upcomingPeriod='';
 const exportSelection={editing:false,excluded:new Set(),selectedMonths:[]};
 const valid=()=>root.isConnected&&sameWorkspace(state,token)&&state.view===(shopify?'shopify':view);
 let healthTimer;
 function scheduleHealthCheck(){
  clearTimeout(healthTimer);
  if(view!=='connections'||!report?.mainWarehouse||!valid()||shopify||state.user.role!=='admin')return;
  healthTimer=setTimeout(()=>{
   if(!valid())return;
   if(document.hidden||!navigator.onLine||busy||root.querySelector('[aria-busy="true"]')||document.querySelector('dialog[open]')){
    if(!navigator.onLine)showHealthWarning();
    scheduleHealthCheck();
    return;
   }
   void refresh();
  },30000);
 }
 function showHealthWarning(){
  const note=root.querySelector('[data-warehouse-status]');
  if(note){
   note.classList.add('form-error');
   note.textContent=i18nT('Yenileme yapılamadı. Son alınan sonuç gösteriliyor. Bağlantıyı kontrol edip durumu yenileyin.');
  }
 }
 const webPaymentsSelected=()=>paymentChannel===webChannel(state.data?.company)?.label;
 const canExportUpcoming=()=>!webPaymentsSelected()&&customerCan(state,'payments');
 const exportUpcomingCurrent=()=>valid()&&canExportUpcoming();
 const reportWithVisibility=()=>withSalesPolicyAccess({...report,sensitiveVisibility:view==='analytics'&&report.sensitiveVisibility
  ?report.sensitiveVisibility:customerSensitiveVisibility(state,report.sensitiveVisibility)},state);
 const canExportAnalysis=()=>valid()&&customerCan(state,'analytics','export');
 const analysisForm=view==='analytics'?root.querySelector('.report-filter'):null;
 const analyticsActionsHost=analysisForm||root;
 const analysisToolbar=root.querySelector('.analysis-period');
 const mapRoot=root.querySelector('[data-sales-map-root]');
 const syncWebSummary=analysis=>{
  const note=root.querySelector('[data-web-exclusion]');
  if(!note)return;
  const web=webChannel(state.data.company);
  const included=analysis?.closingBreakdown===true&&analysis.series.some(item=>item.channel===web?.label);
  note.hidden=included;
  const amount=root.querySelector('[data-vizyona-web-orders] [data-web-period]');
  if(amount)amount.hidden=included;
 };
 const map=mapRoot?bindSalesMap(mapRoot,{company:token.company,current:valid}):null;
 const showingMap=()=>mapRoot&&!mapRoot.hidden;
 const manager=view==='analytics'&&!shopify?managerComparison(state,()=>valid()&&!showingMap(),()=>root.querySelector('[data-manager-figures]')):null;
 const stockInsights=view==='analytics'&&!shopify?bindStockInsights(root,state,()=>valid()&&!showingMap()&&matchesAnalysisReport(report)):null;
 const mapRequestRange=()=>({...analysisRequestRange(),...(state.reportFilters.period==='history'?{history:1}:{})});
 const paintAnalysisPeriods=today=>paintContent(analysisToolbar,analysisPeriodButtons(state.reportFilters.period,today));
 const analysisRequestRange=(today=now())=>{
  const {period,from,to,channel}=state.reportFilters;
  return {...(analysisPeriodRange(period,today,state.data?.marketplaceSales?.historyStart)??{from,to:to>today?today:to}),channel};
 };
 const matchesAnalysisReport=value=>{
  const selected=analysisRequestRange();
  return value&&['from','to','channel'].every(key=>value[key]===selected[key]);
 };
 if(analysisForm&&!matchesAnalysisReport(report))report=null;
 const setAnalysisRange=(range,{updateInputs=true,today=now()}={})=>{
  const filters=state.reportFilters;
  Object.assign(filters,range);
  if(updateInputs){
   for(const name of ['from','to','channel'])analysisForm.elements[name].value=filters[name];
   syncManualDateFilters(analysisForm);
  }
  paintAnalysisPeriods(today);
 };
 function syncAnalysisPeriod(){
  const today=now(),filters=state.reportFilters;
  const preset=analysisPeriodRange(filters.period,today,state.data?.marketplaceSales?.historyStart);
  if(preset&&(filters.from!==preset.from||filters.to!==preset.to)){
   setAnalysisRange(preset,{today,updateInputs:!analysisForm.contains(document.activeElement)});
  }else paintAnalysisPeriods(today);
 }
 async function readAnalysis(){
  const today=now(),filters=state.reportFilters,range=analysisRequestRange(today);
  const preset=analysisPeriodRange(filters.period,today,state.data?.marketplaceSales?.historyStart);
  if(preset&&range.from>today){
   const future=futureMonthReport(range,state.data.company,state.data.channels);
   return {...future,turnoverDisplayBasis:state.data.turnoverDisplayBasis,
    sensitiveVisibility:state.data.sensitiveVisibility,hideMarketplaceSalesCancellations:state.data.hideMarketplaceSalesCancellations,
    detailedTurnover:state.data.detailedTurnover};
  }
  const monthly=Boolean(preset&&filters.period!=='history');
  const data=await api('/analytics/report?'+new URLSearchParams({company:token.company,...range}));
  return monthly&&data.totals===null&&!salesPolicyActive(data)?{...data,totals:emptyMonthlyTotals}:data;
 }
 const received=receivedPaymentsDialog({getReport:()=>report,state,onSave:()=>refresh(true),onReportChanged:()=>display(),
  onMarketplaceChange:changePaymentChannel,current:valid});
 let paymentDayDialog;
 const error=message=>i18nHtml`${contentError(message)}<button class="btn" data-report-retry>Tekrar dene</button>`;
 const display=()=>{
  if(!valid()||!report)return;
  if(view==='analytics'){
   if(showingMap())return;
   syncWebSummary(report);
   productPage=productPageData(report.products,productPage).page;
   const result=root.querySelector('.report-result');
   result.dataset.reportHasContent='true';
   const expanded=result.querySelector('[data-manager-summary]')?.open;
   const stockExpanded=result.querySelector('[data-stock-insights]')?.open;
   paintContent(result,analysisResult(reportWithVisibility(),state.reportFilters.hidden,state));
   const details=result.querySelector('[data-manager-summary]');
   if(details&&expanded)details.open=true;
   manager?.paint();
   stockInsights?.(report,stockExpanded);
   if(!shopify)mountPriceVolume(result,state,report,()=>valid()&&!showingMap()&&matchesAnalysisReport(report));
   const downloads=analyticsActionsHost.querySelector('.report-downloads');
   if(!canExportAnalysis())downloads?.remove();
   else if(!downloads)analyticsActionsHost.insertAdjacentHTML('beforeend',analysisOutputActions());
  }
  if(view==='payments'){
   if(state.paymentDay&&(state.paymentDay<report.from||state.paymentDay>report.to))state.paymentDay='';
   paintContent(root,paymentCalendar(report,state.paymentDay||'',state.user.role==='admin',state.data?.company,upcomingPeriod,
    {...exportSelection,canExport:canExportUpcoming()}));
   received.refresh();
   paymentDayDialog?.refresh();
  }
  if(view==='connections'){
   const target=root.querySelector('.health-result');
   target.dataset.reportHasContent='true';
   const expanded=new Set([...target.querySelectorAll('[data-health-detail][open]')].map(el=>el.dataset.healthDetail));
   const selected=target.querySelector('[data-health-matrix-cell][aria-pressed="true"]')?.dataset.healthMatrixCell;
   const controls='summary,button,a';
   const focus=target.contains(document.activeElement)?[...target.querySelectorAll(controls)].indexOf(document.activeElement):-1;
   const identity=focus>=0?document.activeElement.outerHTML:null;
   if(paintContent(target,healthResult(report,'',{shopify,admin:state.user.role==='admin',section:root.dataset.healthSection}))){
    for(const el of target.querySelectorAll('[data-health-detail]'))el.open=expanded.has(el.dataset.healthDetail);
    if(selected)selectHealthMatrixCell(target,selected);
    const next=focus>=0?target.querySelectorAll(controls)[focus]:null;
    if(next&&next.outerHTML===identity)next.focus({preventScroll:true});
   }
  }
 };
 async function refresh(manual=false,selectedPeriod=upcomingPeriod){
  if(busy||!valid())return;
  if(view==='analytics')syncAnalysisPeriod();
  if(showingMap()){
   syncWebSummary(null);
   return map.refresh(mapRequestRange());
  }
  const seq=++revision;const target=view==='analytics'?root.querySelector('.report-result'):view==='connections'?root.querySelector('.health-result'):root;
  target.setAttribute('aria-busy','true');
  try{
   let data;
   if(view==='analytics')data=await readAnalysis();
   else if(view==='payments'){
    const {from,to}=workspaceRange(state);
    data=await api('/payments/calendar?'+new URLSearchParams({company:token.company,from,to,channel:webPaymentsSelected()?'all':paymentChannel,period:selectedPeriod}));
    data=paymentCalendarView(data,state.data?.company,paymentChannel);
   }
   else {
    const query='?company='+token.company;
    const [marketplaces,commerce]=await Promise.all([
     state.user.role==='admin'?api('/admin/connection-health'+query):api('/connection-health'+query),
     !shopify&&state.user.role==='admin'?api('/commerce/health'+query).catch(()=>({items:[]})):Promise.resolve(null)
    ]);
    data={...marketplaces,items:marketplaces.items.filter(item=>(String(item.channel).toLowerCase()==='shopify')===shopify),commerce};
   }
   if(!valid()||revision!==seq)return;
   report=data;if(data.periodView)upcomingPeriod=selectedPeriod?data.from:'';
   snapshot.save({report});display();
   if(manager)void manager.update(report,manual);
  }catch(e){
   if(valid()&&revision===seq&&view==='connections'&&report?.mainWarehouse)showHealthWarning();
   if(valid()&&revision===seq&&!report){
    report=null;analyticsActionsHost.querySelector('.report-downloads')?.remove();
    paintContent(target,error(e.message));
   }
   if(manual)throw e;
  }
  finally{if(valid()&&revision===seq){target.removeAttribute('aria-busy');scheduleHealthCheck();}}
 }
 async function changePaymentChannel(channel){
  if(shopify||view!=='payments'||changingPaymentChannel||!valid()||!report||channel===paymentChannel)return;
  if(channel!=='all'&&!paymentFilterChannels(report,state.data?.company).includes(channel))return;
  const previous=report;changingPaymentChannel=true;paymentChannel=channel;state.paymentDay='';
  try{await refresh(true);}
  catch(error){if(valid()){report=previous;paymentChannel=previous.channel||'all';display();toast(error.message);}}
  finally{changingPaymentChannel=false;}
 }
 root.reportRefresh=()=>{
  if(changingPaymentPeriod||root.matches('[aria-busy="true"]')||root.querySelector('.report-result[aria-busy="true"],.health-result[aria-busy="true"]'))return;
  return refresh();
 };
 root.pageRefresh=async()=>{if(busy)throw new Error(i18nT('Rapor dosyasının hazırlanmasını bekleyin.'));await refresh(true);};
 analysisForm?.addEventListener('submit',event=>{
  event.preventDefault();if(busy)return;
  productPage=1;
  const fields=Object.fromEntries(new FormData(analysisForm)),{from,to,period}=state.reportFilters;
  setAnalysisRange({...fields,hidden:[],period:fields.from===from&&fields.to===to?period:null},{updateInputs:false});
  refresh();
 });
 root.querySelector('.analysis-view-picker')?.addEventListener('click',event=>{
  const tab=event.target.closest('[data-analysis-view]');
  if(!tab||busy||!valid()||tab.getAttribute('aria-pressed')==='true')return;
  const selected=tab.dataset.analysisView;
  state.reportFilters.viewMode=selected;
  for(const button of root.querySelectorAll('[data-analysis-view]'))button.setAttribute('aria-pressed',String(button===tab));
  mapRoot.hidden=selected!=='map';
  root.querySelector('.report-result').hidden=selected==='map';
  if(selected==='map')analyticsActionsHost.querySelector('.report-downloads')?.remove();
  else{
   map.cancel();
   if(matchesAnalysisReport(report))display();
  }
  void refresh();
 });
 analysisToolbar?.addEventListener('click',event=>{
  const button=event.target.closest('[data-analysis-period]');
  if(!button||busy||!valid())return;
  const period=button.dataset.analysisPeriod,today=now(),range=analysisPeriodRange(period,today,state.data?.marketplaceSales?.historyStart);
  if(!range)return;
  productPage=1;setAnalysisRange({...range,period,hidden:[]},{today});
  [...analysisToolbar.querySelectorAll('[data-analysis-period]')].find(item=>item.dataset.analysisPeriod===period)?.focus({preventScroll:true});
  refresh();
 });
 root.querySelector('.report-filter [name=channel]')?.addEventListener('change',event=>event.target.form.requestSubmit());
 root.querySelector('.health-filter')?.addEventListener('submit',event=>{event.preventDefault();refresh();});
 root.querySelector('[name=search]')?.addEventListener('input',()=>{state.healthSearch=root.querySelector('[name=search]').value;display();});

 const upcomingFile=async (model,company,options)=>(await import('./upcoming-payment-export.js')).createUpcomingPaymentFile(model,company,options);
 const upcomingStatus=message=>{
  const area=root.querySelector('[data-upcoming-file-status]');
  if(valid()&&area)area.textContent=message;
 };
 async function downloadUpcomingPayment(model,company,excel=false){
  busy=true;root.exportBusy=true;
  upcomingStatus(i18nT('Rapor dosyası hazırlanıyor…'));
  try{
   const filename=upcomingPaymentFilename(model,company).replace(/\.pdf$/i,excel?'.xlsx':'.pdf');
   const destination=await prepareReportSave(filename);
   if(!exportUpcomingCurrent())return;
   if(destination==='cancelled'){upcomingStatus(downloadStatus(destination));return;}
   const file=excel?await (await import('./upcoming-payment-workbook.js')).createUpcomingPaymentWorkbookFile(model,company):await upcomingFile(model,company);
   if(exportUpcomingCurrent())recordFinance?.(file);
   upcomingStatus(downloadStatus(await saveReportFile(file.blob,file.filename,exportUpcomingCurrent,globalThis,destination,{browserDownload:true})));
  }catch(error){upcomingStatus(error.message);}finally{busy=false;root.exportBusy=false;}
 }
 
 const renderUpcoming=(focus,periodChanged=false)=>{
  const panel=root.querySelector('.upcoming-payments');
  if(!panel)return;
  const restorePosition=preserveTablePosition(root);
  const model=currentPaymentForecast(report,upcomingPeriod,exportSelection.selectedMonths);
  panel.outerHTML=upcomingPayments(report.upcoming,report.channel,report.marketplaces,state.data?.company,upcomingPeriod,
   {...exportSelection,canManage:state.user.role==='admin',canExport:canExportUpcoming(),model});
  const currentPanel=root.querySelector('.upcoming-payments');
  restorePosition();
  if(periodChanged){
   currentPanel.querySelector('table')?.classList.add('upcoming-period-changed');
  }
  if(focus)focus(currentPanel)?.focus({preventScroll:true});
 };
 root.addEventListener('change',async event=>{
  if(event.target.matches('[data-upcoming-market-selection]')&&report?.upcoming&&exportSelection.editing&&valid()&&canExportUpcoming()&&!busy){
   const market=event.target.value;
   if(event.target.checked)exportSelection.excluded.delete(market);
   else exportSelection.excluded.add(market);
   renderUpcoming(panel=>[...panel.querySelectorAll('[data-upcoming-market-selection]')].find(input=>input.value===market));
   return;
  }
  if(event.target.matches('[data-payment-marketplace]')){
   const filter=event.target;filter.disabled=true;
   await changePaymentChannel(filter.value);
   if(filter.isConnected){filter.value=report?.channel||'all';filter.disabled=false;}
  }
  if(event.target.matches('[data-chart-channel]')&&report){state.reportFilters.hidden=[...root.querySelectorAll('[data-chart-channel]:not(:checked)')].map(el=>el.dataset.chartChannel);root.querySelector('[data-chart]').innerHTML=salesChart(report.series,state.reportFilters.hidden);}
 });
 if(view==='connections'&&state.user.role==='admin')bindHealthActions(root,state,{current:valid,refresh,refreshCommerce:async()=>{
  const commerce=await api('/commerce/health?'+new URLSearchParams({company:token.company}));
  if(!valid()||!report)return null;
  report={...report,commerce};snapshot.save({report});display();
  return commerce;
 }});
 const handleAction=async event=>{
  const inspect=event.target.closest('[data-warehouse-card],[data-warehouse-account]');
  if(inspect&&valid()&&view==='connections'&&state.user.role==='admin'&&report?.mainWarehouse){
   const account=inspect.hasAttribute('data-warehouse-account');
   if(account)root.querySelector('[data-health-section-button="accounting"]')?.click();
   const destination=account?root.querySelector('[data-health-section-panel="accounting"],.commerce-health-card'):
    [...root.querySelectorAll('[data-health-order-channel]')].find(el=>el.dataset.healthOrderChannel===inspect.dataset.warehouseCard)?.closest('.health-card');
   if(destination){
    destination.tabIndex=-1;
    destination.focus({preventScroll:true});
    destination.scrollIntoView({block:'start',behavior:'instant'});
   }
   return;
  }
  const catalogNotices=event.target.closest('[data-catalog-notice]');
  if(catalogNotices&&view==='connections'&&valid()){openCatalogNotices(catalogNotices);return;}
  const healthCell=event.target.closest('[data-health-matrix-cell]');
  if(healthCell&&view==='connections'&&valid()){
   selectHealthMatrixCell(root,healthCell.dataset.healthMatrixCell,{reveal:true});
   return;
  }
  const notice=event.target.closest('[data-health-notice]');
  if(notice&&view==='connections'&&valid()){
   const template=notice.nextElementSibling;
   if(template?.matches('template[data-health-notice-title]')){
    openDialog(template.dataset.healthNoticeTitle,template.innerHTML,{className:'connection-control-dialog'});
   }
   return;
  }
  const healthSection=event.target.closest('[data-health-section-button]');
  if(healthSection&&valid()){selectHealthSection(root,healthSection.dataset.healthSectionButton);return;}
  if(changingPaymentChannel||changingPaymentPeriod)return;
  if(view==='payments'&&webPaymentsSelected()&&!event.target.closest('[data-upcoming-page],[data-report-retry]'))return;
  if(event.target.closest('[data-awaiting-payments]')&&view==='payments'&&report&&!busy&&valid()){
   received.openNotice('awaiting');return;
  }
  if(event.target.closest('[data-paid-payments],[data-pending-payments]')&&view==='payments'&&report&&!busy){
   received.openNotice(event.target.closest('[data-pending-payments]')?'reported':'received');return;
  }
  const button=event.target.closest('button');if(!button||button.disabled||busy)return;
  if(button.hasAttribute('data-product-page')&&view==='analytics'&&report){
   productPage=productPageData(report.products,button.dataset.productPage).page;
   const panel=root.querySelector('[data-report-products]');
   const visible=reportWithVisibility();
   panel.innerHTML=reportProducts(report.products,{report:visible});
   panel.querySelector('[aria-current="page"]')?.focus({preventScroll:true});
   scrollTableStart(panel,'.report-table-scroll');
   return;
  }
  if(button.hasAttribute('data-report-retry'))refresh();
  if(button.hasAttribute('data-payment-notice')&&view==='payments'&&report&&state.user.role==='admin'&&valid()){
   received.openNotice();return;
  }
  if(button.hasAttribute('data-upcoming-edit')&&view==='payments'&&report?.upcoming&&valid()&&canExportUpcoming()){
   exportSelection.editing=!exportSelection.editing;
   if(exportSelection.editing)exportSelection.excluded.clear();
   renderUpcoming(panel=>panel.querySelector('[data-upcoming-edit]'));
   return;
  }
  if(button.matches('[data-upcoming-period-picker],[data-upcoming-period-clear]')&&view==='payments'&&report?.upcoming&&valid()){
   const apply=months=>{
    if(!valid())return;
    exportSelection.selectedMonths=months;
    renderUpcoming(panel=>panel.querySelector('[data-upcoming-period-picker], [data-upcoming-period-clear]'),true);
    scrollTableStart(root,'.upcoming-payments-table-frame');
   };
   if(button.hasAttribute('data-upcoming-period-clear'))apply([]);
   else openUpcomingPeriodPicker({
    months:upcomingPaymentModel(report.upcoming,report.channel,report.marketplaces,upcomingPeriod).months,
    selectedMonths:exportSelection.selectedMonths,current:valid,onApply:apply,
   });
   return;
  }
  if(button.hasAttribute('data-upcoming-page')&&view==='payments'&&report?.upcoming&&valid()){
   const model=upcomingPaymentModel(report.upcoming,report.channel,report.marketplaces,upcomingPeriod);
   const index=Number(button.dataset.upcomingPage),page=model.periods[index];
   if(!page||index===model.page-1)return;
   changingPaymentPeriod=true;
   button.disabled=true;
   try{
    await refresh(true,index===0?'':page.start);
    root.querySelector('[data-upcoming-page][aria-current="page"]')?.focus({preventScroll:true});
    scrollTableStart(root,'.upcoming-payments-table-frame');
   }catch(error){if(valid())toast(error.message);}
   finally{changingPaymentPeriod=false;if(button.isConnected)button.disabled=false;}
   return;
  }
  if(button.hasAttribute('data-upcoming-review')&&view==='payments'&&state.user.role==='admin'&&valid()){
   const change=report?.upcoming?.pendingChanges?.find(item=>item.key===button.dataset.upcomingReview);
   const company=state.data?.company;
   if(!change||Number(company?.id)!==Number(token.company))return;
   button.disabled=true;
   try{await reviewUpcomingPayout(change,{company,current:valid,onSave:()=>refresh(true)});}
   finally{button.disabled=false;}
   return;
  }
  if(button.hasAttribute('data-upcoming-manual')&&view==='payments'&&state.user.role==='admin'&&valid()){
   const {manualChannels=[],sourceWarnings}=report?.upcoming||{};
   openUpcomingPaymentEntry({company:token.company,channels:manualChannels,warnings:sourceWarnings,current:valid,
    onSave:({expectedDate,channel})=>{
     if(paymentChannel!=='all'&&paymentChannel!==channel)paymentChannel='all';
     return refresh(true,expectedDate);
    }});
   return;
  }
  if(button.hasAttribute('data-upcoming-approve')&&view==='payments'&&state.user.role==='admin'&&valid()){
   const upcoming=report?.upcoming,item=upcoming?.periodItems?.find(entry=>String(entry.id)===button.dataset.upcomingApprove);
   if(item)openUpcomingPaymentReceipt(item,{state,record:upcoming.manualRecords?.find(entry=>entry.id===item.id),current:valid,onSave:()=>refresh(true)});
   return;
  }
  if(button.hasAttribute('data-upcoming-record')&&view==='payments'&&state.user.role==='admin'&&valid()){
   const upcoming=report?.upcoming;
   const item=upcoming?.periodItems?.find(entry=>String(entry.id)===button.dataset.upcomingRecord);
   if(!item)return;
   const remove=button.hasAttribute('data-upcoming-remove');
   const record=['manual','received'].includes(item.source)?upcoming.manualRecords?.find(entry=>entry.id===(item.recordId??item.id)):null;
   const onSave=()=>refresh(true);
   if(record&&!remove)manualPaymentForm(record,state,onSave,{availableChannels:upcoming.manualChannels,warnings:upcoming.sourceWarnings});
   else openUpcomingPaymentAdjustment(item,{company:token.company,today:upcoming.today,remove,current:valid,onSave,record});
   return;
  }
  if(button.matches('[data-upcoming-share],[data-upcoming-download],[data-upcoming-print],[data-upcoming-excel]')
     &&view==='payments'&&canExportUpcoming()&&report?.upcoming&&valid()){
   const company=state.data?.company;
   const model=upcomingPaymentModel(report.upcoming,report.channel,report.marketplaces,upcomingPeriod,exportSelection.excluded,exportSelection.selectedMonths);
   if(!model.dates.length)return;
   if(Number(company?.id)!==Number(token.company)){
    upcomingStatus(i18nT('Rapor firması belirlenemedi. Sayfayı yenileyin.'));
    return;
   }
   if(button.hasAttribute('data-upcoming-share'))openUpcomingPaymentShare({model,company,current:exportUpcomingCurrent,onFileReady:recordFinance});
   else if(button.hasAttribute('data-upcoming-print'))openDocumentPrint({current:exportUpcomingCurrent,createFile:async()=>{
    const file=await upcomingFile(model,company,{printLayout:true});
    if(exportUpcomingCurrent())recordFinance?.({blob:file.archiveBlob,filename:file.filename});
    return file;
   }});
   else await downloadUpcomingPayment(model,company,button.hasAttribute('data-upcoming-excel'));
   return;
  }
  if(button.hasAttribute('data-calendar-payment-selection')&&view==='payments'&&report)received.open('calendar');
  if(button.hasAttribute('data-payment-day')){
   const day=button.dataset.paymentDay;
   if(!day){state.paymentDay='';display();}
   else if(report)paymentDayDialog=openPaymentDay({day,report,getReport:()=>report,state,onSave:()=>refresh(true),current:valid,
    onPaymentNotice:back=>received.openNotice('reported',back)});
  }
  if(button.hasAttribute('data-health-page')){state.healthPage=Number(button.dataset.healthPage);refresh();}
  if(button.dataset.paymentDetail&&report){const record=[...report.items,...(report.undatedItems||[]),...(report.archivedItems||[])].find(p=>p.id===Number(button.dataset.paymentDetail));if(record)openPaymentDetail(record,{state,onSave:refresh,current:valid});}
  if(button.dataset.calendarEdit&&state.user.role==='admin'&&report){const record=[...report.items,...(report.undatedItems||[])].find(p=>p.id===Number(button.dataset.calendarEdit));if(record)recordForm('payments',record,state,refresh);}
  if(button.dataset.calendarReceipt&&state.user.role==='admin'&&report){const record=[...report.items,...(report.undatedItems||[])].find(p=>p.id===Number(button.dataset.calendarReceipt)&&!p.integration);if(record)paymentReceiptForm(record,state,refresh);}
  if(view==='analytics'&&button.matches('[data-report-print],[data-report-share],[data-export]')&&matchesAnalysisReport(report)&&canExportAnalysis()){
   const snapshot=reportWithVisibility();
   const visibility=JSON.stringify(snapshot.sensitiveVisibility);
   const current=()=>canExportAnalysis()&&matchesAnalysisReport(snapshot)&&report&&JSON.stringify(reportWithVisibility().sensitiveVisibility)===visibility;
   const createFile=async()=> (await import('./report-export.js')).createReportFile(snapshot,'pdf');
   if(button.hasAttribute('data-report-print')){
    openDocumentPrint({current,createFile:async()=>{
     const file=await createFile();if(current())recordFinance?.(file);return file;
    }});
    return;
   }
   if(button.hasAttribute('data-report-share')){
    openPreparedPdfShare({title:i18nT('Raporu paylaş'),description:i18nT('Seçili dönemin PDF raporu hazırlanıyor.'),current,createFile,onFileReady:recordFinance});
    return;
   }
   busy=true;root.exportBusy=true;const status=root.querySelector('.report-export-status');
   const controls=[...root.querySelectorAll('button,[type=checkbox]'),...(actionHost?.querySelectorAll('button')||[])].map(element=>({element,disabled:element.disabled}));
   controls.forEach(({element})=>element.disabled=true);status.textContent=i18nT('Rapor dosyası hazırlanıyor…');
   try{const {downloadReport}=await import('./report-export.js');const result=await downloadReport(snapshot,button.dataset.export,current,recordFinance);if(current())status.textContent=downloadStatus(result);}
   catch(e){if(valid())status.textContent=i18nT('Rapor hazırlanamadı: ')+e.message;}
   finally{busy=false;root.exportBusy=false;if(valid())controls.forEach(({element,disabled})=>{if(element.isConnected)element.disabled=disabled;});}
  }
 };
 root.addEventListener('click',handleAction);
 actionHost?.addEventListener('click',handleAction);
 display();void refresh();
}

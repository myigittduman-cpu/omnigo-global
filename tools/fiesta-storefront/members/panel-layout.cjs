'use strict';
const assert = require('node:assert/strict');

function fragment(text,start,end){
  const from=text.indexOf(start),to=text.indexOf(end,from+start.length);
  assert(from>=0&&to>from,'Missing panel block '+start);
  return text.slice(from,to);
}

// Share one navigation controller across the dashboard, reports, orders and editor.
function installPanel({files,change,once}){
  change('website-management.js',source=>{
    const navigation=fragment(source,'function attachNavigation(','function actionIcon(');
    const markup=fragment(source,' const links=menu.map',' const status=data.publishedVersion?');
    const events=fragment(source,' const groups=[...root.querySelectorAll(\'aside details\')]',' const main=root.querySelector');
    const shell=files.get('panel-shell.js').toString('utf8');
    const controller=once(navigation,
      "document.body.classList.toggle('fa-content-admin',!!selected);",
      "document.body.classList.add('fa-content-admin');");
    let output=once(shell,'/* navigation controller */',controller);
    output=once(output,'/* menu markup */',markup);
    output=once(output,'/* menu events */',events);
    files.set('panel-shell.js',Buffer.from(output));
    let main=once(source,navigation,'');
    main=once(main,markup,' const links=panelLinks(menu,section);\n');
    main=once(main,events,' const choose=enablePanel({root,menu,menuSearch,hub,brand,site,company,section,scope,data,session,orders});\n');
    main=main.replaceAll('selectSection(target.section||((target.report||target.sales)',
      "selectSection(target.section||(target.audit&&menu.flatMap(g=>g.sections).find(s=>s.key==='1-0'))||((target.report||target.sales)");
    return "import {panelLinks,enablePanel} from './panel-shell.js';\n"+main;
  });
  change('website-orders.js',s=>once(s,"go.textContent='← Geri';","go.textContent='← Geri';\n  document.querySelector('.fa-operation').prepend(go);"));
  change('website-builder.js',s=>once(once(s,'function installEditorLinks(){',
    'let refreshPanel;\nfunction installEditorLinks(){'),
    '  areaName=tab;','  areaName=tab;\n  refreshPanel?.();'));
  for(const name of ['website-builder.css','website-passage-v1.css']){
    change(name,s=>s.replace(/(\.web-builder(?:\:has\(|\s+>\s*|\s+))aside\b/g,'$1[data-builder-fields]'));
  }
}

function panelDocuments(worker,app,once){
  const prefix='adminDocuments=';
  const raw=fragment(worker,prefix,';\n').slice(prefix.length);
  const docs=JSON.parse(raw);
  const main=docs['website-management.html'];
  const header=fragment(main,'<header>','</header>')+'</header>';
  const head=header.replace('<header>','<header class="og-head">');
  for(const name of ['website-orders.html','website-returns.html','website-builder.html']){
    const builder=name==='website-builder.html';
    let page=once(docs[name],'</head>','<link rel="stylesheet" href="/'+app+'website-management.css"></head>');
    page=once(page,'<body>','<body class="og-console fa-content-admin fa-operation-page">'+head+
      '<main data-management-main><div class="shop-workspace"><aside aria-label="Mağaza işlemleri"><input type="search" aria-label="Menüde ara"></aside>'+
      '<section class="shop-body"><div class="fa-operation">');
    page=once(page,'<main class="web-','<div class="web-');
    page=once(page,'</main>','</div></div></section></div></main>');
    if(builder){
      page=once(once(page,'<aside data-builder-fields>','<div data-builder-fields>'),'</aside><section class="web-builder-preview"','</div><section class="web-builder-preview"');
    }
    docs[name]=page;
  }
  return once(worker,prefix+raw,prefix+JSON.stringify(docs));
}
module.exports={installPanel,panelDocuments};

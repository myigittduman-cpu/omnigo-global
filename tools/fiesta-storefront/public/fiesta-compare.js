import {escapeWebsite as escape, websiteMoney} from './website-format.js';

const missing = 'Belirtilmemiş';
const normalize = value => String(value ?? '').trim().replace(/\s+/g, ' ').toLocaleLowerCase('tr');
const isGroup = line => /^(teknik (özellikler|detaylar)|ürün özellikleri):?$/iu.test(normalize(line));
const labelKey = label => normalize(label).replaceAll('ı', 'i');
const price = item => item.priceCents > 0 ? websiteMoney(item.priceCents) : 'Fiyat için bilgi alın';

function brand(model, item) {
  const title = normalize(item.title).replace(/^[a-z]{0,5}\d{4,}\s*[-–—]\s*/, '');
  const brands = model.shop.brands || [];
  return (brands.find(b => b.id === item.brandId) ||
    brands.find(b => title.startsWith(normalize(b.name) + ' ')))?.name || missing;
}

// Pair only explicit labels. Keep free text and all repeated values on their own side.
function attributes(item) {
  const named = new Map(), notes = new Set();
  for (const source of [item.description, item.specifications]) {
    for (const raw of String(source ?? '').split(/[\r\n]+/)) {
      const line = raw.trim();
      if (!line || isGroup(line)) continue;
      const parts = /^([^:]{1,60}):\s*(.+)$/u.exec(line);
      if (!parts || !parts[2].trim() || !/\p{L}/u.test(parts[1]) || /^(https?|tel)$/i.test(parts[1])) {
        notes.add(line);
        continue;
      }
      const label = parts[1].trim(), key = labelKey(label);
      if (!named.has(key)) named.set(key, {label, values: new Set()});
      named.get(key).values.add(parts[2].trim());
    }
  }
  return {named, notes};
}
function list(values) {
  if (!values?.size) return escape(missing);
  const entries = Array.from(values, escape);
  return entries.length === 1 ? entries[0] : '<ul>' + entries.map(v => '<li>' + v + '</li>').join('') + '</ul>';
}

export function comparisonRows(model, items) {
  const specs = items.map(attributes);
  const category = item => model.shop.categories.find(c => c.id === item.categoryId)?.label || missing;
  const stock = item => {
    const value = model.data.stockFlags?.[item.key];
    return value === true ? 'Stokta' : value === false ? 'Stokta yok' : missing;
  };
  const rows = [];
  function row(id, label, render) {
    const tag = 'fa-match-' + id;
    rows.push(`<tr><th colspan="2" id="${tag}">${escape(label)}</th></tr>
      <tr data-field="${id}">${items.map((item, i) =>
        `<td headers="fa-side-${i} ${tag}">${render(item, i)}</td>`).join('')}</tr>`);
  }
  row('price', 'Satış fiyatı', p => escape(price(p)));
  row('stock', 'Stok durumu', p => escape(stock(p)));
  row('brand', 'Marka', p => escape(brand(model, p)));
  row('category', 'Kategori', p => escape(category(p)));
  row('sku', 'Ürün kodu', p => escape(p.sku?.trim() || missing));
  const labels = new Map();
  for (const {named} of specs) for (const [key, field] of named) {
    if (!labels.has(key)) labels.set(key, field.label);
  }
  let index = 0;
  for (const [key, label] of labels) {
    row('detail-' + index++, label, (_, i) => list(specs[i].named.get(key)?.values));
  }
  if (!labels.size || specs.some(spec => spec.notes.size)) {
    row('notes', labels.size ? 'Diğer özellikler' : 'Ürün özellikleri', (_, i) => list(specs[i].notes));
  }
  return rows.join('');
}

const side = (state, items) => state.replacing && items.some(p => p.key === state.replacing)
  ? items.findIndex(p => p.key === state.replacing) : items.length;
const chosen = (model, state) => Array.from(state.compare.keys(), k => model.items.get(k)).filter(Boolean).slice(0, 2);
const batch = 12;

export function suggestions(model, state, helpers, query = '', limit = batch) {
  const selected = chosen(model, state);
  const neighbor = selected[1 - side(state, selected)];
  const options = model.products.filter(p => !state.compare.has(p.key) && helpers.match(p, query));
  const preferred = p => neighbor?.categoryId && p.categoryId === neighbor.categoryId;
  const ordered = !neighbor?.categoryId ? options :
    [...options.filter(preferred), ...options.filter(p => !preferred(p))];
  if (!ordered.length) return '<p>Uygun ürün bulunamadı.</p>';
  const result = ordered.slice(0, limit).map(p => `<button type="button" data-match-pick="${escape(p.key)}">
    ${helpers.photo(model, p)}<span>${escape(p.title)}<small>${escape([p.sku, price(p)].filter(Boolean).join(' · '))}</small></span>
    ${helpers.icon('next')}</button>`).join('');
  return result + (ordered.length > limit ? `<button type="button" data-match-more="${limit + batch}">Daha fazla göster</button>` : '');
}

function picker(model, state, helpers, replace) {
  const title = state.compare.size ? 'Karşılaştırılacak ürünü seçin' : 'İlk ürünü seçin';
  return `<div class="fa-picker"><div><label for="fa-model-query">${title}</label>
    ${replace ? '<button type="button" data-match-cancel>Vazgeç</button>' : ''}</div>
    <input id="fa-model-query" type="search" autocomplete="off" maxlength="100" placeholder="Ürün adı veya kodu" aria-controls="fa-matches">
    <div id="fa-matches">${suggestions(model, state, helpers)}</div></div>`;
}
function choice(model, p, helpers) {
  const key = escape(p.key), href = '#product/' + encodeURIComponent(p.key);
  return `<div class="fa-choice" data-model="${key}">
    <a href="${href}"><span class="fa-cover">${helpers.photo(model, p, true)}</span>
    <strong>${helpers.titleText(model, p)}</strong></a>
    <b>${escape(price(p))}</b>
    <div><button type="button" data-replace="${key}">Değiştir</button>
    <button type="button" data-clear="${key}">Kaldır</button></div></div>`;
}

export function comparison(model, state, helpers) {
  const products = chosen(model, state), slot = side(state, products);
  const complete = slot === 2;
  const cells = [0, 1].map(i => i === slot ? picker(model, state, helpers, !!products[i])
    : products[i] ? choice(model, products[i], helpers)
    : `<div class="fa-slot">${helpers.icon('compare')}<span>İkinci ürün</span></div>`);
  const top = cells.map((cell, i) => `<th id="fa-side-${i}" scope="col">${cell}</th>`).join('');
  const operations = complete ? `<tfoot><tr>${products.map(p => `<td>${helpers.addButton(p, 'gold')}</td>`).join('')}</tr></tfoot>` : '';
  return `<section class="wrap fa-match"><div class="fa-match-title"><h1>Ürün karşılaştırma</h1>
    <a href="#catalog">Tüm ürünler ${helpers.icon('arrow')}</a></div>
    <table aria-label="Ürün karşılaştırma"><thead><tr>${top}</tr></thead>
    ${complete ? '<tbody>' + comparisonRows(model, products) + '</tbody>' : ''}${operations}</table></section>`;
}

// A card always starts a fresh pair. Editing a slot keeps the other product in place.
export function chooseProduct(model, state, key, start = false) {
  if (!model.items.has(key) || (!start && state.compare.has(key))) return false;
  const items = start ? [] : chosen(model, state);
  const slot = start ? 0 : side(state, items);
  if (slot > 1) return false;
  items[slot] = model.items.get(key);
  state.compare = new Map(items.map(item => [item.key, 1]));
  state.replacing = null;
  return true;
}

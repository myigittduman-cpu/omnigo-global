import {motionReduced} from './motion.js';

const logoSelector = '.login-visual > img, #omnigoWelcome .omnigo-welcome-logo > img, .transition-logo > img:not(.web-update-logo-frame)';

const mobileLogoSelector = '.topbar .mobile-brand > img, .topbar .entry-logo-frame > img';
const companyEntrySelector = '.entry-symbol-mark > img';

export function bindEntryLogoMotion(app, {mobileQuery} = {}) {
 const doc = app.ownerDocument;
 const root = doc.documentElement;
 const media = [matchMedia('(prefers-reduced-motion: reduce)'), matchMedia('(forced-colors: active)')];
 const mobile = mobileQuery && matchMedia(mobileQuery);
 const logos = new Map();
 const resumeAngle=Number(doc.querySelector('.web-update-logo-frame')?.dataset.angle);
 let frame = 0, lastPaint = 0, angle = Number.isFinite(resumeAngle)?resumeAngle:12, loadRenderer;
 const paint = logo => {
  logo.paint(angle);
  logo.canvas.entryGlobeAngle=angle;
 };

 const canAnimate = logo => logo.visible && logo.image.naturalWidth > 0 && logo.image.isConnected &&
  !logo.image.closest('dialog.mandatory-update-dialog[data-desktop-update]') &&
  (!app.inert || !app.contains(logo.image)) && !doc.hidden && !motionReduced(root) && !media[1].matches;

 function update() {
  const active = [...logos.values()].filter(canAnimate);
  for (const logo of logos.values()) logo.canvas.hidden = !logo.paint || !active.includes(logo);
  if (!active.length) {
   if (frame) cancelAnimationFrame(frame);
   frame = lastPaint = 0;
   return;
  }
  loadRenderer ??= import('./workspace-globe.js').then(({createWorkspaceGlobe}) => createWorkspaceGlobe).catch(() => null);
  void loadRenderer.then(create => {
   if (!create) return;
   for (const logo of active.filter(canAnimate)) {
    if (!logo.paint) {
     logo.paint = create(logo.canvas);
     if (logo.paint) {
      paint(logo);
      logo.image.parentElement.querySelector('.web-update-logo-frame')?.remove();
     }
    }
    logo.canvas.hidden = !logo.paint;
   }
   if (!frame && [...logos.values()].some(logo => logo.paint && canAnimate(logo))) frame = requestAnimationFrame(animate);
  });
 }

 function animate(now) {
  frame = 0;
  const active = [...logos.values()].filter(logo => logo.paint && canAnimate(logo));
  if (!active.length) { lastPaint = 0; return; }
  if (!lastPaint || now - lastPaint >= 40) {
   angle = (angle + Math.min(100, now - (lastPaint || now)) * .015) % 360;
   for (const logo of active) paint(logo);
   lastPaint = now;
  }
  frame = requestAnimationFrame(animate);
 }

 const visibility = new IntersectionObserver(entries => {
  for (const entry of entries) {
   const logo = logos.get(entry.target);
   if (logo) logo.visible = entry.isIntersecting && entry.intersectionRect.width > 0 && entry.intersectionRect.height > 0;
  }
  update();
 });
 function refresh() {
  const web = !window.__TAURI_INTERNALS__ && !window.__OMNIGO_DESKTOP__ && !/OmnigoAndroid\//.test(navigator.userAgent);
  const selectors = [logoSelector];
  if (mobile?.matches) selectors.push(mobileLogoSelector);
  if (web || mobile?.matches) selectors.push(companyEntrySelector);
  const selector = selectors.join(', ');
  for (const [image, logo] of logos) {
   if (image.isConnected && image.matches(selector)) continue;
   logo.canvas.remove();
   if (logo.frame?.isConnected) logo.frame.replaceWith(image);
   visibility.unobserve(image);
   image.removeEventListener('load', update);
   logos.delete(image);
  }
  for (const image of doc.querySelectorAll(selector)) {
   if (logos.has(image)) continue;
   const canvas = doc.createElement('canvas');
   canvas.className = 'entry-logo-globe';
   canvas.width = 480;
   canvas.height = 270;
   canvas.hidden = true;
   canvas.setAttribute('aria-hidden', 'true');
   let frame;
   if (image.parentElement.matches('.mobile-brand')) {
    frame = doc.createElement('span');
    frame.className = 'entry-logo-frame';
    image.before(frame);
    frame.append(image);
   }
   image.after(canvas);
   logos.set(image, {image, canvas, frame, visible: false});
   image.addEventListener('load', update);
   visibility.observe(image);
  }
  update();
 }

 const markup = new MutationObserver(refresh);
 markup.observe(doc.body, {childList: true});
 markup.observe(app, {childList: true});
 new MutationObserver(update).observe(root, {attributes: true, attributeFilter: ['data-reduced-motion']});
 doc.addEventListener('visibilitychange', update);
 window.addEventListener('omnigo-welcome-complete', update, {once: true});
 for (const query of media) query.addEventListener('change', update);
 mobile?.addEventListener('change', refresh);
 refresh();
}

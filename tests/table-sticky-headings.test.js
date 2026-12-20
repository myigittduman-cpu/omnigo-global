import test from 'node:test';
import assert from 'node:assert/strict';
import {observeTableHeadings} from '../public/table-sticky-headings.js';

function fixture({clip=true,timeline=true}={}){
 const body={},events=new Map();
 let pending,resize,intersect;
 class Observer{observe(){} unobserve(){} disconnect(){}}
 const view={
  innerHeight:700,scrollY:0,
  CSS:{supports:query=>query==='overflow: clip'?clip:timeline},
  ResizeObserver:class extends Observer{constructor(cb){super();resize=cb;}},
  IntersectionObserver:class extends Observer{constructor(cb){super();intersect=cb;}},
  MutationObserver:Observer,
  requestAnimationFrame(cb){pending=cb;return 1;},cancelAnimationFrame(){pending=null;},
  addEventListener:(key,fn)=>events.set(key,fn),removeEventListener:key=>events.delete(key),
  getComputedStyle(el){
   const overflow=el.attrs.has('data-portal-table-fits')?'clip':'auto';
   return {display:'block',overflowX:overflow,overflowY:overflow};
  }
 };
 function element(parentElement,height){
  const attrs=new Set(),style=new Map();
  style.setProperty=style.set.bind(style);style.removeProperty=style.delete.bind(style);
  return {parentElement,attrs,style,clientTop:0,scrollTop:0,scrollLeft:0,clientWidth:800,scrollWidth:800,offsetWidth:800,
   clientHeight:height,scrollHeight:height,offsetHeight:height,
   classList:{contains:name=>name==='corporate-table-viewport'},closest:()=>null,
   getBoundingClientRect:()=>({top:0,height,bottom:height}),
   setAttribute:key=>attrs.add(key),removeAttribute:key=>attrs.delete(key),
   toggleAttribute:(key,value)=>value?attrs.add(key):attrs.delete(key)};
 }
 const dialog=element(body,350),frame=element(dialog,900),table=element(frame,900),head=element(table,60);
 dialog.scrollHeight=1250;
 head.rows=[{}];
 const root={ownerDocument:{body,defaultView:view},querySelectorAll:()=>[head]};
 const flush=()=>{const cb=pending;pending=null;cb?.();};
 const dispose=observeTableHeadings(root);
 flush();intersect([{target:table,isIntersecting:true}]);flush();
 return {dialog,frame,table,head,dispose,resize(){resize();flush();},scroll(){events.get('scroll')();return Boolean(pending);}};
}

test('a fitting wrapper lets the outer page pin the header without per-scroll writes',()=>{
 const {frame,head,scroll,dispose}=fixture();
 assert.ok(frame.attrs.has('data-portal-table-fits'));
 assert.ok(head.attrs.has('data-portal-table-head-native'));
 assert.equal(scroll(),false);
 dispose();
 assert.equal(frame.attrs.size,0);
 assert.equal(head.attrs.size,0);
});

test('real horizontal overflow regains its own scrolling and switches back on resize',()=>{
 const {dialog,frame,table,head,resize,dispose}=fixture();
 frame.scrollWidth=table.offsetWidth=1300;frame.scrollLeft=175;
 resize();
 assert.equal(frame.attrs.size,0);
 assert.equal(frame.scrollLeft,175);
 assert.ok(head.attrs.has('data-portal-table-head-timeline'));
 assert.ok(dialog.attrs.has('data-portal-table-scroll'));
 frame.scrollWidth=table.offsetWidth=800;
 resize();
 assert.ok(head.attrs.has('data-portal-table-head-native'));
 assert.equal(head.attrs.has('data-portal-table-head-timeline'),false);
 assert.equal(dialog.attrs.size,0);
 dispose();
});

test('a bounded inner list remains scrollable and owns its sticky heading',()=>{
 const {frame,head,resize,dispose}=fixture();
 frame.clientHeight=260;
 resize();
 assert.equal(frame.attrs.size,0);
 assert.ok(head.attrs.has('data-portal-table-head-native'));
 dispose();
});

test('a browser without clip and scroll timelines retains the fallback',()=>{
 const {frame,head,scroll,dispose}=fixture({clip:false,timeline:false});
 assert.equal(frame.attrs.size,0);
 assert.equal(head.attrs.has('data-portal-table-head-native'),false);
 assert.ok(scroll());
 dispose();
});

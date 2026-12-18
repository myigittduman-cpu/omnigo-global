import {preserveTablePosition} from './table-page-scroll.js';
const painted=new WeakMap();
/** Retain identical live views and the current scroll lane; never clone a form. */
export function paintContent(target,markup){
 if(!target)return false;
 const previous=painted.get(target);
 if(previous?.markup===markup&&previous.firstChild===target.firstChild)return false;
 const restore=preserveTablePosition(target);
 target.innerHTML=markup;
 painted.set(target,{markup,firstChild:target.firstChild});
 restore();
 return true;
}

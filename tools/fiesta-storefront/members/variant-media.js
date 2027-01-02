// Read original sets once. A chain A -> B -> C must never put A's media on C.
export function applyVariantMedia(items,media,variants,rules){
  if(!rules)return;
  const images=new Map();
  for(const [id,p] of items){
    const full=p.large||media[p.imageKey];
    images.set(id,{full,extra:[...(p.additional||[]),...(p.galleryKeys||[]).map(k=>media[k])].filter(Boolean)});
    if(rules.resolution==='original'&&full)p.cover=full;
  }
  for(const variant of variants||[]){
    const a=variant.product,b=variant.related;
    if(a===b||!items.has(a)||!items.has(b))continue;
    const parent=images.get(a),child=images.get(b);
    const attach=(key,arr)=>{
      const p=items.get(key);
      const extras=new Set([...(p.additional||[]),...arr.filter(Boolean)]);
      extras.delete(images.get(key).full);
      p.additional=[...extras];
    };
    if(rules.childToParent==='on')attach(a,[child.full,...child.extra]);
    if(rules.parentToChild==='on')attach(b,parent.extra);
    if(rules.parentCover==='on')attach(b,[parent.full]);
  }
}

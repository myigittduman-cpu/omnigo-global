export function downloadStockContent(sku,descriptions){
 const doc=document.implementation.createDocument('','omniProduct');
 doc.documentElement.setAttribute('sku',sku);
 descriptions.forEach((value,index)=>{
  const node=doc.createElement('description');node.setAttribute('index',String(index));node.textContent=value;
  doc.documentElement.append(node);
 });
 const url=URL.createObjectURL(new Blob([new XMLSerializer().serializeToString(doc)],{type:'application/xml;charset=utf-8'}));
 const link=document.createElement('a');link.href=url;link.download='urun-aciklamalari.xml';link.click();
 setTimeout(()=>URL.revokeObjectURL(url),1000);
}

export async function readStockContentXml(file,sku){
 if(file.size>350000)throw new Error('XML dosyası en fazla 350 KB olabilir.');
 const source=await file.text();
 if(/<!DOCTYPE|<!ENTITY/i.test(source))throw new Error('XML belge türü ve dış kaynak tanımları desteklenmez.');
 const tree=new DOMParser().parseFromString(source,'application/xml');
 const root=tree.documentElement;
 if(tree.querySelector('parsererror')||root.localName!=='omniProduct'||root.namespaceURI||root.getAttribute('sku')!==sku)throw new Error('Bu XML dosyası seçili stok koduna ait değil.');
 const items=[...root.children];
 if(items.length!==6||items.some((item,index)=>item.localName!=='description'||item.namespaceURI||item.getAttribute('index')!==String(index)||item.children.length||item.textContent.length>8000))throw new Error('XML dosyasındaki açıklama alanlarını kontrol edin.');
 return items.map(item=>item.textContent);
}

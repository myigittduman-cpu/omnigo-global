import {user} from './data.js';

// Conversations live only in this tab. No socket, notification or account is created.
const contacts=[
 {id:11,name:'Örnek Destek Ekibi',admin:true,online:true},
 {id:12,name:'Örnek Depo Ekibi',admin:false,online:true}
];
let sequence=0;
const messages=(person,text)=>({id:++sequence,senderId:person.id,sender:person.name,text,createdAt:Math.floor(Date.now()/1000),canDelete:false});
const threads=[{id:1,kind:'direct',title:contacts[0].name,members:[contacts[0]],messages:[
 messages(contacts[0],'Örnek mağazaya hoş geldiniz. Burada yazdığınız mesajlar yalnızca bu sekmede görünür.'),
 messages(contacts[0],'Satışlarınızı karşılaştırmak için Omnigo AI’a “Geçen hafta hangi pazaryerinde daha çok sattık?” diye sorabilirsiniz.')
]}];
export function chat(route,q,data,method){
 if(method==='POST'&&route==='/chat/presence')return {ok:true};
 if(method==='GET'&&route==='/chat/contacts')return {contacts};
 if(route==='/chat/threads'){
  if(method==='GET')return {unread:0,threads:threads.map(({id,title,kind})=>({id,title,kind,unread:0}))};
  if(method==='POST'&&Array.isArray(data.members)){
   const members=contacts.filter(p=>data.members.includes(p.id));
   const group=data.kind==='group';
   if(!members.length||(!group&&data.kind!=='direct'))return;
   const found=!group&&threads.find(t=>t.kind==='direct'&&t.members[0].id===members[0].id);
   if(found)return {id:found.id};
   const id=threads.length+1;
   const title=group?String(data.title||'Örnek grup').slice(0,70):members[0].name;
   threads.unshift({id,title,members,kind:data.kind,messages:[]});
   return {id};
  }
 }
 const match=/^\/chat\/threads\/(\d+)(?:\/(read|messages))?$/.exec(route);
 const thread=match&&threads.find(t=>t.id===Number(match[1]));
 if(!thread)return;
 if(method==='GET'&&!match[2])return {members:[user,...thread.members],messages:thread.messages.filter(m=>m.id>Number(q.get('after')||0)),hasMore:false};
 if(method==='POST'&&match[2]==='read')return {ok:true};
 if(method==='POST'&&match[2]==='messages'&&typeof data.text==='string'&&data.text.trim()){
  const message=messages(user,data.text.trim().slice(0,2000));
  thread.messages.push(message);
  return {id:message.id};
 }
}

// overnight 2026-11-22: RUNS public/assets/shipment-form.js on a stub page: the full-page "Create CMR" form accepts
// one submission only (a double click no longer answers "SH exists"), and the back button (pageshow) re-enables it.
'use strict';
const fs=require('fs'),path=require('path'),vm=require('vm');
const src=fs.readFileSync(path.join(__dirname,'../../public/assets/shipment-form.js'),'utf8');
// A forgiving stub element: every property is a stub, every method returns a stub, so init() can wire its listeners.
function stub(name){const fn=function(){};const target=Object.assign(fn,{_name:name});return new Proxy(target,{
 get(t,k){if(k in t)return t[k];if(k===Symbol.iterator)return function*(){};if(k==='value'||k==='textContent'||k==='innerHTML')return '';if(k==='length')return 0;if(k==='dataset')return t.dataset||(t.dataset={});if(k==='style')return t.style||(t.style={});
  if(k==='matches')return ()=>false;if(k==='querySelectorAll')return ()=>[];if(k==='closest')return ()=>null;if(typeof k==='symbol')return undefined;return t[k]=stub(name+'.'+String(k));},
 apply(){return stub(name+'()');},set(t,k,v){t[k]=v;return true;}});}
const listeners={},viewListeners={};
const form=stub('form');form.dataset={partial:'0',shPrefix:'NL'};form.matches=s=>s==='form[data-shipment-form]';
form.addEventListener=(t,f)=>{(listeners[t]=listeners[t]||[]).push(f);};
const view={addEventListener:(t,f)=>{(viewListeners[t]=viewListeners[t]||[]).push(f);}};
form.ownerDocument=Object.assign(stub('doc'),{defaultView:view});
const sandbox={console,document:{addEventListener(){},querySelectorAll:()=>[],createElement:()=>stub('el')},window:{},getComputedStyle:()=>({fontSize:'7px',fontWeight:'400'}),BigInt,RegExp,String,Math,parseInt,parseFloat,Object,Array,JSON};
sandbox.window=sandbox;
const out={};
try{
 vm.runInNewContext(src,sandbox,{filename:'shipment-form.js'});
 sandbox.fnShipmentForm.init(form);out.initialised=true;
 const ev=()=>{const e={prevented:false,preventDefault(){e.prevented=true;}};(listeners.submit||[]).forEach(f=>f(e));return e;};
 const first=ev(),second=ev();out.firstSubmitGoes=!first.prevented;out.secondSubmitBlocked=second.prevented;
 (viewListeners.pageshow||[]).forEach(f=>f());out.backButtonReenables=!ev().prevented;
}catch(e){out.initialised=false;out.error=String(e&&e.stack||e);}
console.log(JSON.stringify(out));

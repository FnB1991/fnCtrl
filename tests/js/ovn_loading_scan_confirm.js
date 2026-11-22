// overnight 2026-11-22: RUNS public/assets/loading-scan.js against a fake page to check three dock fixes:
// (1) an expired session answered as JSON 401 keeps the scan queued, (2) "Confirm loading" first sends the queued scan
// (the loading time itself is stamped by the server, see public/index.php loading-save), (3) a double tap sends one confirmation only.
'use strict';
const fs=require('fs'),path=require('path'),vm=require('vm');
const src=fs.readFileSync(path.join(__dirname,'../../public/assets/loading-scan.js'),'utf8');
const sleep=ms=>new Promise(r=>setTimeout(r,ms));
function makePage(replies){
 const listeners={},store={},calls=[];
 function el(id,extra={}){return Object.assign({id,hidden:false,disabled:false,textContent:'',className:'',dataset:{},value:'',
  classList:{toggle(){},add(){},remove(){}},addEventListener(t,f){(listeners[id+':'+t]=listeners[id+':'+t]||[]).push(f);},
  querySelector(){return null;},querySelectorAll(){return [];},scrollIntoView(){},getContext(){return {drawImage(){},getImageData(){return {data:new Uint8ClampedArray(4)};}};},
  reportValidity(){return true;},elements:{}},extra);}
 const page=el('scan-page',{dataset:{sh:'NL2611-0001',user:'xx',api:'api',save:'save',back:'back',tokenUrl:'tok',msgOk:'ok',msgNetwork:'net',msgSession:'sess',msgOtherUser:'other',stateDone:'done',stateMissing:'missing',msgComplete:'complete',msgSending:'sending',msgQueuePending:'pending'},
  querySelector(s){if(s==='input[name="_csrf"]')return {value:'T1'};if(s==='[data-scan-count]'||s==='[data-scan-total]')return {textContent:''};return null;},querySelectorAll(){return [];}});
 const manual=el('scan-manual');const codeInput={value:'',focus(){}};manual.elements={code:codeInput};
 const submitBtn={disabled:false};
 const fields={carrier_choice:{value:'DHL',addEventListener(){}},other_carrier:{value:''},loaded_at_local:{value:'2000-01-01T00:00'},sh:{value:'NL2611-0001'}};
 const confirmForm=el('scan-confirm-form',{elements:fields,querySelector(s){return s==='button[type="submit"]'?submitBtn:{hidden:true};}});
 const els={'scan-page':page,'scan-video':el('scan-video'),'scan-canvas':el('scan-canvas'),'scan-start':el('scan-start'),'scan-stop':el('scan-stop'),'scan-status':el('scan-status'),
  'scan-pallets':el('scan-pallets'),'scan-confirm':el('scan-confirm',{hidden:true}),'scan-manual':manual,'scan-confirm-form':confirmForm,'scan-confirm-error':el('scan-confirm-error',{hidden:true})};
 class FormData{constructor(f){this.v={};for(const [k,x] of Object.entries(f.elements))this.v[k]=x.value;}toString(){return JSON.stringify(this.v);}}
 const sandbox={console,setTimeout:(f,ms)=>ms>=3000?0:setTimeout(f,ms),setInterval:()=>0,clearInterval(){},URLSearchParams,FormData,JSON,Array,Object,String,Date,Math,Promise,Intl,
  crypto:{randomUUID:()=>'11111111-1111-4111-8111-11111111111'+String(calls.length%10),getRandomValues:a=>a},
  sessionStorage:{getItem:k=>store[k]??null,setItem:(k,v)=>{store[k]=v;}},navigator:{mediaDevices:null},location:{href:''},
  document:{getElementById:id=>els[id]||null,addEventListener(){},hidden:false,body:{dataset:{}}},
  fetch:async(url,opt)=>{const at=Date.now();const r=await replies(url,calls.length);calls.push({url,body:String(opt&&opt.body||''),at,done:Date.now()});return {ok:r.status<400,status:r.status,json:async()=>r.body};}};
 sandbox.window=sandbox;
 vm.runInNewContext(src,sandbox,{filename:'loading-scan.js'});
 const key='fnc-scan-queue-'+encodeURIComponent(JSON.stringify(['NL2611-0001','xx']));
 return {listeners,store,calls,manual,codeInput,confirmForm,submitBtn,sandbox,key,errorBox:els['scan-confirm-error']};
}
const scanOk={status:200,body:{ok:true,result:'ok',pallet_no:2,scanned:2,total:2,pallets:[]}};
const typeScan=(p,v)=>{p.codeInput.value=v;(p.listeners['scan-manual:submit']||[]).forEach(f=>f({preventDefault(){},target:p.manual}));};
const submit=p=>Promise.all((p.listeners['scan-confirm-form:submit']||[]).map(f=>f({preventDefault(){}})));
(async()=>{
 const out={};
 // (1) 401 JSON (expired session) keeps the scan queued
 let p=makePage(async url=>url==='api'?{status:401,body:{ok:false,expired:true}}:{status:200,body:{ok:true}});
 typeScan(p,'2');await sleep(50);
 const q=JSON.parse(p.store[p.key]||'[]');out.expiredKeepsQueue=q.length===1&&q[0].code==='2';
 // (2) confirm waits for the queued scan, then posts the current time
 p=makePage(async url=>{if(url==='api'){await sleep(300);return scanOk;}return {status:200,body:{ok:true}};});
 typeScan(p,'2');await submit(p);
 const api=p.calls.find(c=>c.url==='api'),save=p.calls.find(c=>c.url==='save');
 out.confirmAfterScan=!!(api&&save&&save.at>=api.done);
 out.navigatedBack=p.sandbox.location.href==='back';
 // (3) double tap: one confirmation request; button disabled while saving and enabled again after a refusal
 let seenDisabled=false;
 p=makePage(async (url)=>{if(url==='save'){seenDisabled=p.submitBtn.disabled;await sleep(150);return {status:422,body:{ok:false,error:'refused'}};}return scanOk;});
 await Promise.all([submit(p),submit(p)]);
 out.singleConfirm=p.calls.filter(c=>c.url==='save').length===1;
 out.buttonDisabledWhileSaving=seenDisabled===true&&p.submitBtn.disabled===false;
 out.refusalShown=p.errorBox.textContent==='refused'&&p.errorBox.hidden===false;
 console.log(JSON.stringify(out));
})().catch(e=>{console.log(JSON.stringify({error:String(e&&e.stack||e)}));});

// v1.3.0-pl1: RUNS public/assets/loading-scan.js against a minimal fake page (catches runtime errors a syntax check misses).
'use strict';
const fs=require('fs'),path=require('path'),vm=require('vm');
const src=fs.readFileSync(path.join(__dirname,'../../public/assets/loading-scan.js'),'utf8');
const listeners={};function el(id,extra={}){return Object.assign({id,hidden:false,disabled:false,textContent:'',className:'',dataset:{},value:'',
 classList:{toggle(){},add(){},remove(){}},addEventListener(t,f){(listeners[id+':'+t]=listeners[id+':'+t]||[]).push(f);},
 querySelector(){return null;},querySelectorAll(){return [];},scrollIntoView(){},getContext(){return {drawImage(){},getImageData(){return {data:new Uint8ClampedArray(4)};}};},
 reportValidity(){return true;},elements:{}},extra);}
const store={};
const page=el('scan-page',{dataset:{sh:'ABC-1',user:'xx',api:'api',save:'save',back:'back',tokenUrl:'tok',msgOk:'ok {n} {scanned}/{total}',msgNetwork:'net',msgSession:'sess',msgOtherUser:'other',stateDone:'done',stateMissing:'missing',msgComplete:'complete'},
 querySelector(s){if(s==='input[name="_csrf"]')return {value:'T1'};if(s==='[data-scan-count]'||s==='[data-scan-total]')return {textContent:''};return null;},querySelectorAll(){return [];}});
const manual=el('scan-manual');const codeInput={value:'',focus(){}};manual.elements={code:codeInput};
const sel={value:'',addEventListener(){}};const confirmForm=el('scan-confirm-form',{elements:{carrier_choice:sel,other_carrier:{}},querySelector(){return {hidden:true};}});
const els={'scan-page':page,'scan-video':el('scan-video'),'scan-canvas':el('scan-canvas'),'scan-start':el('scan-start'),'scan-stop':el('scan-stop'),'scan-status':el('scan-status'),
 'scan-pallets':el('scan-pallets'),'scan-confirm':el('scan-confirm',{hidden:true}),'scan-manual':manual,'scan-confirm-form':confirmForm,'scan-confirm-error':el('scan-confirm-error')};
const calls=[];let reply=()=>({status:200,body:{ok:true,result:'ok',pallet_no:1,scanned:1,total:2,pallets:[]}});
const sandbox={console,setTimeout:(f)=>0,setInterval:()=>0,clearInterval(){},URLSearchParams,JSON,Array,Object,String,Date,Math,Promise,
 crypto:{randomUUID:()=>'11111111-1111-4111-8111-111111111111',getRandomValues:a=>a},
 sessionStorage:{getItem:k=>store[k]??null,setItem:(k,v)=>{store[k]=v;}},
 navigator:{mediaDevices:null},
 document:{getElementById:id=>els[id]||null,addEventListener(){},hidden:false,body:{dataset:{}}},
 window:{},
 fetch:async(url,opt)=>{calls.push({url,body:String(opt&&opt.body||'')});const r=reply(url);return {ok:r.status<400,status:r.status,json:async()=>r.body};}};
sandbox.window=sandbox;
(async()=>{
 // a foreign (other user) item already stored under THIS key must survive untouched
 const key='fnc-scan-queue-'+encodeURIComponent(JSON.stringify(['ABC-1','xx']));
 store[key]=JSON.stringify([{code:'9',source:'manual',id:'22222222-2222-4222-8222-222222222222',user:'someone-else'}]);
 vm.runInNewContext(src,sandbox,{filename:'loading-scan.js'});
 codeInput.value='3';(listeners['scan-manual:submit']||[]).forEach(f=>f({preventDefault(){},target:manual}));
 await new Promise(r=>setImmediate(r));await new Promise(r=>setImmediate(r));
 const sent=calls.find(c=>c.url==='api');const saved=JSON.parse(store[key]||'[]');
 const out={initialised:true,sent:!!sent,expectedUser:!!(sent&&sent.body.includes('expected_user=xx')),csrf:!!(sent&&sent.body.includes('_csrf=T1')),
  foreignKept:saved.length===1&&saved[0].user==='someone-else',foreignNotSent:!calls.some(c=>c.body.includes('code=9'))};
 console.log(JSON.stringify(out));
})().catch(e=>{console.log(JSON.stringify({initialised:false,error:String(e)}));});

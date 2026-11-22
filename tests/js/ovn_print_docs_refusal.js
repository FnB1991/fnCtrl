// overnight 2026-11-22: RUNS public/assets/print-docs.js with a fake page. A refused document (served as text, e.g. a
// cancelled shipment) must be shown, never printed and never recorded; a real PDF is printed and recorded.
'use strict';
const fs=require('fs'),path=require('path'),vm=require('vm');
const src=fs.readFileSync(path.join(__dirname,'../../public/assets/print-docs.js'),'utf8');
function run(contentType,bodyText){
 return new Promise(resolve=>{
  const fetches=[];let printed=false;let frame=null;
  const state={textContent:''};const btn={disabled:false,classList:{add(){},remove(){}},focus(){},addEventListener(t,f){btn.click=f;}};
  const step={dataset:{kind:'cmr',src:'pdf'},classList:{add(){}},querySelector(s){if(s==='[data-print-now]')return btn;if(s==='.print-step-state')return state;if(s==='b')return {textContent:'CMR'};return null;},append(f){frame=f;}};
  const box={dataset:{auto:'0',eventUrl:'ev',sh:'NL2611-0001',msgLoading:'loading',msgDone:'done',msgError:'error'},querySelector(){return {value:'T1'};},querySelectorAll(){return [step];}};
  const document={getElementById:id=>id==='print-docs'?box:null,createElement(){const f={dataset:{},setAttribute(){},listeners:{},addEventListener(t,cb){f.listeners[t]=cb;},
    contentDocument:{contentType,body:{textContent:bodyText}},contentWindow:{focus(){},print(){printed=true;}}};return f;}};
  const sandbox={document,URLSearchParams,setTimeout:(f)=>{f();return 0;},fetch:async(u)=>{fetches.push(u);return {ok:true};},console};
  vm.runInNewContext(src,sandbox,{filename:'print-docs.js'});
  btn.click();frame.listeners.load();
  resolve({printed,recorded:fetches.length>0,state:state.textContent,btnEnabled:btn.disabled===false});
 });
}
(async()=>{
 const refused=await run('text/plain','This shipment is cancelled.');
 const pdf=await run('application/pdf','');
 const html=await run('text/html','Sign in · fnControl Login Password');
 console.log(JSON.stringify({refusedNotPrinted:!refused.printed,refusedNotRecorded:!refused.recorded,refusedMessageShown:refused.state==='This shipment is cancelled.'&&refused.btnEnabled,htmlPageGeneric:!html.printed&&!html.recorded&&html.state==='error',
  pdfPrinted:pdf.printed,pdfRecorded:pdf.recorded,pdfDone:pdf.state==='done'}));
})().catch(e=>console.log(JSON.stringify({error:String(e)})));

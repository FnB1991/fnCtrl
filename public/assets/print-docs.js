/* v1.3.0-pl2: print a shipment's PDFs straight from a hidden frame (browser print dialog, no new tab). */
(function(){
 'use strict';
 const box=document.getElementById('print-docs');if(!box)return;
 const d=box.dataset,csrf=box.querySelector('input[name="_csrf"]')?.value||'';
 const steps=[...box.querySelectorAll('.print-step')];
 function record(kind){const body=new URLSearchParams({_csrf:csrf,sh:d.sh,kind,ajax:'1'});return fetch(d.eventUrl,{method:'POST',credentials:'same-origin',headers:{'Accept':'application/json','Content-Type':'application/x-www-form-urlencoded'},body}).catch(()=>null);}
 function printStep(step){
  const btn=step.querySelector('[data-print-now]'),state=step.querySelector('.print-step-state');
  btn.disabled=true;state.textContent=d.msgLoading;
  let frame=step.querySelector('iframe');
  // The server answers a refused document (cancelled shipment, reprint window, pallet mismatch) as text, not PDF:
  // show that message and never send it to the printer, and record the print only for a real PDF.
  const refusal=()=>{try{const doc=frame.contentDocument;const type=doc?String(doc.contentType||''):'';if(type==='text/plain')return (doc.body&&doc.body.textContent||'').trim().slice(0,300)||d.msgError;if(type.startsWith('text/'))return d.msgError;}catch(e){}return '';};
  const go=()=>{const refused=refusal();if(refused){state.textContent=refused;btn.disabled=false;return;}
   record(step.dataset.kind);
   try{frame.contentWindow.focus();frame.contentWindow.print();state.textContent=d.msgDone;step.classList.add('printed');}
   catch(e){state.textContent=d.msgError;}
   btn.disabled=false;
   const next=steps[steps.indexOf(step)+1];if(next){const b=next.querySelector('[data-print-now]');b.classList.add('primary');b.classList.remove('btn-secondary');b.focus();}};
  if(frame&&frame.dataset.loaded==='1'){go();return;}
  frame=document.createElement('iframe');frame.className='print-frame';frame.title=step.querySelector('b').textContent;frame.setAttribute('aria-hidden','true');frame.tabIndex=-1;
  frame.addEventListener('load',()=>{frame.dataset.loaded='1';setTimeout(go,400);},{once:true});
  frame.src=step.dataset.src;step.append(frame);
 }
 steps.forEach(s=>s.querySelector('[data-print-now]').addEventListener('click',()=>printStep(s)));
 if(d.auto==='1'&&steps[0])printStep(steps[0]);
})();

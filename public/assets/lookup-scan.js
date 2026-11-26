/* 2026-11-26: generic "find by scan" — point the camera at a pallet label (or type a code) and jump to that
 * shipment's detail page. Pure read: a single request per attempt, no queue, no retries, no state written. */
(function(){
 'use strict';
 const page=document.getElementById('lookup-page');if(!page)return;
 const d=page.dataset;let csrf=page.querySelector('input[name="_csrf"]')?.value||document.body.dataset.sessionCsrf||'';
 const video=document.getElementById('lookup-video'),canvas=document.getElementById('lookup-canvas'),ctx=canvas.getContext('2d',{willReadFrequently:true});
 const startBtn=document.getElementById('lookup-start'),stopBtn=document.getElementById('lookup-stop'),status=document.getElementById('lookup-status');
 const flashBox=document.getElementById('lookup-flash'),live=document.getElementById('lookup-live');
 let stream=null,timer=null,starting=false,busy=false,lastCode='',lastAt=0,flashTimer=null;
 function say(text,kind){status.textContent=text;status.className='scan-status'+(kind?' scan-'+kind:'');}
 function flash(kind,text){if(!flashBox)return;flashBox.className='scan-flash show scan-'+kind;flashBox.querySelector('b').textContent=kind==='ok'?'✓':'✗';flashBox.querySelector('span').textContent=text;clearTimeout(flashTimer);flashTimer=setTimeout(()=>{flashBox.className='scan-flash';},kind==='ok'?900:2200);}
 function beep(ok){try{const a=new (window.AudioContext||window.webkitAudioContext)();const o=a.createOscillator(),g=a.createGain();o.frequency.value=ok?880:220;g.gain.value=.12;o.connect(g);g.connect(a.destination);o.start();o.stop(a.currentTime+(ok?.12:.35));}catch(e){}}
 function stop(){if(timer){clearInterval(timer);timer=null;}if(stream){stream.getTracks().forEach(t=>t.stop());stream=null;}video.srcObject=null;video.hidden=true;startBtn.hidden=false;stopBtn.hidden=true;if(live)live.hidden=true;}
 async function lookup(raw,source){
  if(busy)return;const code=String(raw||'').trim();if(!code)return;busy=true;say(d.msgLooking,null);
  try{
   const body=new URLSearchParams({_csrf:csrf,code,source});
   const res=await fetch(d.api,{method:'POST',credentials:'same-origin',headers:{'Accept':'application/json','Content-Type':'application/x-www-form-urlencoded'},body});
   const r=await res.json().catch(()=>null);
   if(!r){say(d.msgNetwork,'error');flash('error',d.msgNetwork);beep(false);busy=false;return;}
   if(!r.ok||!r.sh){const msg=r.error==='not_found'?d.msgNotFound:d.msgInvalid;say(msg,'error');flash('error',msg);beep(false);busy=false;return;}
   flash('ok','✓');beep(true);if(navigator.vibrate)navigator.vibrate(60);
   stop();
   window.location.href=d.detailUrl+'&sh='+encodeURIComponent(r.sh);
  }catch(e){say(d.msgNetwork,'error');flash('error',d.msgNetwork);beep(false);busy=false;}
 }
 function tick(){
  if(!stream||video.readyState<2||busy)return;
  const w=Math.min(640,video.videoWidth),h=Math.round(video.videoHeight*(w/video.videoWidth));if(!w||!h)return;
  canvas.width=w;canvas.height=h;ctx.drawImage(video,0,0,w,h);
  const img=ctx.getImageData(0,0,w,h);const code=window.jsQR?window.jsQR(img.data,w,h,{inversionAttempts:'dontInvert'}):null;
  if(code&&code.data){const now=Date.now();if(code.data===lastCode&&now-lastAt<2500)return;lastCode=code.data;lastAt=now;lookup(code.data,'camera');}
 }
 async function start(){
  if(starting||stream)return;
  if(!navigator.mediaDevices||!navigator.mediaDevices.getUserMedia||!window.jsQR){say(d.msgCameraUnavailable,'error');return;}
  starting=true;startBtn.disabled=true;let s=null;
  try{s=await navigator.mediaDevices.getUserMedia({video:{facingMode:{ideal:'environment'}},audio:false});}
  catch(e){say(e&&e.name==='NotAllowedError'?d.msgCameraDenied:d.msgCameraUnavailable,'error');}
  finally{starting=false;startBtn.disabled=false;}
  if(!s)return;
  if(document.hidden){s.getTracks().forEach(t=>t.stop());return;}
  stream=s;video.srcObject=stream;video.hidden=false;await video.play().catch(()=>{});startBtn.hidden=true;stopBtn.hidden=false;if(live)live.hidden=false;timer=setInterval(tick,180);
 }
 startBtn.addEventListener('click',start);stopBtn.addEventListener('click',stop);
 document.addEventListener('visibilitychange',()=>{if(document.hidden)stop();});
 document.getElementById('lookup-manual').addEventListener('submit',e=>{e.preventDefault();const i=document.getElementById('lookup-manual-input');const v=i.value.trim();if(v){lookup(v,'manual');i.value='';}});
})();

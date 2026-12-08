document.addEventListener('DOMContentLoaded',()=>{let active=null;for(const root of document.querySelectorAll('.profile-camera')){const start=root.querySelector('.camera-start'),native=root.querySelector('.camera-native'),panel=root.querySelector('.camera-panel'),video=root.querySelector('video'),canvas=root.querySelector('canvas'),shot=root.querySelector('.camera-shot'),retry=root.querySelector('.camera-retry'),close=root.querySelector('.camera-close'),status=root.querySelector('.camera-status'),input=root.querySelector('input[name=person_photo]');let stream=null,seq=0;const stop=()=>{seq++;if(stream){stream.getTracks().forEach(t=>t.stop());stream=null}video.srcObject=null;if(active===stop)active=null};const reset=()=>{stop();panel.hidden=true;canvas.hidden=true;video.hidden=false;shot.hidden=false;retry.hidden=true};if(navigator.mediaDevices?.getUserMedia&&typeof DataTransfer!=='undefined')start.hidden=false;else if('capture' in native.querySelector('input'))native.hidden=false;async function open(){if(active&&active!==stop)active();reset();const request=++seq;status.textContent='Camera openen…';try{const s=await navigator.mediaDevices.getUserMedia({video:{facingMode:'user',width:{ideal:1280},height:{ideal:1280}},audio:false});if(request!==seq){s.getTracks().forEach(t=>t.stop());return}stream=s;active=stop;video.srcObject=s;panel.hidden=false;status.textContent='Kijk in de camera en druk op Foto maken.';await video.play()}catch(e){reset();status.textContent='Camera niet beschikbaar of toestemming geweigerd. Je kunt nog steeds een foto uploaden.';if('capture' in native.querySelector('input'))native.hidden=false}}start.addEventListener('click',open);retry.addEventListener('click',open);close.addEventListener('click',()=>{reset();status.textContent=input.files.length?'Foto geselecteerd. Sla je profiel op.':''});shot.addEventListener('click',()=>{if(!video.videoWidth||!video.videoHeight)return;const scale=Math.min(1,1200/Math.max(video.videoWidth,video.videoHeight));canvas.width=Math.round(video.videoWidth*scale);canvas.height=Math.round(video.videoHeight*scale);canvas.getContext('2d').drawImage(video,0,0,canvas.width,canvas.height);canvas.toBlob(blob=>{if(!blob)return;try{const dt=new DataTransfer();dt.items.add(new File([blob],'profielfoto.jpg',{type:'image/jpeg'}));input.files=dt.files;native.querySelector('input').value='';stop();canvas.hidden=false;video.hidden=true;shot.hidden=true;retry.hidden=false;status.textContent='Foto klaar! Klik op Opslaan om ze te bewaren.'}catch(e){reset();status.textContent='Foto kon niet worden toegevoegd. Gebruik het uploadveld.'}},'image/jpeg',.88)});input.addEventListener('change',()=>{reset();native.querySelector('input').value='';status.textContent=input.files.length?'Foto geselecteerd. Sla je profiel op.':''});native.querySelector('input').addEventListener('change',()=>{input.value='';reset();status.textContent='Foto geselecteerd. Sla je profiel op.'});root.closest('form')?.addEventListener('submit',stop);window.addEventListener('pagehide',stop)}});
document.addEventListener('DOMContentLoaded', () => {
 for (const root of document.querySelectorAll('.profile-camera')) {
  const form = root.closest('form');
  if (!form) continue;
  let processing = false;
  form.addEventListener('submit', async event => {
   if (processing) { event.preventDefault(); return; }
   if (form.dataset.photoReady === '1') return;
   const input = [...root.querySelectorAll('input[type=file]')].find(field => field.files.length);
   if (!input || !window.createImageBitmap || typeof DataTransfer === 'undefined') return;
   event.preventDefault();
   processing = true;
   const status = root.querySelector('.camera-status');
   status.textContent = 'Foto voorbereiden…';
   try {
    const bitmap = await createImageBitmap(input.files[0]);
    try {
     const scale = Math.min(1, 1200 / Math.max(bitmap.width, bitmap.height));
     const canvas = document.createElement('canvas');
     canvas.width = Math.max(1, Math.round(bitmap.width * scale));
     canvas.height = Math.max(1, Math.round(bitmap.height * scale));
     const ctx = canvas.getContext('2d');
     ctx.fillStyle = '#fff'; ctx.fillRect(0, 0, canvas.width, canvas.height);
     ctx.drawImage(bitmap, 0, 0, canvas.width, canvas.height);
     const blob = await new Promise(resolve => canvas.toBlob(resolve, 'image/jpeg', .88));
     if (blob) {
      const data = new DataTransfer();
      data.items.add(new File([blob], 'profielfoto.jpg', {type:'image/jpeg'}));
      input.files = data.files;
     }
    } finally { bitmap.close(); }
   } catch { /* The server validates formats the browser cannot decode. */ }
   finally {
    form.dataset.photoReady = '1';
    processing = false;
    status.textContent = 'Foto opslaan…';
    form.requestSubmit();
   }
  });
 }
});

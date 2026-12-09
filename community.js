document.addEventListener('DOMContentLoaded',()=>{
 document.querySelectorAll('[data-confirm]').forEach(b=>b.addEventListener('click',e=>{if(!confirm(b.dataset.confirm))e.preventDefault()}));
 const canvas=document.getElementById('tree-canvas'),svg=document.getElementById('tree-lines');if(!canvas||!svg)return;
 const units=[...canvas.querySelectorAll('.tree-unit')],nodes=[...canvas.querySelectorAll('.tree-person')],byId=new Map(nodes.map(n=>[n.id.replace('tree-person-',''),n]));
 const unitByNode=new Map(nodes.map(n=>[n.id.replace('tree-person-',''),n.closest('.tree-unit')]));
 const childUnits=new Map(units.map(u=>[u,[]])),parentUnit=new Map();
 for(const u of units){const candidates=[...u.querySelectorAll('[data-parents]')].flatMap(n=>n.dataset.parents.split(',').filter(Boolean)).map(id=>unitByNode.get(id)).filter(p=>p&&+p.dataset.level<+u.dataset.level);if(candidates.length){const p=candidates[0];parentUnit.set(u,p);childUnits.get(p).push(u)}}
 const viewport=document.getElementById('tree-viewport'),stage=document.getElementById('tree-stage'),viewer=document.getElementById('tree-viewer'),fullButton=document.getElementById('tree-fullscreen'),label=document.getElementById('tree-zoom-label');
 let zoom=1,fitMode=false,full=false,baseWidth=0,baseHeight=0,placeholder=null;
 const gap=44,widths=new Map(),sizes=new Map(),positions=new Map();
 function size(u){if(sizes.has(u))return sizes.get(u);const cs=childUnits.get(u),own=widths.get(u),w=Math.max(own,cs.reduce((s,c)=>s+size(c),0)+Math.max(0,cs.length-1)*gap);sizes.set(u,w);return w}
 function place(u,left){const w=size(u),cs=childUnits.get(u);positions.set(u,left+(w-widths.get(u))/2);let next=left+(w-(cs.reduce((s,c)=>s+size(c),0)+Math.max(0,cs.length-1)*gap))/2;for(const c of cs){place(c,next);next+=size(c)+gap}}
 function draw(){
  if(!units.length)return;canvas.style.transform='none';for(const u of units)widths.set(u,u.offsetWidth);sizes.clear();positions.clear();let total=0;for(const u of units.filter(u=>!parentUnit.has(u))){place(u,total);total+=size(u)+gap}total=Math.max(total-gap,viewport.clientWidth-40);
  canvas.style.width=(total+32)+'px';canvas.classList.add('tree-positioned');
  for(const row of canvas.querySelectorAll('.tree-row')){let h=0;for(const u of row.querySelectorAll('.tree-unit')){u.style.left=(positions.get(u)||0)+'px';h=Math.max(h,u.offsetHeight)}row.style.height=h+'px'}
  const box=canvas.getBoundingClientRect();baseWidth=canvas.offsetWidth;baseHeight=canvas.offsetHeight;svg.setAttribute('width',String(baseWidth));svg.setAttribute('height',String(baseHeight));svg.replaceChildren();
  const rect=n=>{const r=n.getBoundingClientRect();return {x:r.left-box.left,y:r.top-box.top,w:r.width,h:r.height,center:r.left+r.width/2-box.left,bottom:r.bottom-box.top}};
  function path(d,kind){const p=document.createElementNS('http://www.w3.org/2000/svg','path');p.setAttribute('d',d);p.setAttribute('class',kind);p.setAttribute('fill','none');svg.append(p)}
  // Render one red horizontal line for each actual partner pair.
  for(const n of nodes)for(const id of (n.dataset.partners||'').split(',').filter(Boolean)){const p=byId.get(id);if(!p||+id<=+n.id.replace('tree-person-',''))continue;const a=rect(n),b=rect(p);if(Math.abs(a.y-b.y)>5)continue;const l=a.x<b.x?a:b,r=a.x<b.x?b:a;const y=l.y+Math.min(l.h,r.h)/2;path(`M ${l.x+l.w} ${y} H ${r.x}`,'tree-partner-line')}
  // One stem/bus for each exact set of parents; never attach children to a step-parent.
  const buses=new Map();for(const n of nodes){const ps=n.dataset.parents.split(',').filter(id=>byId.has(id)).sort((a,b)=>+a-+b);if(!ps.length)continue;const key=ps.join(',');if(!buses.has(key))buses.set(key,{ps,children:[]});buses.get(key).children.push(n)}
  for(const {ps,children} of buses.values()){
   const pr=ps.map(id=>rect(byId.get(id))),cr=children.map(rect),paired=ps.length===2&&unitByNode.get(ps[0])===unitByNode.get(ps[1])&&(byId.get(ps[0]).dataset.partners||'').split(',').includes(ps[1]);
   let sx,sy;if(paired){const a=pr[0].x<pr[1].x?pr[0]:pr[1],b=pr[0].x<pr[1].x?pr[1]:pr[0];sx=(a.x+a.w+b.x)/2;sy=a.y+Math.min(a.h,b.h)/2}else{sx=pr.reduce((s,p)=>s+p.center,0)/pr.length;sy=Math.max(...pr.map(p=>p.bottom))}
   const top=Math.min(...cr.map(c=>c.y)),bottom=Math.max(...pr.map(p=>p.bottom)),busY=bottom+(top-bottom)*.55;
   if(!paired&&pr.length>1){const join=bottom+Math.max(5,(busY-bottom)*.4);for(const p of pr)path(`M ${p.center} ${p.bottom} V ${join} H ${sx}`,'tree-child-line');sy=join}
   path(`M ${sx} ${sy} V ${busY}`,'tree-child-line');
   const min=Math.min(sx,...cr.map(c=>c.center)),max=Math.max(sx,...cr.map(c=>c.center));path(`M ${min} ${busY} H ${max}`,'tree-child-line');
   for(const c of cr)path(`M ${c.center} ${busY} V ${c.y}`,'tree-child-line');
  }
 }
 function apply(z,anchorX=viewport.clientWidth/2,anchorY=viewport.clientHeight/2){
  if(!baseWidth||!baseHeight)return;const prev=zoom;z=Math.max(.05,Math.min(2.5,z));const px=(viewport.scrollLeft+anchorX)/prev,py=(viewport.scrollTop+anchorY)/prev;zoom=z;
  canvas.style.transform='scale('+zoom+')';stage.style.width=Math.ceil(baseWidth*zoom)+'px';stage.style.height=Math.ceil(baseHeight*zoom)+'px';label.textContent=Math.round(zoom*100)+'%';
  viewport.scrollLeft=px*zoom-anchorX;viewport.scrollTop=py*zoom-anchorY;
 }
 function fit(){fitMode=true;apply(Math.min((viewport.clientWidth-24)/baseWidth,(viewport.clientHeight-24)/baseHeight,1));viewport.scrollLeft=0;viewport.scrollTop=0;}
 function redraw(){draw();if(fitMode)fit();else apply(zoom);}
 function change(f){fitMode=false;apply(zoom*f)}
 document.getElementById('tree-fit').addEventListener('click',fit);
 document.getElementById('tree-plus').addEventListener('click',()=>change(1.25));
 document.getElementById('tree-minus').addEventListener('click',()=>change(.8));
 document.getElementById('tree-reset').addEventListener('click',()=>{fitMode=false;apply(1)});
 async function toggleFull(){
  if(full){if(document.fullscreenElement===viewer){await document.exitFullscreen();return}closeFull();return}
  placeholder=document.createComment('tree-viewer');viewer.before(placeholder);document.body.append(viewer);viewer.classList.add('tree-full');document.body.classList.add('tree-full-open');full=true;fullButton.textContent='× Volledig scherm sluiten';fullButton.setAttribute('aria-pressed','true');fitMode=true;redraw();
  if(viewer.requestFullscreen)try{await viewer.requestFullscreen()}catch(e){}requestAnimationFrame(redraw);
 }
 function closeFull(){if(!full)return;full=false;viewer.classList.remove('tree-full');document.body.classList.remove('tree-full-open');if(placeholder){placeholder.replaceWith(viewer);placeholder=null}fullButton.textContent='⛶ Volledig scherm';fullButton.setAttribute('aria-pressed','false');fitMode=false;zoom=1;redraw();viewport.scrollLeft=Math.max(0,(viewport.scrollWidth-viewport.clientWidth)/2);fullButton.focus()}
 fullButton.addEventListener('click',toggleFull);document.addEventListener('fullscreenchange',()=>{if(full&&!document.fullscreenElement)closeFull();else if(full)requestAnimationFrame(redraw)});
 document.addEventListener('keydown',e=>{if(e.key==='Escape'&&full&&!document.fullscreenElement)closeFull()});
 viewport.addEventListener('wheel',e=>{if(!e.ctrlKey&&!e.metaKey)return;e.preventDefault();const r=viewport.getBoundingClientRect();fitMode=false;apply(zoom*Math.exp(-e.deltaY*.005),e.clientX-r.left,e.clientY-r.top)},{passive:false});
 viewport.addEventListener('keydown',e=>{if(e.key==='+'||e.key==='='){e.preventDefault();change(1.25)}else if(e.key==='-'){e.preventDefault();change(.8)}else if(e.key==='0'){e.preventDefault();fit()}});
 let drag=null;
 viewport.addEventListener('pointerdown',e=>{if(e.pointerType==='touch'||e.button!==0||e.target.closest('a,button,input,select'))return;drag={id:e.pointerId,x:e.clientX,y:e.clientY,left:viewport.scrollLeft,top:viewport.scrollTop};viewport.setPointerCapture(e.pointerId);viewport.classList.add('tree-dragging')});
 viewport.addEventListener('pointermove',e=>{if(!drag||e.pointerId!==drag.id)return;viewport.scrollLeft=drag.left+drag.x-e.clientX;viewport.scrollTop=drag.top+drag.y-e.clientY});
 const stop=e=>{if(drag&&e.pointerId===drag.id){drag=null;viewport.classList.remove('tree-dragging')}};viewport.addEventListener('pointerup',stop);viewport.addEventListener('pointercancel',stop);viewport.addEventListener('lostpointercapture',stop);
 let printZoom=null;window.addEventListener('beforeprint',()=>{if(!document.body.classList.contains('tree-printing'))return;printZoom={zoom,fitMode,left:viewport.scrollLeft,top:viewport.scrollTop};apply(Math.min(1,1480/baseWidth,980/baseHeight));});window.addEventListener('afterprint',()=>{if(printZoom){fitMode=printZoom.fitMode;apply(printZoom.zoom);viewport.scrollLeft=printZoom.left;viewport.scrollTop=printZoom.top;printZoom=null;}});
 redraw();viewport.scrollLeft=Math.max(0,(viewport.scrollWidth-viewport.clientWidth)/2);window.addEventListener('resize',redraw);window.addEventListener('load',redraw);
});
document.addEventListener('DOMContentLoaded', () => {
 const galleries = document.querySelectorAll('.community-gallery');
 if (!galleries.length || typeof HTMLDialogElement === 'undefined') return;
 const viewer = document.createElement('dialog');
 viewer.className = 'photo-viewer';
 viewer.setAttribute('aria-label', 'Foto bekijken');
 viewer.innerHTML = '<div class="photo-viewer-top"><span class="photo-counter" aria-live="polite"></span><button type="button" class="photo-close" aria-label="Sluiten">×</button></div><div class="photo-viewer-stage"><button type="button" class="photo-prev" aria-label="Vorige foto">‹</button><img alt=""><button type="button" class="photo-next" aria-label="Volgende foto">›</button></div><p class="photo-caption"></p>';
 document.body.append(viewer);
 const image = viewer.querySelector('img');
 const prev = viewer.querySelector('.photo-prev');
 const next = viewer.querySelector('.photo-next');
 let links = [], index = 0, opener = null;
 function show(i) {
  index = (i + links.length) % links.length;
  const link = links[index], caption = link.closest('figure')?.querySelector('figcaption')?.textContent || link.querySelector('img').alt;
  image.src = link.href;
  image.alt = caption;
  viewer.querySelector('.photo-caption').textContent = caption;
  viewer.querySelector('.photo-counter').textContent = (index + 1) + ' / ' + links.length;
  prev.hidden = next.hidden = links.length < 2;
 }
 for (const gallery of galleries) gallery.addEventListener('click', event => {
  const link = event.target.closest('a.community-image');
  if (!link || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
  event.preventDefault();
  links = [...gallery.querySelectorAll('a.community-image')];
  opener = link;
  show(links.indexOf(link));
  viewer.showModal();
 });
 prev.addEventListener('click', () => show(index - 1));
 next.addEventListener('click', () => show(index + 1));
 viewer.querySelector('.photo-close').addEventListener('click', () => viewer.close());
 viewer.addEventListener('click', event => { if (event.target === viewer) viewer.close(); });
 viewer.addEventListener('close', () => { image.removeAttribute('src'); opener?.focus(); });
 viewer.addEventListener('keydown', event => {
  if (event.key === 'ArrowLeft' || event.key === 'ArrowRight') {
   event.preventDefault(); show(index + (event.key === 'ArrowLeft' ? -1 : 1));
  }
 });
 let touchX = null;
 image.addEventListener('touchstart', event => { touchX = event.changedTouches[0].clientX; }, {passive:true});
 image.addEventListener('touchend', event => {
  if (touchX === null) return;
  const delta = event.changedTouches[0].clientX - touchX;
  if (Math.abs(delta) > 50) show(index + (delta < 0 ? 1 : -1));
  touchX = null;
 }, {passive:true});
});

function revealRejectedEvent() {
 const target = document.getElementById(location.hash.slice(1));
 const group = target?.closest('.rejected-events');
 if (group) { group.open = true; target.scrollIntoView({block:'start'}); }
}
document.addEventListener('DOMContentLoaded', revealRejectedEvent);
window.addEventListener('hashchange', revealRejectedEvent);

document.addEventListener('DOMContentLoaded', () => {
 const form = document.querySelector('[data-batch-upload]');
 if (!form) return;
 const input = form.querySelector('input[type=file]');
 const progress = form.querySelector('.batch-progress');
 const bar = progress.querySelector('progress');
 const status = progress.querySelector('[role=status]');
 const errors = progress.querySelector('.batch-errors');
 const button = form.querySelector('button[type=submit],button:not([type])');
 const album = form.elements.album;
 const caption = form.elements.caption;
 let jobs = [], running = false, destination = null;
 input.addEventListener('change', () => {
  jobs = [];
  album.disabled = caption.disabled = false;
  destination = null;
  progress.hidden = true;
  button.textContent = 'Foto’s uploaden';
 });
 async function prepare(file) {
  if (file.size > 30 * 1024 * 1024) throw new Error('Origineel groter dan 30 MB.');
  const url = URL.createObjectURL(file);
  const img = new Image();
  try {
   img.src = url;
   await img.decode();
   const canvas = document.createElement('canvas');
   const scale = Math.min(1, 2560 / Math.max(img.naturalWidth, img.naturalHeight));
   canvas.width = Math.max(1, Math.round(img.naturalWidth * scale));
   canvas.height = Math.max(1, Math.round(img.naturalHeight * scale));
   const ctx = canvas.getContext('2d');
   ctx.fillStyle = '#fff';
   ctx.fillRect(0, 0, canvas.width, canvas.height);
   ctx.drawImage(img, 0, 0, canvas.width, canvas.height);
   for (const quality of [.92, .85, .75, .65]) {
    const blob = await new Promise(resolve => canvas.toBlob(resolve, 'image/jpeg', quality));
    if (blob && blob.size <= 1800000) return blob;
   }
   canvas.width = Math.max(1, Math.round(canvas.width * .65));
   canvas.height = Math.max(1, Math.round(canvas.height * .65));
   ctx.fillStyle = '#fff'; ctx.fillRect(0, 0, canvas.width, canvas.height);
   ctx.drawImage(img, 0, 0, canvas.width, canvas.height);
   const blob = await new Promise(resolve => canvas.toBlob(resolve, 'image/jpeg', .8));
   if (blob && blob.size <= 1800000) return blob;
   throw new Error('Foto kon niet voldoende worden verkleind.');
  } finally { URL.revokeObjectURL(url); }
 }
 form.addEventListener('submit', async event => {
  event.preventDefault();
  if (running) return;
  progress.hidden = false;
  if (!jobs.length) {
   if (!input.files.length || input.files.length > 100) {
    status.textContent = 'Kies 1 tot 100 foto’s per selectie.';
    return;
   }
   destination = {album: album.value, caption: caption.value};
   jobs = Array.from(input.files, file => ({file, key: crypto.randomUUID(), done:false}));
  }
  running = true;
  button.disabled = input.disabled = album.disabled = caption.disabled = true;
  errors.replaceChildren();
  const warn = event => { event.preventDefault(); event.returnValue = ''; };
  window.addEventListener('beforeunload', warn);
  try {
   for (const job of jobs) {
    if (job.done) continue;
    status.textContent = 'Bezig met ' + job.file.name;
    try {
     const blob = await prepare(job.file);
     const data = new FormData();
     data.append('action', 'photo_batch');
     data.append('csrf', form.elements.csrf.value);
     data.append('album', destination.album);
     data.append('caption', destination.caption);
     data.append('upload_key', job.key);
     data.append('photos[]', blob, 'foto.jpg');
     const response = await fetch('?page=photos&add=1', {method:'POST', body:data});
     const result = await response.json().catch(() => null);
     if (!response.ok || !result?.ok) throw new Error(result?.error || 'Upload onderbroken. Probeer opnieuw.');
     job.done = true;
    } catch (error) {
     const item = document.createElement('li');
     item.textContent = job.file.name + ': ' + (error.message || 'Upload mislukt.');
     errors.append(item);
    }
    bar.value = Math.round(100 * jobs.filter(job => job.done).length / jobs.length);
   }
   const done = jobs.filter(job => job.done).length;
   status.textContent = done + ' van ' + jobs.length + ' foto’s opgeslagen.';
   if (done === jobs.length) {
    input.value = '';
    jobs = [];
    button.textContent = 'Meer foto’s uploaden';
    const link = document.createElement('a');
    link.href = '?page=photos&album=' + encodeURIComponent(destination.album === '0' ? 'general' : destination.album);
    link.textContent = 'Bekijk je foto’s →';
    const item = document.createElement('li');
    item.append(link);
    errors.append(item);
   } else button.textContent = 'Mislukte foto’s opnieuw proberen';
  } finally {
   running = false;
   button.disabled = input.disabled = false;
   album.disabled = caption.disabled = jobs.length > 0;
   window.removeEventListener('beforeunload', warn);
  }
 });
});

// Text-only news should not depend on multipart upload parsing.
document.addEventListener('submit', event => {
 const form = event.target;
 if (!(form instanceof HTMLFormElement) || !form.matches('[data-news-form]')) return;
 const photos = form.querySelector('input[type=file]');
 form.enctype = photos && photos.files.length ? 'multipart/form-data' : 'application/x-www-form-urlencoded';
}, true);

document.addEventListener('DOMContentLoaded',()=>{
 document.querySelectorAll('[data-confirm]').forEach(b=>b.addEventListener('click',e=>{if(!confirm(b.dataset.confirm))e.preventDefault()}));
 const canvas=document.getElementById('tree-canvas'),svg=document.getElementById('tree-lines');if(!canvas||!svg)return;
 const units=[...canvas.querySelectorAll('.tree-unit')],nodes=[...canvas.querySelectorAll('.tree-person')],byId=new Map(nodes.map(n=>[n.id.replace('tree-person-',''),n]));
 const unitByNode=new Map(nodes.map(n=>[n.id.replace('tree-person-',''),n.closest('.tree-unit')]));
 const childUnits=new Map(units.map(u=>[u,[]])),parentUnit=new Map();
 for(const u of units){const candidates=[...u.querySelectorAll('[data-parents]')].flatMap(n=>n.dataset.parents.split(',').filter(Boolean)).map(id=>unitByNode.get(id)).filter(p=>p&&+p.dataset.level<+u.dataset.level);if(candidates.length){const p=candidates[0];parentUnit.set(u,p);childUnits.get(p).push(u)}}
 const gap=44,widths=new Map(),sizes=new Map(),positions=new Map();
 function size(u){if(sizes.has(u))return sizes.get(u);const cs=childUnits.get(u),own=widths.get(u),w=Math.max(own,cs.reduce((s,c)=>s+size(c),0)+Math.max(0,cs.length-1)*gap);sizes.set(u,w);return w}
 function place(u,left){const w=size(u),cs=childUnits.get(u);positions.set(u,left+(w-widths.get(u))/2);let next=left+(w-(cs.reduce((s,c)=>s+size(c),0)+Math.max(0,cs.length-1)*gap))/2;for(const c of cs){place(c,next);next+=size(c)+gap}}
 function draw(){
  if(!units.length)return;for(const u of units)widths.set(u,u.offsetWidth);sizes.clear();positions.clear();let total=0;for(const u of units.filter(u=>!parentUnit.has(u))){place(u,total);total+=size(u)+gap}total=Math.max(total-gap,canvas.parentElement.clientWidth-40);
  canvas.style.width=(total+32)+'px';canvas.classList.add('tree-positioned');
  for(const row of canvas.querySelectorAll('.tree-row')){let h=0;for(const u of row.querySelectorAll('.tree-unit')){u.style.left=(positions.get(u)||0)+'px';h=Math.max(h,u.offsetHeight)}row.style.height=h+'px'}
  const box=canvas.getBoundingClientRect();svg.setAttribute('width',String(canvas.scrollWidth));svg.setAttribute('height',String(canvas.scrollHeight));svg.replaceChildren();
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
 draw();const sc=canvas.parentElement;sc.scrollLeft=Math.max(0,(sc.scrollWidth-sc.clientWidth)/2);window.addEventListener('resize',draw);window.addEventListener('load',draw);
});
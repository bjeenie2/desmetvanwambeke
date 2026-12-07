document.addEventListener('DOMContentLoaded',()=>{const nav=document.querySelector('header nav'),toggle=document.getElementById('mobile-menu');if(nav&&toggle){document.documentElement.classList.add('mobile-menu-ready');toggle.addEventListener('click',()=>{const open=nav.classList.toggle('mobile-open');toggle.setAttribute('aria-expanded',String(open))})}if('serviceWorker' in navigator)navigator.serviceWorker.register('/family-sw.js',{scope:'/'}).catch(()=>{});let install=null;const b=document.getElementById('install-app'),help=document.getElementById('install-help');window.addEventListener('beforeinstallprompt',e=>{e.preventDefault();install=e;if(b)b.hidden=false});if(b)b.addEventListener('click',async()=>{if(install){await install.prompt();install=null;b.hidden=true}else if(help)help.hidden=false});if(help&&window.matchMedia('(display-mode: standalone)').matches)help.hidden=true;const print=document.getElementById('tree-print');if(print){print.addEventListener('click',()=>{document.body.classList.add('tree-printing');window.print()});window.addEventListener('afterprint',()=>document.body.classList.remove('tree-printing'));}});

// Clear the grouped device alert once the member has handled all notices.
document.addEventListener('DOMContentLoaded', async () => {
  const link = document.querySelector('header nav a[href="?page=notifications"]');
  if (!link || link.querySelector('.notification-count') || !('serviceWorker' in navigator)) return;
  try {
    const registration = await navigator.serviceWorker.getRegistration();
    if (!registration?.getNotifications) return;
    const notices = await registration.getNotifications({tag: 'family-notices'});
    for (const notice of notices) notice.close();
  } catch { /* Notification access differs by browser. */ }
});

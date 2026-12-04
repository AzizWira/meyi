const CACHE='meyi-shell-v1';
self.addEventListener('install',event=>{self.skipWaiting();event.waitUntil(caches.open(CACHE).then(cache=>cache.addAll(['/offline.html','/assets/icon-192.png'])));});
self.addEventListener('activate',event=>{event.waitUntil(Promise.all([self.clients.claim(),caches.keys().then(keys=>Promise.all(keys.filter(k=>k!==CACHE).map(k=>caches.delete(k))))]));});
self.addEventListener('fetch',event=>{
 if(event.request.method!=='GET')return;
 if(event.request.mode==='navigate')event.respondWith(fetch(event.request).catch(()=>caches.match('/offline.html')));
});
self.addEventListener('push',event=>{
 let d={};try{d=event.data.json();}catch{}
 event.waitUntil(self.registration.showNotification(d.title||'Store Meyi',{body:d.body||'Ada kabar untuk pengajuan kamu.',icon:'/assets/icon-192.png',badge:'/assets/icon-192.png',data:{url:d.url||'/app'},tag:d.url||'meyi'}));
});
self.addEventListener('notificationclick',event=>{
 event.notification.close();
 const url=new URL(event.notification.data?.url||'/app',self.location.origin);
 if(url.origin!==self.location.origin)return;
 event.waitUntil(self.clients.matchAll({type:'window',includeUncontrolled:true}).then(async clients=>{
  const client=clients.find(c=>new URL(c.url).origin===url.origin);
  if(client){await client.navigate(url.href);return client.focus();}
  return self.clients.openWindow(url.href);
 }));
});
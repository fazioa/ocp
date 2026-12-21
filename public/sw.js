const CACHE='ocp-shell-v14';
const scopeUrl=new URL('./',self.registration.scope);
const asset=name=>new URL(name,scopeUrl).href;
const SHELL=[asset('./'),asset('app.html'),asset('assets/style.css'),asset('assets/style-extra.css'),asset('assets/login.js'),asset('assets/app.js'),asset('assets/config.js'),asset('assets/logo.png'),asset('assets/icon-192.png'),asset('assets/icon-512.png'),asset('manifest.webmanifest')];
const API_PREFIX=new URL('api/',scopeUrl).pathname;
self.addEventListener('install',e=>e.waitUntil(caches.open(CACHE).then(c=>c.addAll(SHELL))));
self.addEventListener('activate',e=>e.waitUntil(caches.keys().then(keys=>Promise.all(keys.filter(k=>(k.startsWith('osservazione-shell-')||k.startsWith('ocp-shell-'))&&k!==CACHE).map(k=>caches.delete(k))))));
self.addEventListener('fetch',e=>{
  const u=new URL(e.request.url);
  if(e.request.method!=='GET'||u.pathname===API_PREFIX.slice(0,-1)||u.pathname.startsWith(API_PREFIX))return;
  if(u.origin===location.origin)e.respondWith(fetch(e.request).catch(()=>caches.match(e.request).then(hit=>hit||(e.request.mode==='navigate'?caches.match(asset('./')):undefined))));
});

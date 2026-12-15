(() => {
'use strict';
const $ = id => document.getElementById(id);
let token = sessionStorage.getItem('obs_token') || '';
let me = null, map = null, pinLayer = null, userLayer = null, baseLayer = null, satelliteLayer = null;
let pins = new Map(), editMode = false, editTimer = null, shiftActive = false, gpsWatch = null, nativeGpsWatch = null, wakeLockSentinel = null, nativeGpsSequence = 0, pollTimer = null;
let accessMap=null, accessLayer=null, accessPins=[], accessSelected=new Set(), accessUserId=null, hoverDeniedPinIds=null, hoverGuestId=null;
const iconInfo = id => window.APP_ICONS.find(x=>x.id===id) || window.APP_ICONS[0];
const safeColor = color => /^#[0-9a-f]{6}$/i.test(String(color||'')) ? String(color) : '#dc2626';
const displayDateTime = (value,fallback='Data e ora non disponibili') => {if(!value)return fallback;const [d,t='']=String(value).split(' ');return `${d.split('-').reverse().join('/')} ${t.slice(0,5)}`.trim();};
const api = async (path, options={}) => {
  const headers = options.headers || {};
  if (token) headers.Authorization = `Bearer ${token}`;
  if (!(options.body instanceof FormData) && options.body) headers['Content-Type'] = 'application/json';
  const response = await fetch(`${APP_CONFIG.apiBase}${path}`, {...options, headers});
  const data = await response.json().catch(()=>({error:'Risposta non valida dal server'}));
  if (!response.ok) throw new Error(data.error || `Errore HTTP ${response.status}`);
  return data;
};
const coordValue = value => value === '' || value === null || value === undefined ? '' : Number(value).toFixed(6);
const toast = msg => { const el=$('toast'); el.textContent=msg; el.style.display='block'; setTimeout(()=>el.style.display='none',3200); };
const esc = s => String(s ?? '').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
function setLoggedIn(on) {
  $('loginPanel').classList.toggle('hidden',on); $('appPanel').classList.toggle('hidden',!on);
  $('logoutBtn').classList.toggle('hidden',!on);
  $('profileBtn').classList.toggle('hidden',!on);
  $('usersBtn').classList.toggle('hidden',!on||me?.ruolo!=='admin');
  $('shiftBtn').classList.toggle('hidden',!on||me?.ruolo==='ospite');
  $('guestMapSection').classList.toggle('hidden',!on||me?.ruolo!=='admin');
  if (!on) $('who').textContent=''; else $('who').textContent=`${me.nome} · ${roleLabel(me.ruolo)}`;
}
function roleLabel(role){return ({admin:'Admin',ufficio:'Ufficio',operatore:'Operatore',ospite:'Ospite'})[role]||role;}
async function login(e) {
  e.preventDefault(); $('loginError').textContent='';
  try { const r=await api('/login',{method:'POST',body:JSON.stringify({email:$('email').value,password:$('password').value})});
    token=r.token; me=r.user; sessionStorage.setItem('obs_token',token); setLoggedIn(true); initMap(); $('shiftBtn').textContent='Inizio servizio'; await refresh(); startPolling();
  } catch(err){$('loginError').textContent=err.message;}
}
async function logout() {
  try { await api('/logout',{method:'POST'}); } catch {}
  stopGps(); stopPolling(); token=''; me=null; sessionStorage.removeItem('obs_token'); setLoggedIn(false);
  if(map){map.remove();map=null;} pins.clear();
}
function initMap() {
  if(map) return;
  map=L.map('map').setView([43.55,10.31],13);
  baseLayer=L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png',{maxZoom:19,attribution:'© OpenStreetMap contributors'}).addTo(map);
  if(APP_CONFIG.satelliteUrl) satelliteLayer=L.tileLayer(APP_CONFIG.satelliteUrl,{maxZoom:19,attribution:APP_CONFIG.satelliteAttribution});
  pinLayer=L.layerGroup().addTo(map); userLayer=L.layerGroup().addTo(map);
  map.on('click',e=>{ if(editMode && canManagePins()) return; if(canCreatePin() && window.confirm('Creare un pin in questo punto?')) openPinForm(null,e.latlng); });
  $('layerBtn').disabled=!satelliteLayer;
  $('editModeBtn').classList.toggle('hidden',!canManagePins());
  $('newPinBtn').classList.toggle('hidden',!canCreatePin());
  $('usersBtn').classList.toggle('hidden',me?.ruolo!=='admin');
  $('profileBtn').textContent=`Icona ${iconInfo(me?.icona).glyph}`;
  fillPinIconChoices();
  fillUserIconPicker();
}
function canManagePins(){return me && ['admin','ufficio'].includes(me.ruolo);}
function canCreatePin(){return canManagePins() || (me?.ruolo==='operatore' && window.APP_CONFIG.allowOperatorPinCreate===true);}
function fillPinIconChoices(){
  $('pinIcon').innerHTML=window.APP_ICONS.map(i=>`<option value="${esc(i.id)}">${esc(i.glyph)} ${esc(i.label)}</option>`).join('');
}
function fillUserIconPicker(){
  $('iconPicker').innerHTML=window.APP_ICONS.map(i=>`<button type="button" class="icon-choice ${me?.icona===i.id?'selected':''}" data-icon="${esc(i.id)}"><span class="glyph">${esc(i.glyph)}</span><small>${esc(i.label)}</small></button>`).join('');
}
async function loadAdminUsers(){
  try{
    const r=await api('/users');
    $('adminUserList').innerHTML=(r.items||[]).map(u=>`<li data-user-id="${u.id}" data-role="${esc(u.ruolo)}"><span><b>${esc(u.nome)}</b><small>${esc(u.email)} · ${roleLabel(u.ruolo)}${Number(u.attivo)?'':' · Disattivato'}</small></span>${u.ruolo==='ospite'?`<button type="button" class="secondary guest-access-button" data-access-user="${u.id}">Pin visibili</button>`:''}</li>`).join('')||'<li>Nessun utente</li>';
    $('adminUserList').querySelectorAll('[data-access-user]').forEach(b=>b.addEventListener('click',()=>openAccessEditor(Number(b.dataset.accessUser))));
    $('adminUserList').querySelectorAll('li[data-role="ospite"]').forEach(li=>{
      li.addEventListener('pointerenter',()=>{hoverGuestId=Number(li.dataset.userId);previewGuestPins(hoverGuestId);});
      li.addEventListener('pointerleave',clearGuestPreview);
    });
  }catch(err){$('adminUserList').innerHTML=`<li class="error">${esc(err.message)}</li>`;}
}
async function previewGuestPins(id){
  try{const r=await api(`/users/${id}/pins`);if(hoverGuestId!==id)return;hoverDeniedPinIds=new Set((r.allowed||[]).map(Number));pinLayer.clearLayers();drawPins([...pins.values()]);}
  catch(err){toast(err.message);}
}
function clearGuestPreview(){hoverGuestId=null;hoverDeniedPinIds=null;pinLayer.clearLayers();drawPins([...pins.values()]);}
function initAccessMap(){
  if(accessMap)return;
  accessMap=L.map('accessMap').setView([43.55,10.31],12);
  L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png',{maxZoom:19,attribution:'© OpenStreetMap'}).addTo(accessMap);
  accessLayer=L.layerGroup().addTo(accessMap);
}
function renderAccessPins(){
  const q=$('accessPinSearch').value.trim().toLocaleLowerCase('it');
  const visible=accessPins.filter(p=>`${p.titolo} ${p.descrizione||''}`.toLocaleLowerCase('it').includes(q));
  $('accessPinList').innerHTML=visible.map(p=>`<li><label><input type="checkbox" data-pin-id="${p.id}" ${accessSelected.has(Number(p.id))?'checked':''}><span>${esc(p.titolo)}<small>${esc(p.descrizione||'')}</small></span></label></li>`).join('')||'<li>Nessun pin corrispondente</li>';
  $('accessPinList').querySelectorAll('input[data-pin-id]').forEach(c=>c.addEventListener('change',()=>toggleAccessPin(Number(c.dataset.pinId),c.checked)));
  accessLayer.clearLayers();
  for(const p of visible){
    const chosen=accessSelected.has(Number(p.id));const glyph=iconInfo(p.icona).glyph;
    const marker=L.marker([Number(p.lat),Number(p.lng)],{icon:L.divIcon({className:'access-pin-marker',html:`<span class="access-marker ${chosen?'selected':''}" style="--pin-color:${safeColor(p.colore)}">${esc(glyph)}</span>`,iconSize:[32,32],iconAnchor:[16,16]})}).bindTooltip(esc(p.titolo));
    marker.on('click',()=>toggleAccessPin(Number(p.id),!accessSelected.has(Number(p.id))));marker.addTo(accessLayer);
  }
}
function toggleAccessPin(id,selected){if(selected)accessSelected.add(id);else accessSelected.delete(id);renderAccessPins();}
async function openAccessEditor(id){
  try{
    const r=await api(`/users/${id}/pins`);if(r.ruolo!=='ospite'){toast('I permessi pin sono disponibili solo per gli ospiti');return;}
    accessUserId=id;accessPins=r.items||[];accessSelected=new Set((r.allowed||[]).map(Number));
    const user=($('adminUserList').querySelector(`[data-user-id="${id}"] b`)?.textContent)||'ospite';$('accessHeading').textContent=`Pin visibili a ${user}`;
    $('accessPinSearch').value='';initAccessMap();$('accessDialog').showModal();renderAccessPins();
    setTimeout(()=>{accessMap.invalidateSize();if(accessPins.length){const bounds=L.latLngBounds(accessPins.map(p=>[Number(p.lat),Number(p.lng)]));if(bounds.isValid())accessMap.fitBounds(bounds.pad(.12),{maxZoom:14});}},80);
  }catch(err){toast(err.message);}
}
async function saveGuestPinAccess(){
  if(!accessUserId)return;
  try{await api(`/users/${accessUserId}/pins`,{method:'PUT',body:JSON.stringify({pin_ids:[...accessSelected]})});$('accessDialog').close();await loadAdminUsers();toast('Pin autorizzati aggiornati');}
  catch(err){toast(err.message);}
}
function drawPins(items) {
  for(const p of items) {
    pins.set(Number(p.id),p);
    const icon=iconInfo(p.icona);const denied=hoverDeniedPinIds && !hoverDeniedPinIds.has(Number(p.id));const color=denied?'#f1f5f9':safeColor(p.colore);
    const marker=L.marker([Number(p.lat),Number(p.lng)],{draggable:editMode && canManagePins(),icon:L.divIcon({className:'pin-marker',html:`<div class="pin-marker-inner ${denied?'pin-denied':''}" style="--pin-color:${color}"><span>${esc(icon.glyph)}</span></div>`,iconSize:[36,40],iconAnchor:[18,40]})}).bindTooltip(esc(p.titolo),{permanent:true,direction:'top',className:'pin-label',opacity:.95});
    marker.on('click',()=>showPin(p.id));
    marker.on('dragstart',()=>{});
    marker.on('dragend',async ev=>{
      const pos=ev.target.getLatLng();
      if(!window.confirm(`Salvare la nuova posizione?\n${pos.lat.toFixed(6)}, ${pos.lng.toFixed(6)}`)){ev.target.setLatLng([p.lat,p.lng]);return;}
      try { await api(`/pins/${p.id}/move`,{method:'PUT',body:JSON.stringify({lat:pos.lat,lng:pos.lng})}); p.lat=pos.lat;p.lng=pos.lng;toast('Posizione aggiornata e registrata'); }
      catch(err){ev.target.setLatLng([p.lat,p.lng]);toast(err.message);}
    });
    marker.addTo(pinLayer);
  }
}
async function refresh() {
  try {
    const [pr,ur,gr]=await Promise.all([api('/pins'),me?.ruolo==='ospite'?Promise.resolve({items:[]}):api('/positions'),me?.ruolo==='admin'?api('/users'):Promise.resolve({items:[]})]);
    pinLayer.clearLayers(); pins.clear(); drawPins(pr.items || []);
    drawUsers(ur.items || []);
    drawGuestMapUsers(gr.items||[]);
    $('status').textContent=`Aggiornamento ${new Date().toLocaleTimeString()}`;
  } catch(err){ if(err.message.includes('Autentic')) logout(); else $('status').textContent=err.message; }
}
function drawUsers(items) {
  userLayer.clearLayers();const list=$('userList');
  if(!items.length){list.innerHTML='<li class="user-empty">Nessun operatore in servizio</li>';return;}
  list.innerHTML=items.map(u=>{
    const icon=iconInfo(u.icona),hasPosition=u.lat!==null&&u.lat!==undefined&&u.lng!==null&&u.lng!==undefined&&u.aggiornato_il;
    const age=hasPosition?(Date.now()-new Date(String(u.aggiornato_il).replace(' ','T')).getTime())/60000:Infinity;
    const stale=age>2;const stateClass=!hasPosition?'unknown':stale?'stale':'';
    const status=!hasPosition?'In attesa della prima posizione':stale?`Non aggiornata · ${esc(displayDateTime(u.aggiornato_il))}`:`Aggiornato · ${esc(displayDateTime(u.aggiornato_il))}`;
    if(hasPosition){
      const markerIcon=L.divIcon({className:'operator-marker',html:`<div class="operator-marker-inner ${stale?'stale':''}">${esc(icon.glyph)}</div>`,iconSize:[34,34],iconAnchor:[17,17]});
      L.marker([Number(u.lat),Number(u.lng)],{icon:markerIcon}).bindPopup(`<b>${esc(u.nome)}</b><br>${stale?'Non aggiornato':`Aggiornato: ${esc(u.aggiornato_il)}`}`).addTo(userLayer);
    }
    return `<li class="user-row"><span class="location-dot ${stateClass}" aria-hidden="true"></span><span class="user-glyph" aria-hidden="true">${esc(icon.glyph)}</span><span class="user-row-text"><span class="user-row-name">${esc(u.nome)}</span><span class="user-row-time">${status}</span></span></li>`;
  }).join('');
}
function drawGuestMapUsers(items){
  const guests=(items||[]).filter(u=>u.ruolo==='ospite'&&Number(u.attivo));const list=$('guestMapList');
  list.innerHTML=guests.map(u=>`<li class="user-row guest-map-row" data-user-id="${u.id}"><span class="location-dot unknown" aria-hidden="true"></span><span class="user-glyph" aria-hidden="true">${esc(iconInfo(u.icona).glyph)}</span><button type="button" class="guest-map-name" data-guest-id="${u.id}">${esc(u.nome)}</button></li>`).join('')||'<li class="user-empty">Nessun ospite</li>';
  list.querySelectorAll('.guest-map-row').forEach(row=>{
    const id=Number(row.dataset.userId);row.addEventListener('pointerenter',()=>{hoverGuestId=id;previewGuestPins(id);});row.addEventListener('pointerleave',clearGuestPreview);
    row.querySelector('button').addEventListener('click',()=>openAccessEditor(id));
  });
}
function startPolling(){stopPolling();pollTimer=setInterval(refresh,APP_CONFIG.pollMs);}
function stopPolling(){if(pollTimer)clearInterval(pollTimer);pollTimer=null;}
function setEditMode(on) {
  editMode=on; $('editBanner').classList.toggle('hidden',!on); $('editModeBtn').textContent=on?'Esci da modifica':'Modalità modifica';
  pinLayer.clearLayers(); drawPins([...pins.values()]);
  if(editTimer)clearTimeout(editTimer);
  if(on) editTimer=setTimeout(()=>{setEditMode(false);toast('Modalità modifica terminata per inattività');},5*60*1000);
}
function touchEditTimer(){if(editMode){clearTimeout(editTimer);editTimer=setTimeout(()=>setEditMode(false),5*60*1000);}}
function openPinForm(pin,latlng) {
  $('pinForm').dataset.id=pin?.id || '';
  $('pinFormHeading').textContent=pin?'Modifica pin':'Nuovo pin';
  $('pinName').value=pin?.titolo||''; $('pinDescription').value=pin?.descrizione||'';
  $('pinLat').value=coordValue(pin?.lat??latlng?.lat); $('pinLng').value=coordValue(pin?.lng??latlng?.lng);
  $('pinIcon').value=pin?.icona||'pin';$('pinColor').value=safeColor(pin?.colore||'#dc2626');
  $('pinState').value=pin?.stato||'attivo'; $('editDialog').showModal();
}
async function savePin(e) {
  e.preventDefault();
  const id=$('pinForm').dataset.id;
  const body={titolo:$('pinName').value,descrizione:$('pinDescription').value,lat:Number($('pinLat').value),lng:Number($('pinLng').value),stato:$('pinState').value,icona:$('pinIcon').value,colore:$('pinColor').value};
  try { await api(id?`/pins/${id}`:'/pins',{method:id?'PUT':'POST',body:JSON.stringify(body)}); $('editDialog').close();await refresh();toast('Pin salvato'); }
  catch(err){toast(err.message);}
}
async function showPin(id) {
  try {
    const r=await api(`/pins/${id}`), p=r.pin, comments=r.comments||[], photos=r.photos||[];
    $('pinTitle').textContent=p.titolo;
    let html=`<p>${esc(p.descrizione||'Nessuna descrizione')}</p><p><b>Stato:</b> ${esc(p.stato)}</p>`;
    if(canManagePins()) html+=`<button id="editCurrentPin" class="secondary">Modifica pin</button>`;
    html+=`<h3>Fotografie</h3><div id="photoGallery">${photos.map(ph=>`<div><a class="photo-link" id="photo-link-${ph.id}" target="_blank" rel="noopener" aria-label="Apri la fotografia originale in una nuova scheda"><img class="photo" id="photo-${ph.id}" alt="Fotografia del pin"></a><p>${esc(ph.didascalia||'')}<br><small>Scattata: ${esc(displayDateTime(ph.scattata_il,'Data di scatto non rilevata'))}<br>Caricata: ${esc(displayDateTime(ph.data))}</small></p></div>`).join('')||'<p>Nessuna foto</p>'}</div>`;
    if(me?.ruolo!=='ospite') html+=`<form id="photoForm"><label>Aggiungi foto<input type="file" id="photoFile" accept="image/jpeg,image/png,image/webp" required></label><label>Data e ora di scatto<input type="datetime-local" id="captureDate"><small>Se lasciata vuota, si usa la data EXIF quando disponibile.</small></label><label>Didascalia<input id="photoCaption" maxlength="255"></label><button>Carica foto</button></form>`;
    html+=`<h3>Commenti</h3><div>${comments.map(c=>`<div class="comment">${esc(c.testo)}<br><small>${esc(c.autore)} · ${esc(c.data)}</small></div>`).join('')||'<p>Nessun commento</p>'}</div>`;
    if(me?.ruolo!=='ospite') html+=`<form id="commentForm"><label>Nuovo commento<textarea id="commentText" required maxlength="5000"></textarea></label><button>Invia commento</button></form>`;
    html+=`<h3>Naviga qui</h3><div class="actions"><button type="button" id="navGoogle">Google Maps</button><button type="button" id="navWaze" class="secondary">Waze</button><button type="button" id="navApple" class="secondary">Apple Maps</button></div>`;
    $('pinBody').innerHTML=html; $('pinDialog').showModal();
    // Le immagini sono recuperate con Bearer token: un normale src non può inviare l'header Authorization.
    for (const ph of photos) {
      fetch(`${APP_CONFIG.apiBase}/photos/${ph.id}`, {headers:{Authorization:`Bearer ${token}`}})
        .then(res=>{if(!res.ok)throw new Error('Foto non disponibile');return res.blob();})
        .then(blob=>{const img=$(`photo-${ph.id}`),link=$(`photo-link-${ph.id}`);if(img&&link){const url=URL.createObjectURL(blob);img.src=url;link.href=url;}})
        .catch(()=>{const img=$(`photo-${ph.id}`);if(img)img.alt='Impossibile caricare la foto';});
    }
    $('editCurrentPin')?.addEventListener('click',()=>{ $('pinDialog').close();openPinForm(p);});
    $('commentForm')?.addEventListener('submit',async e=>{e.preventDefault();try{await api(`/pins/${id}/comments`,{method:'POST',body:JSON.stringify({testo:$('commentText').value})});await showPin(id);}catch(err){toast(err.message);}});
    $('photoForm')?.addEventListener('submit',async e=>{e.preventDefault();const fd=new FormData();fd.append('photo',$('photoFile').files[0]);fd.append('didascalia',$('photoCaption').value);fd.append('scattata_il',$('captureDate').value);try{await api(`/pins/${id}/photos`,{method:'POST',body:fd});await showPin(id);toast('Foto caricata');}catch(err){toast(err.message);}});
    const dest=`${p.lat},${p.lng}`;
    $('navGoogle').onclick=()=>location.href=`https://www.google.com/maps/dir/?api=1&destination=${dest}`;
    $('navWaze').onclick=()=>location.href=`https://waze.com/ul?ll=${dest}&navigate=yes`;
    $('navApple').onclick=()=>location.href=`https://maps.apple.com/?daddr=${dest}`;
  } catch(err){toast(err.message);}
}
async function shiftStart() {
  try{await api('/shift/start',{method:'POST'});shiftActive=true;$('shiftBtn').textContent='Fine servizio';startGps();toast('Servizio iniziato');}
  catch(err){toast(err.message);}
}
async function shiftEnd() {
  try{await api('/shift/end',{method:'POST'});shiftActive=false;stopGps();$('shiftBtn').textContent='Inizio servizio';await refresh();toast('Servizio terminato');}
  catch(err){toast(err.message);}
}
function startGps() {
  if(me?.ruolo==='ospite')return;
  if(window.Capacitor?.isNativePlatform?.()&&window.ObsBackgroundGeolocation){
    if(nativeGpsWatch!==null)return;
    const sequence=++nativeGpsSequence;nativeGpsWatch='starting';
    Promise.resolve(window.ObsRequestLocationNotificationPermission?.()).catch(()=>{}).then(()=>window.ObsBackgroundGeolocation.addWatcher({
      requestPermissions:true,stale:false,distanceFilter:10,
      backgroundTitle:'Osservazione: condivisione posizione attiva',
      backgroundMessage:'La posizione viene condivisa durante il servizio.'
    },async(location,error)=>{
      if(error){console.warn('Background GPS',error);return;}
      if(!location)return;
      try{await api('/position',{method:'POST',body:JSON.stringify({lat:location.latitude,lng:location.longitude,precisione:location.accuracy})});}
      catch(err){console.warn(err);}
    })).then(id=>{if(sequence!==nativeGpsSequence||!shiftActive){window.ObsBackgroundGeolocation.removeWatcher({id});return;}nativeGpsWatch=id;})
      .catch(err=>{nativeGpsWatch=null;toast(`GPS in background: ${err.message}`);});
    return;
  }
  if(!navigator.geolocation){toast('Geolocalizzazione non supportata');return;}
  if(gpsWatch!==null)return;
  gpsWatch=navigator.geolocation.watchPosition(async pos=>{
    try{await api('/position',{method:'POST',body:JSON.stringify({lat:pos.coords.latitude,lng:pos.coords.longitude,precisione:pos.coords.accuracy})});}
    catch(err){console.warn(err);}
  },err=>toast(`GPS: ${err.message}`),{enableHighAccuracy:true,maximumAge:5000,timeout:15000});
  acquireWakeLock();
}
function acquireWakeLock(){if('wakeLock' in navigator&&!wakeLockSentinel&&document.visibilityState==='visible')navigator.wakeLock.request('screen').then(lock=>{wakeLockSentinel=lock;lock.addEventListener('release',()=>{if(wakeLockSentinel===lock)wakeLockSentinel=null;});}).catch(()=>{});}
function stopGps(){nativeGpsSequence++;if(gpsWatch!==null)navigator.geolocation.clearWatch(gpsWatch);gpsWatch=null;if(nativeGpsWatch&&nativeGpsWatch!=='starting')window.ObsBackgroundGeolocation?.removeWatcher({id:nativeGpsWatch})?.catch(()=>{});nativeGpsWatch=null;if(wakeLockSentinel){wakeLockSentinel.release().catch(()=>{});wakeLockSentinel=null;}}
$('loginForm').addEventListener('submit',login);
$('logoutBtn').addEventListener('click',logout);
$('usersBtn').addEventListener('click',async()=>{await loadAdminUsers();$('usersDialog').showModal();});
$('userForm').addEventListener('submit',async e=>{
  e.preventDefault();$('userFormMessage').textContent='';
  const body={nome:$('userName').value.trim(),email:$('userEmail').value.trim(),ruolo:$('userRole').value,password:$('userPassword').value};
  try{const r=await api('/users',{method:'POST',body:JSON.stringify(body)});$('userForm').reset();$('userRole').dispatchEvent(new Event('change'));await loadAdminUsers();$('userFormMessage').textContent='Utente creato.';if(body.ruolo==='ospite')await openAccessEditor(Number(r.id));}
  catch(err){$('userFormMessage').textContent=err.message;}
});
$('userRole').addEventListener('change',()=>{$('guestRoleHelp').classList.toggle('hidden',$('userRole').value!=='ospite');});
$('accessPinSearch').addEventListener('input',renderAccessPins);
$('saveAccess').addEventListener('click',saveGuestPinAccess);
$('cancelAccess').addEventListener('click',()=>$('accessDialog').close());
$('profileBtn').addEventListener('click',()=>$('iconDialog').showModal());
$('iconPicker').addEventListener('click',async e=>{
  const b=e.target.closest('[data-icon]');if(!b)return;
  try{const r=await api('/me/icon',{method:'PUT',body:JSON.stringify({icona:b.dataset.icon})});me=r.user;$('profileBtn').textContent=`Icona ${iconInfo(me.icona).glyph}`;$('who').textContent=`${me.nome} · ${roleLabel(me.ruolo)}`;fillUserIconPicker();$('iconDialog').close();await refresh();}
  catch(err){toast(err.message);}
});
$('pinForm').addEventListener('submit',savePin);
$('cancelPin').addEventListener('click',()=>$('editDialog').close());
$('newPinBtn').addEventListener('click',()=>{const c=map.getCenter();openPinForm(null,c);});
$('editModeBtn').addEventListener('click',()=>{if(!editMode){if(window.confirm('Attivare la modalità modifica? I pin diventeranno trascinabili.'))setEditMode(true);}else setEditMode(false);});
$('shiftBtn').addEventListener('click',()=>shiftActive?shiftEnd():shiftStart());
$('layerBtn').addEventListener('click',()=>{if(!satelliteLayer)return;if(map.hasLayer(baseLayer)){map.removeLayer(baseLayer);satelliteLayer.addTo(map);$('layerBtn').textContent='Strada';}else{map.removeLayer(satelliteLayer);baseLayer.addTo(map);$('layerBtn').textContent='Satellite';}});
document.addEventListener('pointerdown',touchEditTimer);
document.addEventListener('visibilitychange',()=>{if(document.visibilityState==='visible'&&shiftActive&&me?.ruolo!=='ospite'&&!window.Capacitor?.isNativePlatform?.()){if(gpsWatch===null)startGps();acquireWakeLock();}});
if('serviceWorker' in navigator) navigator.serviceWorker.register(APP_CONFIG.serviceWorkerUrl).catch(()=>{});
(async()=>{
  if(!token){setLoggedIn(false);return;}
  try{const r=await api('/me');me=r.user;setLoggedIn(true);initMap();const sh=await api('/shift/status');shiftActive=!!sh.active;$('shiftBtn').textContent=shiftActive?'Fine servizio':'Inizio servizio';if(shiftActive)startGps();await refresh();startPolling();}
  catch{token='';sessionStorage.removeItem('obs_token');setLoggedIn(false);}
})();
})();

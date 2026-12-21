(() => {
'use strict';
const $ = id => document.getElementById(id);
let token = sessionStorage.getItem('obs_token') || '';
let me = null, map = null, pinLayer = null, userLayer = null, baseLayer = null, satelliteLayer = null;
let pins = new Map(), editMode = false, editTimer = null, shiftActive = false, gpsWatch = null, nativeGpsWatch = null, wakeLockSentinel = null, nativeGpsSequence = 0, pollTimer = null;
let accessMap=null, accessLayer=null, accessPins=[], accessSelected=new Set(), accessUserId=null, hoverDeniedPinIds=null, hoverGuestId=null;
let adminUsersCache=[], editUserId=null, passwordUserId=null, activeAdminTab='users';
let currentInvestigation=null, investigationsCache=[], auditOffset=0, offlineSyncing=false;
let mapSettings={breadcrumbs_enabled:true,breadcrumbs_count:100,breadcrumbs_min_distance_m:10,breadcrumbs_size:4,breadcrumbs_opacity:.65,show_direction:true,show_speed:true,stopped_threshold_kmh:2};
let initialPinsLoaded=false, pinNotifications=[], ignoreNextNotifyPinIds=new Set(), reverseAddressCache=new Map(), currentShownPinId=null, searchMarker=null;
const CORE_TELEGRAM_EVENTS=['login','turno_iniziato','pin_creato','pin_modificato','pin_spostato','commento_creato'];
const iconInfo = id => window.APP_ICONS.find(x=>x.id===id) || window.APP_ICONS[0];
const safeColor = color => /^#[0-9a-f]{6}$/i.test(String(color||'')) ? String(color) : '#dc2626';
const displayDateTime = (value,fallback='Data e ora non disponibili') => {if(!value)return fallback;const [d,t='']=String(value).split(' ');return `${d.split('-').reverse().join('/')} ${t.slice(0,5)}`.trim();};
const api = async (path, options={}) => {
  const headers = options.headers || {};
  if (token) headers.Authorization = `Bearer ${token}`;
  if (!(options.body instanceof FormData) && options.body) headers['Content-Type'] = 'application/json';
  let response;
  try{
    response = await fetch(`${APP_CONFIG.apiBase}${path}`, {...options, headers});
  }catch(err){
    const networkError=new Error('Connessione non disponibile');
    networkError.network=true;
    throw networkError;
  }
  const data = await response.json().catch(()=>({error:'Risposta non valida dal server'}));
  if (!response.ok){
    const httpError=new Error((data.error || `Errore HTTP ${response.status}`) + (data.dettaglio ? ` — ${data.dettaglio}` : ''));
    httpError.status=response.status;
    throw httpError;
  }
  return data;
};
const isQueueableError = err => !!err?.network || [502,503,504].includes(Number(err?.status));
const coordValue = value => value === '' || value === null || value === undefined ? '' : Number(value).toFixed(6);
const toast = msg => { const el=$('toast'); el.textContent=msg; el.style.display='block'; setTimeout(()=>el.style.display='none',3200); };
const esc = s => String(s ?? '').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
const hideSplash = () => {
  const splash=$('splashScreen');
  if(!splash)return;
  splash.classList.add('splash-hide');
  setTimeout(()=>splash.classList.add('hidden'),260);
};
function setLoggedIn(on) {
  if(!on){location.replace('./');return;}
  $('appPanel').classList.remove('hidden');
  $('usersBtn').classList.toggle('hidden',me?.ruolo!=='admin');
  $('investigationsBtn').classList.toggle('hidden',!canManagePins());
  $('shiftBtn').classList.toggle('hidden',me?.ruolo==='ospite');
  $('guestMapSection').classList.toggle('hidden',me?.ruolo!=='admin');
  $('who').textContent=`${me.nome} · ${roleLabel(me.ruolo)}`;
  $('infoVersion').textContent=APP_CONFIG.appVersion||'1.9.3';
  $('infoAuthor').textContent=APP_CONFIG.authorName||'xorse.it';
  $('splashVersionText').textContent=`Versione ${APP_CONFIG.appVersion||'1.9.3'} · ${APP_CONFIG.authorName||'xorse.it'}`;
  hideSplash();
}
function roleLabel(role){return ({admin:'Admin',ufficio:'Ufficio',operatore:'Operatore',ospite:'Ospite'})[role]||role;}
async function logout() {
  try { await api('/logout',{method:'POST'}); } catch {}
  stopGps(); stopPolling(); token=''; me=null; sessionStorage.removeItem('obs_token');
  if(map){map.remove();map=null;} pins.clear();
  location.replace('./');
}
function initMap() {
  if(map) return;
  map=L.map('map').setView([43.55,10.31],13);
  baseLayer=L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png',{maxZoom:19,attribution:'© OpenStreetMap contributors'}).addTo(map);
  satelliteLayer=L.tileLayer(APP_CONFIG.satelliteUrl||'https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}',{maxZoom:19,attribution:APP_CONFIG.satelliteAttribution||'Tiles © Esri'});
  pinLayer=L.layerGroup().addTo(map); userLayer=L.layerGroup().addTo(map);
  map.on('click',e=>{ if(editMode && canManagePins()) return; if(canCreatePin() && window.confirm('Creare un pin in questo punto?')) openPinForm(null,e.latlng); });
  $('layerBtn').disabled=!satelliteLayer;
  $('editModeBtn').classList.toggle('hidden',!canManagePins());
  $('newPinBtn').classList.toggle('hidden',!canCreatePin());
  $('usersBtn').classList.toggle('hidden',me?.ruolo!=='admin');
  $('investigationsBtn').classList.toggle('hidden',!canManagePins());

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
const AUDIT_LABELS = {
  login: 'Accesso',
  login_fallito: 'Accesso fallito',
  logout: 'Disconnessione',
  icona_utente_modificata: 'Icona utente modificata',
  pin_creato: 'Pin creato',
  pin_modificato: 'Pin modificato',
  pin_spostato: 'Pin spostato',
  commento_creato: 'Commento creato',
  foto_caricata: 'Foto caricata',
  turno_iniziato: 'Turno iniziato',
  turno_terminato: 'Turno terminato',
  utente_creato: 'Utente creato',
  utente_modificato: 'Utente modificato',
  utente_eliminato: 'Utente eliminato',
  password_reimpostata: 'Password reimpostata',
  permessi_pin_ospite_modificati: 'Permessi pin ospite',
  retention_configurata: 'Retention configurata',
  retention_eseguita: 'Retention eseguita',
  retention_automatica: 'Retention automatica',
  retention_cron: 'Retention cron',
  mappa_configurata: 'Impostazioni mappa',
  indagine_creata: 'Indagine creata',
  indagine_aperta: 'Indagine aperta',
  indagine_rinominata: 'Indagine rinominata',
  indagine_eliminata: 'Indagine eliminata',
  report_esportato: 'Report esportato',
  backup_scaricato: 'Backup scaricato',
  pin_eliminato: 'Pin eliminato',
};
const auditActionLabel = a => AUDIT_LABELS[a] || a;
function renderUserActions(u){
  const isSelf=Number(u.id)===Number(me?.id);
  const active=Number(u.attivo)===1;
  return [
    u.ruolo==='ospite'?`<button type="button" class="secondary guest-access-button" data-access-user="${u.id}">Pin visibili</button>`:'',
    `<button type="button" class="secondary" data-edit-user="${u.id}">Modifica</button>`,
    `<button type="button" class="secondary" data-password-user="${u.id}">Password</button>`,
    !isSelf?`<button type="button" class="secondary" data-toggle-user="${u.id}">${active?'Disabilita':'Riattiva'}</button>`:'',
    !isSelf?`<button type="button" class="danger" data-delete-user="${u.id}">Elimina</button>`:'',
  ].filter(Boolean).join('');
}
function syncAuditUserSelect(){
  const sel=$('auditUserFilter'); if(!sel)return;
  const cur=sel.value;
  sel.innerHTML='<option value="">Tutti gli utenti</option>'+adminUsersCache.map(u=>`<option value="${u.id}">${esc(u.nome)} (${esc(roleLabel(u.ruolo))})</option>`).join('');
  if([...sel.options].some(o=>o.value===cur))sel.value=cur;
}
async function loadAdminUsers(){
  try{
    const r=await api('/users');
    adminUsersCache=r.items||[];
    syncAuditUserSelect();
    $('adminUserList').innerHTML=adminUsersCache.map(u=>{
      const isSelf=Number(u.id)===Number(me?.id);
      const active=Number(u.attivo)===1;
      const badge=active?'<span class="badge badge-active">Attivo</span>':'<span class="badge badge-disabled">Disabilitato</span>';
      const selfBadge=isSelf?'<span class="badge badge-self">Tu</span>':'';
      return `<li data-user-id="${u.id}" data-role="${esc(u.ruolo)}"><span class="admin-user-info"><b>${esc(u.nome)}</b>${selfBadge}${badge}<small>${esc(u.email)} · ${roleLabel(u.ruolo)} · Creato: ${esc(displayDateTime(u.creato_il,''))}</small></span><span class="user-actions">${renderUserActions(u)}</span></li>`;
    }).join('')||'<li>Nessun utente</li>';
    $('adminUserList').querySelectorAll('[data-access-user]').forEach(b=>b.addEventListener('click',()=>openAccessEditor(Number(b.dataset.accessUser))));
    $('adminUserList').querySelectorAll('[data-edit-user]').forEach(b=>b.addEventListener('click',()=>openUserEdit(Number(b.dataset.editUser))));
    $('adminUserList').querySelectorAll('[data-password-user]').forEach(b=>b.addEventListener('click',()=>openPasswordReset(Number(b.dataset.passwordUser))));
    $('adminUserList').querySelectorAll('[data-toggle-user]').forEach(b=>b.addEventListener('click',()=>toggleUserActive(Number(b.dataset.toggleUser))));
    $('adminUserList').querySelectorAll('[data-delete-user]').forEach(b=>b.addEventListener('click',()=>deleteUser(Number(b.dataset.deleteUser))));
    $('adminUserList').querySelectorAll('li[data-role="ospite"]').forEach(li=>{
      li.addEventListener('pointerenter',()=>{hoverGuestId=Number(li.dataset.userId);previewGuestPins(hoverGuestId);});
      li.addEventListener('pointerleave',clearGuestPreview);
    });
  }catch(err){$('adminUserList').innerHTML=`<li class="error">${esc(err.message)}</li>`;}
}
function openUserEdit(id){
  const u=adminUsersCache.find(x=>Number(x.id)===id); if(!u)return;
  const isSelf=id===Number(me?.id);
  editUserId=id;
  $('editUserName').value=u.nome||'';
  $('editUserEmail').value=u.email||'';
  $('editUserRole').value=u.ruolo||'operatore';
  $('editUserActive').checked=Number(u.attivo)===1;
  $('editUserRole').disabled=isSelf;
  $('editUserActive').disabled=isSelf;
  $('userEditSelfHint').classList.toggle('hidden',!isSelf);
  $('userEditMessage').textContent='';
  $('userEditDialog').showModal();
}
async function saveUserEdit(e){
  e.preventDefault(); if(!editUserId)return;
  $('userEditMessage').textContent='';
  const body={
    nome:$('editUserName').value.trim(),
    email:$('editUserEmail').value.trim(),
    ruolo:$('editUserRole').value,
    attivo:$('editUserActive').checked?1:0,
  };
  try{
    await api(`/users/${editUserId}`,{method:'PUT',body:JSON.stringify(body)});
    if(editUserId===Number(me?.id)){
      me.nome=body.nome; me.email=body.email;
      $('who').textContent=`${me.nome} · ${roleLabel(me.ruolo)}`;
    }
    $('userEditDialog').close();
    await loadAdminUsers();
    await refresh();
    toast('Utente aggiornato');
  }catch(err){$('userEditMessage').textContent=err.message;}
}
async function toggleUserActive(id){
  const u=adminUsersCache.find(x=>Number(x.id)===id); if(!u)return;
  const nextActive=Number(u.attivo)?0:1;
  if(!nextActive && !window.confirm(`Disabilitare l'account "${u.nome}"?\n\nLe sessioni attive e l'eventuale turno aperto verranno chiusi.`))return;
  try{
    await api(`/users/${id}`,{method:'PUT',body:JSON.stringify({nome:u.nome,email:u.email,ruolo:u.ruolo,attivo:nextActive})});
    await loadAdminUsers();
    await refresh();
    toast(nextActive?'Utente riattivato':'Utente disabilitato');
  }catch(err){toast(err.message);}
}
async function deleteUser(id){
  const u=adminUsersCache.find(x=>Number(x.id)===id); if(!u)return;
  if(!window.confirm(`Eliminare definitivamente l'utente "${u.nome}" (${u.email})?\n\nL'account e i suoi turni saranno rimossi. Eventuali pin, foto, commenti e log storici resteranno conservati senza autore collegato.`))return;
  try{
    await api(`/users/${id}`,{method:'DELETE'});
    await loadAdminUsers();
    await refresh();
    toast('Utente eliminato');
  }catch(err){toast(err.message);}
}
function openPasswordReset(id){
  const u=adminUsersCache.find(x=>Number(x.id)===id); if(!u)return;
  passwordUserId=id;
  $('passwordDialogHeading').textContent=`Reimposta password · ${u.nome}`;
  const inp=$('resetPasswordInput');
  inp.value=''; inp.type='password';
  $('toggleResetPasswordBtn').textContent='Mostra';
  $('passwordFormMessage').textContent='';
  $('passwordDialog').showModal();
}
function generateRandomPassword(len=16){
  const chars='ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789!@#$%&*-_';
  const buf=new Uint32Array(len);
  crypto.getRandomValues(buf);
  return Array.from(buf,v=>chars[v%chars.length]).join('');
}
async function savePasswordReset(e){
  e.preventDefault(); if(!passwordUserId)return;
  $('passwordFormMessage').textContent='';
  const password=$('resetPasswordInput').value;
  try{
    const r=await api(`/users/${passwordUserId}/password`,{method:'PUT',body:JSON.stringify({password})});
    $('passwordDialog').close();
    if(r.self_revoked){
      toast('Password aggiornata. Effettua di nuovo l\'accesso.');
      await logout();
      return;
    }
    toast('Password reimpostata e sessioni revocate');
  }catch(err){$('passwordFormMessage').textContent=err.message;}
}
function formatAuditDetails(raw){
  if(!raw)return '';
  try{
    const obj=typeof raw==='string'?JSON.parse(raw):raw;
    if(!obj||typeof obj!=='object'||!Object.keys(obj).length)return '';
    return JSON.stringify(obj);
  }catch{return String(raw);}
}
async function loadAuditLogs(append=false){
  const list=$('auditLogList');
  if(!append){auditOffset=0;list.innerHTML='<li>Caricamento…</li>';}
  const moreBtn=$('auditMoreBtn');
  if(moreBtn)moreBtn.disabled=true;
  try{
    const params=new URLSearchParams();
    const limit=Number($('auditLimit').value||100);
    params.set('limit',String(limit));
    params.set('offset',String(auditOffset));
    const action=$('auditActionFilter').value; if(action)params.set('azione',action);
    const uid=$('auditUserFilter').value; if(uid)params.set('user_id',uid);
    const q=$('auditSearch').value.trim(); if(q)params.set('q',q);
    const r=await api(`/maintenance/audit?${params.toString()}`);
    const sel=$('auditActionFilter'), cur=sel.value;
    sel.innerHTML='<option value="">Tutte le azioni</option>'+(r.actions||[]).map(a=>`<option value="${esc(a)}">${esc(auditActionLabel(a))} (${esc(a)})</option>`).join('');
    if([...sel.options].some(o=>o.value===cur))sel.value=cur;
    const items=r.items||[];
    const html=items.map(a=>{
      const actor=a.utente?esc(a.utente):(a.user_id?`Utente #${a.user_id}`:'Sistema / Utente eliminato');
      const target=a.tipo_oggetto?`${esc(a.tipo_oggetto)}${a.oggetto_id?` #${a.oggetto_id}`:''}`:'—';
      const details=formatAuditDetails(a.dettagli);
      const ipShort=a.ip_hash?`<span title="IP hash: ${esc(a.ip_hash)}">IP: ${esc(String(a.ip_hash).slice(0,10))}…</span>`:'';
      return `<li><div class="audit-row-head"><span class="audit-action-badge" title="${esc(a.azione)}">${esc(auditActionLabel(a.azione))}</span><span>${esc(displayDateTime(a.data))}</span></div><div class="audit-meta"><span><b>Utente:</b> ${actor}</span><span><b>Oggetto:</b> ${target}</span>${ipShort}</div>${details?`<div class="audit-details">${esc(details)}</div>`:''}</li>`;
    }).join('');
    if(append&&items.length)list.insertAdjacentHTML('beforeend',html);
    else if(!append)list.innerHTML=html||'<li>Nessun evento corrispondente ai filtri.</li>';
    auditOffset+=items.length;
    if(moreBtn){
      moreBtn.classList.toggle('hidden',!r.has_more);
      moreBtn.disabled=false;
    }
  }catch(err){
    if(!append)list.innerHTML=`<li class="error">${esc(err.message)}</li>`;
    else toast(err.message);
    if(moreBtn)moreBtn.disabled=false;
  }
}
function renderRetentionStats(settings, stats){
  const el=$('retentionStats'); if(!el)return;
  const labels={
    position_log:'Storico posizioni (position_log)',
    audit_logs:'Registro audit (audit_logs)',
    login_attempts:'Tentativi login (login_attempts)',
    auth_tokens_expired:'Token scaduti (auth_tokens)',
  };
  const cards=Object.entries(labels).map(([k,label])=>{
    const st=stats?.[k]||{total:0,oldest:null};
    return `<div class="retention-stat-card"><strong>${esc(label)}</strong><div>Record: <b>${Number(st.total||0)}</b></div><small>Più vecchio: ${esc(displayDateTime(st.oldest,'Nessuno'))}</small></div>`;
  }).join('');
  const lastRun=settings?.last_run_at?displayDateTime(settings.last_run_at):'Mai eseguita';
  const sum=settings?.last_summary?Object.entries(settings.last_summary).map(([k,v])=>`${k}: ${v}`).join(', '):'—';
  el.innerHTML=`<h4>Stato archivio</h4><p class="hint">Ultima pulizia: <b>${esc(lastRun)}</b> · Rimossi: ${esc(sum)}</p><div class="retention-stat-grid">${cards}</div>`;
}
async function loadRetention(){
  $('retentionMessage').textContent='';
  try{
    const r=await api('/maintenance/retention');
    const s=r.settings||{};
    $('retentionPosDays').value=s.position_log_days??0;
    $('retentionAuditDays').value=s.audit_logs_days??0;
    $('retentionLoginDays').value=s.login_attempts_days??1;
    $('retentionTokenDays').value=s.auth_tokens_expired_days??1;
    $('retentionAutoEnabled').checked=!!s.auto_enabled;
    const warn=$('retentionSchemaWarning');
    const ready=!!s.schema_ready;
    warn.classList.toggle('hidden',ready);
    warn.textContent=ready?'':'Tabella app_settings non trovata: esegui database/upgrade-v1.5.sql per salvare le impostazioni da interfaccia.';
    $('retentionForm').querySelector('button[type="submit"]').disabled=!ready;
    renderRetentionStats(s,r.stats);
  }catch(err){$('retentionMessage').textContent=err.message;}
}
async function saveRetention(e){
  e.preventDefault(); $('retentionMessage').textContent='';
  const body={
    position_log_days:Number($('retentionPosDays').value),
    audit_logs_days:Number($('retentionAuditDays').value),
    login_attempts_days:Number($('retentionLoginDays').value),
    auth_tokens_expired_days:Number($('retentionTokenDays').value),
    auto_enabled:$('retentionAutoEnabled').checked,
  };
  try{
    const r=await api('/maintenance/retention',{method:'PUT',body:JSON.stringify(body)});
    renderRetentionStats(r.settings,r.stats);
    $('retentionMessage').textContent='Impostazioni salvate.';
    toast('Impostazioni di retention salvate');
  }catch(err){$('retentionMessage').textContent=err.message;}
}
async function runRetentionNow(){
  if(!window.confirm('Eseguire subito la pulizia dei dati oltre i giorni di retention configurati?'))return;
  $('retentionMessage').textContent='';
  try{
    const r=await api('/maintenance/retention/run',{method:'POST'});
    renderRetentionStats(r.settings,r.stats);
    const del=r.result?.deleted||{};
    const total=Object.values(del).reduce((a,b)=>a+Number(b||0),0);
    $('retentionMessage').textContent=`Pulizia completata (${total} record rimossi).`;
    toast(`Pulizia retention completata (${total} record rimossi)`);
  }catch(err){$('retentionMessage').textContent=err.message;}
}
function renderTelegramEvents(available, selected){
  const box=$('telegramEventsGrid'); if(!box)return;
  const set=new Set(selected||[]);
  box.innerHTML=Object.entries(available||{}).map(([key,label])=>`<label class="checkbox-row telegram-event-item"><input type="checkbox" name="tgEvent" value="${esc(key)}" ${set.has(key)?'checked':''}><span>${esc(label)}</span></label>`).join('');
}
async function loadTelegramSettings(){
  $('telegramMessage').textContent='';
  try{
    const r=await api('/maintenance/telegram');
    const s=r.settings||{};
    $('telegramEnabled').checked=!!s.enabled;
    $('telegramToken').value='';
    $('telegramClearToken').checked=false;
    $('telegramClearTokenWrap').classList.toggle('hidden',!s.has_token);
    $('telegramTokenStatus').textContent=s.has_token?`Token salvato (${s.token_preview}) — lascia vuoto per mantenerlo.`:'Nessun token salvato.';
    $('telegramChatId').value=s.chat_id||'';
    renderTelegramEvents(s.available_events||{}, s.events||[]);
    const warn=$('telegramSchemaWarning');
    const ready=!!s.schema_ready;
    warn.classList.toggle('hidden',ready);
    warn.textContent=ready?'':'Tabella app_settings non trovata: esegui database/upgrade-v1.5.sql per salvare la configurazione Telegram.';
    $('telegramForm').querySelector('button[type="submit"]').disabled=!ready;
  }catch(err){$('telegramMessage').textContent=err.message;}
}
async function saveTelegramSettings(e){
  e.preventDefault(); $('telegramMessage').textContent='';
  const events=[...document.querySelectorAll('#telegramEventsGrid input[name="tgEvent"]:checked')].map(i=>i.value);
  const body={
    enabled:$('telegramEnabled').checked,
    bot_token:$('telegramToken').value.trim(),
    clear_token:$('telegramClearToken').checked,
    chat_id:$('telegramChatId').value.trim(),
    events,
  };
  try{
    const r=await api('/maintenance/telegram',{method:'PUT',body:JSON.stringify(body)});
    const s=r.settings||{};
    $('telegramToken').value='';
    $('telegramClearToken').checked=false;
    $('telegramClearTokenWrap').classList.toggle('hidden',!s.has_token);
    $('telegramTokenStatus').textContent=s.has_token?`Token salvato (${s.token_preview}) — lascia vuoto per mantenerlo.`:'Nessun token salvato.';
    $('telegramMessage').textContent='Configurazione Telegram salvata.';
    toast('Configurazione Telegram salvata');
  }catch(err){$('telegramMessage').textContent=err.message;}
}
async function testTelegramSettings(){
  $('telegramMessage').textContent='';
  const body={
    bot_token:$('telegramToken').value.trim(),
    chat_id:$('telegramChatId').value.trim(),
  };
  try{
    await api('/maintenance/telegram/test',{method:'POST',body:JSON.stringify(body)});
    $('telegramMessage').textContent='Messaggio di test inviato con successo.';
    toast('Messaggio Telegram di test inviato');
  }catch(err){$('telegramMessage').textContent=err.message;}
}

async function loadMapSettings(){
  $('mapSettingsMessage').textContent='';
  try{
    const r=await api('/maintenance/map');
    const s=r.settings||{};
    mapSettings={...mapSettings,...s};
    $('mapShowDirection').checked=!!s.show_direction;
    $('mapShowSpeed').checked=!!s.show_speed;
    $('mapBreadcrumbsEnabled').checked=!!s.breadcrumbs_enabled;
    $('mapBreadcrumbsCount').value=s.breadcrumbs_count??100;
    $('mapBreadcrumbsMinDistance').value=s.breadcrumbs_min_distance_m??10;
    $('mapBreadcrumbsSize').value=s.breadcrumbs_size??4;
    $('mapBreadcrumbsOpacity').value=s.breadcrumbs_opacity??.65;
    $('mapStoppedThreshold').value=s.stopped_threshold_kmh??2;
    const warn=$('mapSettingsSchemaWarning');
    const ready=!!s.schema_ready;
    warn.classList.toggle('hidden',ready);
    warn.textContent=ready?'':'Tabella app_settings non trovata: esegui database/upgrade-v1.5.sql per salvare le impostazioni della mappa.';
    $('mapSettingsForm').querySelector('button[type="submit"]').disabled=!ready;
  }catch(err){$('mapSettingsMessage').textContent=err.message;}
}
async function saveMapSettings(e){
  e.preventDefault();$('mapSettingsMessage').textContent='';
  const body={
    show_direction:$('mapShowDirection').checked,
    show_speed:$('mapShowSpeed').checked,
    breadcrumbs_enabled:$('mapBreadcrumbsEnabled').checked,
    breadcrumbs_count:Number($('mapBreadcrumbsCount').value),
    breadcrumbs_min_distance_m:Number($('mapBreadcrumbsMinDistance').value),
    breadcrumbs_size:Number($('mapBreadcrumbsSize').value),
    breadcrumbs_opacity:Number($('mapBreadcrumbsOpacity').value),
    stopped_threshold_kmh:Number($('mapStoppedThreshold').value),
  };
  try{
    const r=await api('/maintenance/map',{method:'PUT',body:JSON.stringify(body)});
    mapSettings={...mapSettings,...(r.settings||body)};
    $('mapSettingsMessage').textContent='Impostazioni mappa salvate.';
    toast('Impostazioni mappa salvate');
    await refresh();
  }catch(err){$('mapSettingsMessage').textContent=err.message;}
}
function setAdminTab(tab){
  activeAdminTab=tab;
  document.querySelectorAll('.admin-tab').forEach(b=>{
    const on=b.dataset.adminTab===tab;
    b.classList.toggle('active',on);
    b.setAttribute('aria-selected',on?'true':'false');
  });
  $('adminTabUsers').classList.toggle('hidden',tab!=='users');
  $('adminTabAudit').classList.toggle('hidden',tab!=='audit');
  $('adminTabRetention').classList.toggle('hidden',tab!=='retention');
  $('adminTabTelegram').classList.toggle('hidden',tab!=='telegram');
  $('adminTabMap').classList.toggle('hidden',tab!=='map');
  if(tab==='users')loadAdminUsers();
  else if(tab==='audit')loadAuditLogs(false);
  else if(tab==='retention')loadRetention();
  else if(tab==='telegram')loadTelegramSettings();
  else if(tab==='map')loadMapSettings();
}
async function previewGuestPins(id){
  try{const r=await api(`/users/${id}/pins`);if(hoverGuestId!==id)return;hoverDeniedPinIds=new Set((r.allowed||[]).map(Number));redrawPins();}
  catch(err){toast(err.message);}
}
function clearGuestPreview(){hoverGuestId=null;hoverDeniedPinIds=null;redrawPins();}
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
    const marker=L.marker([Number(p.lat),Number(p.lng)],{icon:L.divIcon({className:'access-pin-marker',html:`<span class="access-marker ${chosen?'selected':''}" style="--pin-color:${safeColor(p.colore)}">${esc(glyph)}</span>`,iconSize:[32,32],iconAnchor:[16,16],tooltipAnchor:[0,-18]})}).bindTooltip(esc(p.titolo),{direction:'top',offset:[0,-2]});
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
function renderNotifications(){
  const unread=pinNotifications.filter(n=>!n.read).length;
  for(const badge of [$('notifBadge'),$('notifBadgeParams'),$('notifBadgeMenu')]){
    if(!badge)continue;
    badge.textContent=String(unread);
    badge.classList.toggle('hidden',unread===0);
  }
  const list=$('notifList');
  if(!pinNotifications.length){list.innerHTML='<li class="user-empty">Nessuna notifica recente</li>';return;}
  list.innerHTML=pinNotifications.map(n=>`<li class="notif-item ${n.read?'':'unread'}"><button type="button" class="notif-item-btn" data-notif-id="${n.id}"><span class="notif-kind">${n.type==='added'?'Nuovo pin':'Pin modificato'}</span><b>${esc(n.title)}</b><small>${esc(n.time)}</small></button></li>`).join('');
  list.querySelectorAll('[data-notif-id]').forEach(btn=>btn.addEventListener('click',()=>{
    const item=pinNotifications.find(x=>x.id===Number(btn.dataset.notifId));
    if(!item)return;
    item.read=true;
    renderNotifications();
    $('notifDialog').close();
    if(map && item.lat!==undefined && item.lng!==undefined)map.setView([Number(item.lat),Number(item.lng)],Math.max(map.getZoom(),16));
    showPin(item.pinId);
  }));
}
function notifyPinEvents(events){
  if(!events.length)return;
  for(const ev of events){
    pinNotifications.unshift(ev);
  }
  if(pinNotifications.length>50)pinNotifications.length=50;
  renderNotifications();
  const summary=events.length===1?(events[0].type==='added'?`Nuovo pin: ${events[0].title}`:`Pin modificato: ${events[0].title}`):`${events.length} aggiornamenti sui pin`;
  toast(summary);
  if(localStorage.getItem('ocp_browser_notif')==='1' && 'Notification' in window && Notification.permission==='granted'){
    try{
      const n=new Notification('OCP – Aggiornamento pin',{body:summary,icon:'./assets/icon-192.png',tag:'ocp-pin-update'});
      n.onclick=()=>{window.focus();if(events.length===1){if(map)map.setView([Number(events[0].lat),Number(events[0].lng)],Math.max(map.getZoom(),16));showPin(events[0].pinId);}n.close();};
    }catch{}
  }
}
function detectPinChanges(items){
  if(!initialPinsLoaded){initialPinsLoaded=true;return;}
  const nowStr=new Date().toLocaleTimeString('it-IT',{hour:'2-digit',minute:'2-digit',second:'2-digit'});
  const events=[];
  for(const p of items){
    const pid=Number(p.id);
    if(ignoreNextNotifyPinIds.has(pid)){ignoreNextNotifyPinIds.delete(pid);continue;}
    const prev=pins.get(pid);
    if(!prev){
      events.push({id:Date.now()+Math.random(),pinId:pid,type:'added',title:p.titolo,lat:p.lat,lng:p.lng,time:nowStr,read:false});
    }else if(prev.modificato_il!==p.modificato_il || prev.titolo!==p.titolo || prev.stato!==p.stato || Number(prev.lat)!==Number(p.lat) || Number(prev.lng)!==Number(p.lng)){
      events.push({id:Date.now()+Math.random(),pinId:pid,type:'updated',title:p.titolo,lat:p.lat,lng:p.lng,time:nowStr,read:false});
    }
  }
  ignoreNextNotifyPinIds.clear();
  notifyPinEvents(events);
}
async function searchGeocode(query, listEl, onPick){
  const q=String(query||'').trim();
  if(q.length<2){toast('Inserisci almeno 2 caratteri per cercare un indirizzo');return;}
  listEl.classList.remove('hidden');
  listEl.innerHTML='<li class="address-status">Ricerca in corso…</li>';
  try{
    const r=await api(`/geocode/search?q=${encodeURIComponent(q)}`);
    const items=r.items||[];
    if(!items.length){listEl.innerHTML='<li class="address-status">Nessun indirizzo trovato</li>';return;}
    listEl.innerHTML=items.map((it,idx)=>`<li><button type="button" class="address-pick" data-idx="${idx}">${esc(it.display_name)}</button></li>`).join('');
    listEl.querySelectorAll('.address-pick').forEach(btn=>btn.addEventListener('click',()=>{
      const item=items[Number(btn.dataset.idx)];
      listEl.classList.add('hidden');
      onPick(item);
    }));
  }catch(err){listEl.innerHTML=`<li class="address-status error">${esc(err.message)}</li>`;}
}
async function reverseGeocode(lat, lng){
  const key=`${Number(lat).toFixed(5)},${Number(lng).toFixed(5)}`;
  if(reverseAddressCache.has(key))return reverseAddressCache.get(key);
  const r=await api(`/geocode/reverse?lat=${encodeURIComponent(lat)}&lng=${encodeURIComponent(lng)}`);
  const addr=r.address||r.display_name||'Indirizzo non disponibile';
  reverseAddressCache.set(key,addr);
  return addr;
}
function focusSearchedLocation(item){
  if(!map)return;
  const lat=Number(item.lat), lng=Number(item.lng);
  map.setView([lat,lng],17);
  if(searchMarker){map.removeLayer(searchMarker);searchMarker=null;}
  const shortTitle=String(item.display_name||'').split(',')[0].trim();
  const canCreate=canCreatePin();
  const html=`<div class="search-popup"><b>${esc(item.display_name)}</b>${canCreate?'<div class="actions compact-actions"><button type="button" id="createPinFromSearchBtn">Imposta pin qui</button></div>':''}</div>`;
  searchMarker=L.marker([lat,lng]).addTo(map).bindPopup(html).openPopup();
  setTimeout(()=>{
    document.getElementById('createPinFromSearchBtn')?.addEventListener('click',()=>{
      map.closePopup();
      openPinForm(null,{lat,lng},shortTitle);
    });
  },20);
}
// --- Coda offline -----------------------------------------------------------
// Posizioni, nuovi pin e commenti che falliscono per rete (o 502/503/504)
// vengono accodati in localStorage e reinviati in ordine al ritorno online.
// Gli errori HTTP 4xx non vengono accodati: al sync vengono scartati.
const OFFLINE_QUEUE_KEY='ocp_offline_queue';
function loadOfflineQueue(){
  try{const q=JSON.parse(localStorage.getItem(OFFLINE_QUEUE_KEY)||'[]');return Array.isArray(q)?q:[];}catch{return [];}
}
function saveOfflineQueue(queue){
  try{localStorage.setItem(OFFLINE_QUEUE_KEY,JSON.stringify(queue));}catch{}
  updateOfflineIndicator(queue);
}
function updateOfflineIndicator(queue=loadOfflineQueue()){
  const el=$('offlineQueueStatus');if(!el)return;
  el.classList.toggle('hidden',!queue.length);
  el.textContent=queue.length?`Offline: ${queue.length} element${queue.length===1?'o':'i'} in coda`:'';
}
function enqueueOffline(type,path,payload){
  let queue=loadOfflineQueue();
  if(type==='position')queue=queue.filter(item=>item.type!=='position');
  queue.push({type,path,payload,queued_at:new Date().toISOString()});
  saveOfflineQueue(queue);
}
async function sendOrQueue(type,path,payload){
  try{
    return await api(path,{method:'POST',body:JSON.stringify(payload)});
  }catch(err){
    if(isQueueableError(err)){enqueueOffline(type,path,payload);return {queued:true};}
    throw err;
  }
}
async function syncOfflineQueue(){
  if(offlineSyncing||!token)return;
  let queue=loadOfflineQueue();
  if(!queue.length){updateOfflineIndicator(queue);return;}
  offlineSyncing=true;
  let synced=0,discarded=0,pinSynced=false;
  try{
    while(queue.length){
      const item=queue[0];
      try{
        const res=await api(item.path,{method:'POST',body:JSON.stringify(item.payload)});
        if(item.type==='pin'){pinSynced=true;if(res?.id)ignoreNextNotifyPinIds.add(Number(res.id));}
        queue.shift();synced++;
      }catch(err){
        if(isQueueableError(err))break;
        // 4xx (es. turno terminato per una posizione, pin eliminato per un
        // commento): l'elemento non potra' mai riuscire, si scarta.
        queue.shift();discarded++;
      }
      saveOfflineQueue(queue);
    }
  }finally{
    offlineSyncing=false;
    saveOfflineQueue(queue);
  }
  if(synced)toast(`Sincronizzati ${synced} elementi offline${discarded?`, ${discarded} scartati`:''}`);
  else if(discarded)toast(`${discarded} elementi offline scartati (non piu' validi)`);
  if(pinSynced)await refresh();
}
// --- Download autenticato (export, backup) ----------------------------------
async function downloadFile(path,fallbackName){
  let response;
  try{
    response=await fetch(`${APP_CONFIG.apiBase}${path}`,{headers:token?{Authorization:`Bearer ${token}`}:{}});
  }catch{throw new Error('Connessione non disponibile');}
  if(!response.ok){
    const data=await response.json().catch(()=>({}));
    throw new Error((data.error||`Errore HTTP ${response.status}`)+(data.dettaglio?` — ${data.dettaglio}`:''));
  }
  const disposition=response.headers.get('Content-Disposition')||'';
  const match=disposition.match(/filename="?([^";]+)"?/);
  const blob=await response.blob();
  const url=URL.createObjectURL(blob);
  const a=document.createElement('a');
  a.href=url;a.download=match?match[1]:fallbackName;
  document.body.appendChild(a);a.click();a.remove();
  setTimeout(()=>URL.revokeObjectURL(url),4000);
}
// --- Indagini ----------------------------------------------------------------
function renderCurrentInvestigation(){
  const chip=$('currentInvestigation');if(!chip)return;
  chip.classList.toggle('hidden',!currentInvestigation);
  chip.textContent=currentInvestigation?currentInvestigation.nome:'';
}
async function loadInvestigations(){
  const r=await api('/investigations');
  investigationsCache=r.items||[];
  currentInvestigation=r.current||null;
  renderCurrentInvestigation();
  return r;
}
function renderInvestigationsList(){
  const list=$('investigationsList');
  list.innerHTML=investigationsCache.map(inv=>{
    const isCurrent=currentInvestigation&&Number(inv.id)===Number(currentInvestigation.id);
    return `<li><div class="investigation-info"><b>${esc(inv.nome)}</b>${isCurrent?'<span class="badge badge-current">Corrente</span>':''}<small>${Number(inv.pin_count||0)} pin</small></div><div class="investigation-actions">${isCurrent?'':`<button type="button" class="secondary" data-open-investigation="${inv.id}">Apri</button>`}<button type="button" class="secondary" data-rename-investigation="${inv.id}">Rinomina</button><button type="button" class="danger" data-delete-investigation="${inv.id}">Elimina</button></div></li>`;
  }).join('')||'<li>Nessuna indagine: creane una qui sopra.</li>';
  list.querySelectorAll('[data-open-investigation]').forEach(b=>b.addEventListener('click',()=>openInvestigation(Number(b.dataset.openInvestigation))));
  list.querySelectorAll('[data-rename-investigation]').forEach(b=>b.addEventListener('click',()=>renameInvestigation(Number(b.dataset.renameInvestigation))));
  list.querySelectorAll('[data-delete-investigation]').forEach(b=>b.addEventListener('click',()=>deleteInvestigation(Number(b.dataset.deleteInvestigation))));
}
async function refreshInvestigationsDialog(){
  $('investigationsMessage').textContent='';
  try{await loadInvestigations();renderInvestigationsList();}
  catch(err){$('investigationsMessage').textContent=err.message;}
}
async function afterInvestigationChange(message){
  // I pin della nuova indagine non devono generare notifiche "nuovo pin".
  initialPinsLoaded=false;
  await loadInvestigations();
  renderInvestigationsList();
  await refresh();
  if(message)toast(message);
}
async function openInvestigation(id){
  try{
    await api(`/investigations/${id}/open`,{method:'POST'});
    await afterInvestigationChange('Indagine aperta');
  }catch(err){$('investigationsMessage').textContent=err.message;}
}
async function renameInvestigation(id){
  const inv=investigationsCache.find(i=>Number(i.id)===id);
  const name=window.prompt('Nuovo nome dell\'indagine:',inv?inv.nome:'');
  if(name===null)return;
  if(!name.trim()){$('investigationsMessage').textContent='Nome indagine non valido';return;}
  try{
    await api(`/investigations/${id}`,{method:'PUT',body:JSON.stringify({nome:name.trim()})});
    await loadInvestigations();renderInvestigationsList();
    toast('Indagine rinominata');
  }catch(err){$('investigationsMessage').textContent=err.message;}
}
async function deleteInvestigation(id){
  const inv=investigationsCache.find(i=>Number(i.id)===id);
  const pinCount=Number(inv?.pin_count||0);
  if(!window.confirm(`Eliminare definitivamente l'indagine "${inv?inv.nome:id}"?\n\nVerranno cancellati anche tutti i suoi ${pinCount} pin, con commenti, fotografie e storico. L'operazione non è reversibile.`))return;
  try{
    const r=await api(`/investigations/${id}`,{method:'DELETE'});
    await afterInvestigationChange(`Indagine eliminata (${Number(r.pin_eliminati||0)} pin cancellati)`);
  }catch(err){$('investigationsMessage').textContent=err.message;}
}
// --- Filtri pin ---------------------------------------------------------------
function filteredPins(){
  const q=$('pinFilterSearch').value.trim().toLocaleLowerCase('it');
  const state=$('pinFilterState').value;
  const icon=$('pinFilterIcon').value;
  return [...pins.values()].filter(p=>{
    if(state&&p.stato!==state)return false;
    if(icon&&(p.icona||'pin')!==icon)return false;
    if(q&&!`${p.titolo} ${p.descrizione||''}`.toLocaleLowerCase('it').includes(q))return false;
    return true;
  });
}
function redrawPins(){
  if(!pinLayer)return;
  const visible=filteredPins();
  pinLayer.clearLayers();
  drawPins(visible);
  $('pinFilterCount').textContent=`${visible.length} di ${pins.size} pin`;
}
function syncPinFilterIcons(items){
  const sel=$('pinFilterIcon');if(!sel)return;
  const current=sel.value;
  const present=[...new Set(items.map(p=>p.icona||'pin'))];
  sel.innerHTML='<option value="">Tutte le icone</option>'+present.map(id=>{const info=iconInfo(id);return `<option value="${esc(id)}">${esc(info.glyph)} ${esc(info.label)}</option>`;}).join('');
  if(present.includes(current))sel.value=current;
}
function drawPins(items) {
  for(const p of items) {
    pins.set(Number(p.id),p);
    const icon=iconInfo(p.icona);const denied=hoverDeniedPinIds && !hoverDeniedPinIds.has(Number(p.id));const color=denied?'#f1f5f9':safeColor(p.colore);
    const marker=L.marker([Number(p.lat),Number(p.lng)],{draggable:editMode && canManagePins(),icon:L.divIcon({className:'pin-marker',html:`<div class="pin-marker-inner ${denied?'pin-denied':''}" style="--pin-color:${color}"><span>${esc(icon.glyph)}</span></div>`,iconSize:[36,40],iconAnchor:[18,40],tooltipAnchor:[0,-50]})}).bindTooltip(esc(p.titolo),{permanent:true,direction:'top',offset:[0,-4],className:'pin-label',opacity:.95});
    marker.on('click',()=>showPin(p.id));
    marker.on('dragstart',()=>{});
    marker.on('dragend',async ev=>{
      const pos=ev.target.getLatLng();
      if(!window.confirm(`Salvare la nuova posizione?\n${pos.lat.toFixed(6)}, ${pos.lng.toFixed(6)}`)){ev.target.setLatLng([p.lat,p.lng]);return;}
      try { ignoreNextNotifyPinIds.add(Number(p.id)); await api(`/pins/${p.id}/move`,{method:'PUT',body:JSON.stringify({lat:pos.lat,lng:pos.lng})}); p.lat=pos.lat;p.lng=pos.lng;toast('Posizione aggiornata e registrata'); }
      catch(err){ignoreNextNotifyPinIds.delete(Number(p.id));ev.target.setLatLng([p.lat,p.lng]);toast(err.message);}
    });
    marker.addTo(pinLayer);
  }
}
async function refresh() {
  try {
    if(loadOfflineQueue().length&&navigator.onLine)await syncOfflineQueue();
    const previousInvestigationId=currentInvestigation?.id??null;
    const [pr,ur,gr,ir]=await Promise.all([api('/pins'),me?.ruolo==='ospite'?Promise.resolve({items:[]}):api('/positions'),me?.ruolo==='admin'?api('/users'):Promise.resolve({items:[]}),api('/investigations').catch(()=>null)]);
    if(ir){
      investigationsCache=ir.items||[];
      currentInvestigation=ir.current||null;
      renderCurrentInvestigation();
      if(previousInvestigationId!==null&&Number(previousInvestigationId)!==Number(currentInvestigation?.id??-1))initialPinsLoaded=false;
    }
    const items=pr.items || [];
    detectPinChanges(items);
    pins.clear(); items.forEach(item=>pins.set(Number(item.id),item));
    syncPinFilterIcons(items);
    redrawPins();
    if(ur.map_settings)mapSettings={...mapSettings,...ur.map_settings};
    drawUsers(ur.items || []);
    drawGuestMapUsers(gr.items||[]);
    $('status').textContent=`Aggiornamento ${new Date().toLocaleTimeString()}`;
  } catch(err){ if(err.message.includes('Autentic')) logout(); else $('status').textContent=err.message; }
}
const USER_TRAIL_COLORS=['#16a34a','#2563eb','#dc2626','#9333ea','#ea580c','#0891b2','#db2777','#65a30d'];
function userTrailColor(user){if(user&&/^#[0-9a-f]{6}$/i.test(String(user.colore||'')))return user.colore;const userId=user?.user_id??user;return USER_TRAIL_COLORS[Math.abs(Number(userId)||0)%USER_TRAIL_COLORS.length];}
function formatSpeedKmh(value){
  const n=Number(value);
  if(!Number.isFinite(n))return '— km/h';
  return `${n<10?n.toFixed(1).replace('.',','):Math.round(n)} km/h`;
}
function drawUsers(items) {
  userLayer.clearLayers();const list=$('userList');
  if(!items.length){list.innerHTML='<li class="user-empty">Nessun operatore in servizio</li>';return;}
  // Prima le briciole, cosi' restano sotto le icone correnti.
  if(mapSettings.breadcrumbs_enabled){
    for(const u of items){
      const crumbs=Array.isArray(u.briciole)?u.briciole:[];
      const color=userTrailColor(u);
      crumbs.forEach((c,idx)=>{
        const ageRatio=crumbs.length>1?idx/(crumbs.length-1):1;
        const opacity=Math.max(.12,Number(mapSettings.breadcrumbs_opacity??.65)*(.25+.75*ageRatio));
        L.circleMarker([Number(c.lat),Number(c.lng)],{
          radius:Number(mapSettings.breadcrumbs_size||4),
          color:'#ffffff',weight:1,fillColor:color,fillOpacity:opacity,opacity,
          interactive:true,
        }).bindTooltip(`${esc(u.nome)} · ${esc(displayDateTime(c.data))} · ${esc(formatSpeedKmh(c.velocita_kmh))}`,{direction:'top'})
          .addTo(userLayer);
      });
    }
  }
  list.innerHTML=items.map(u=>{
    const icon=iconInfo(u.icona),hasPosition=u.lat!==null&&u.lat!==undefined&&u.lng!==null&&u.lng!==undefined&&u.aggiornato_il;
    const age=hasPosition?(Date.now()-new Date(String(u.aggiornato_il).replace(' ','T')).getTime())/60000:Infinity;
    const stale=age>2;const stateClass=!hasPosition?'unknown':stale?'stale':'';
    const moving=hasPosition&&!stale&&!!u.in_movimento;
    const stopped=hasPosition&&!stale&&!moving;
    const speedLabel=hasPosition?formatSpeedKmh(u.velocita_kmh):'';
    const movementLabel=!hasPosition?'':stale?'posizione non aggiornata':moving?`in movimento · ${speedLabel}`:`fermo · ${speedLabel}`;
    const status=!hasPosition?'In attesa della prima posizione':stale?`Non aggiornata · ${esc(displayDateTime(u.aggiornato_il))}`:`Aggiornato · ${esc(displayDateTime(u.aggiornato_il))} · ${esc(movementLabel)}`;
    if(hasPosition){
      const heading=Number(u.direzione_gradi);
      const showArrow=mapSettings.show_direction&&moving&&Number.isFinite(heading);
      const arrow=showArrow?`<span class="operator-direction-arrow" style="transform:translate(-50%,-50%) rotate(${heading}deg) translateY(-21px)" aria-hidden="true"></span>`:'';
      const stop=stopped?'<span class="operator-stop-overlay" aria-hidden="true"><span>STOP</span></span>':'';
      const speed=mapSettings.show_speed?`<span class="operator-speed-label">${esc(speedLabel)}</span>`:'';
      const markerIcon=L.divIcon({
        className:'operator-marker',
        html:`<div class="operator-marker-wrap ${stale?'stale':''} ${moving?'moving':'stopped'}">${arrow}<div class="operator-marker-inner ${stale?'stale':''}" style="border-color:${userTrailColor(u)}"><span class="operator-glyph">${esc(icon.glyph)}</span>${stop}</div>${speed}</div>`,
        iconSize:[58,58],iconAnchor:[29,29],
      });
      const popupState=stale?'Non aggiornato':moving?`In movimento · ${esc(speedLabel)}`:`Fermo · ${esc(speedLabel)}`;
      L.marker([Number(u.lat),Number(u.lng)],{icon:markerIcon})
        .bindPopup(`<b>${esc(u.nome)}</b><br>${popupState}<br>Aggiornato: ${esc(displayDateTime(u.aggiornato_il))}`)
        .addTo(userLayer);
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
  redrawPins();
  if(editTimer)clearTimeout(editTimer);
  if(on) editTimer=setTimeout(()=>{setEditMode(false);toast('Modalità modifica terminata per inattività');},5*60*1000);
}
function touchEditTimer(){if(editMode){clearTimeout(editTimer);editTimer=setTimeout(()=>setEditMode(false),5*60*1000);}}
function openPinForm(pin,latlng,suggestedTitle='') {
  $('pinForm').dataset.id=pin?.id || '';
  $('pinFormHeading').textContent=pin?'Modifica pin':'Nuovo pin';
  $('pinAddressSearch').value='';
  $('pinAddressResults').classList.add('hidden');
  $('pinAddressResults').innerHTML='';
  $('pinName').value=pin?.titolo||suggestedTitle||''; $('pinDescription').value=pin?.descrizione||'';
  $('pinLat').value=coordValue(pin?.lat??latlng?.lat); $('pinLng').value=coordValue(pin?.lng??latlng?.lng);
  $('pinIcon').value=pin?.icona||'pin';$('pinColor').value=safeColor(pin?.colore||'#dc2626');
  $('pinState').value=pin?.stato||'attivo';
  $('deletePinBtn').classList.toggle('hidden',!(pin&&editMode&&canManagePins()));
  $('editDialog').showModal();
}
async function savePin(e) {
  e.preventDefault();
  const id=$('pinForm').dataset.id;
  if(id)ignoreNextNotifyPinIds.add(Number(id));
  const parseCoord=value=>Number(String(value).trim().replace(',','.'));
  const lat=parseCoord($('pinLat').value),lng=parseCoord($('pinLng').value);
  if(!Number.isFinite(lat)||!Number.isFinite(lng)){toast('Coordinate non valide');return;}
  const body={titolo:$('pinName').value,descrizione:$('pinDescription').value,lat,lng,stato:$('pinState').value,icona:$('pinIcon').value,colore:$('pinColor').value};
  try {
    const res=id?await api(`/pins/${id}`,{method:'PUT',body:JSON.stringify(body)}):await sendOrQueue('pin','/pins',body);
    if(!id && res?.id)ignoreNextNotifyPinIds.add(Number(res.id));
    $('editDialog').close();
    if(res?.queued){toast('Offline: pin in coda, verrà salvato al ritorno della connessione');return;}
    await refresh();toast('Pin salvato');
  }
  catch(err){if(id)ignoreNextNotifyPinIds.delete(Number(id));toast(err.message);}
}

async function deletePin() {
  const id=$('pinForm').dataset.id;
  if(!id||!editMode||!canManagePins())return;
  const title=$('pinName').value.trim()||'questo pin';
  if(!window.confirm(`Eliminare definitivamente il pin "${title}"?\n\nVerranno rimossi anche commenti, fotografie e storico degli spostamenti. L'operazione non è reversibile.`))return;
  try {
    await api(`/pins/${id}`,{method:'DELETE'});
    pins.delete(Number(id));
    $('editDialog').close();
    if($('pinDialog').open)$('pinDialog').close();
    await refresh();
    toast('Pin eliminato');
  } catch(err){ toast(err.message); }
}
async function showPin(id) {
  try {
    currentShownPinId=Number(id);
    const r=await api(`/pins/${id}`), p=r.pin, comments=r.comments||[], photos=r.photos||[];
    $('pinTitle').textContent=p.titolo;
    let html=`<p>${esc(p.descrizione||'Nessuna descrizione')}</p><p><b>Indirizzo:</b> <span id="pinAddress">Rilevamento indirizzo…</span></p><p><b>Coordinate:</b> ${esc(Number(p.lat).toFixed(6))}, ${esc(Number(p.lng).toFixed(6))}</p><p><b>Stato:</b> ${esc(p.stato)}</p>`;
    if(canManagePins()) html+=`<button id="editCurrentPin" class="secondary">Modifica pin</button>`;
    html+=`<h3>Fotografie</h3><div id="photoGallery">${photos.map(ph=>`<div><a class="photo-link" id="photo-link-${ph.id}" target="_blank" rel="noopener" aria-label="Apri la fotografia originale in una nuova scheda"><img class="photo" id="photo-${ph.id}" alt="Fotografia del pin"></a><p>${esc(ph.didascalia||'')}<br><small>Scattata: ${esc(displayDateTime(ph.scattata_il,'Data di scatto non rilevata'))}<br>Caricata: ${esc(displayDateTime(ph.data))}</small></p></div>`).join('')||'<p>Nessuna foto</p>'}</div>`;
    if(me?.ruolo!=='ospite') html+=`<form id="photoForm"><label>Aggiungi foto<input type="file" id="photoFile" accept="image/jpeg,image/png,image/webp" required></label><label>Data e ora di scatto<input type="datetime-local" id="captureDate"><small>Se lasciata vuota, si usa la data EXIF quando disponibile.</small></label><label>Didascalia<input id="photoCaption" maxlength="255"></label><button>Carica foto</button></form>`;
    html+=`<h3>Commenti</h3><div>${comments.map(c=>`<div class="comment">${esc(c.testo)}<br><small>${esc(c.autore)} · ${esc(c.data)}</small></div>`).join('')||'<p>Nessun commento</p>'}</div>`;
    if(me?.ruolo!=='ospite') html+=`<form id="commentForm"><label>Nuovo commento<textarea id="commentText" required maxlength="5000"></textarea></label><button>Invia commento</button></form>`;
    html+=`<h3>Naviga qui</h3><div class="actions"><button type="button" id="navGoogle">Google Maps</button><button type="button" id="navWaze" class="secondary">Waze</button><button type="button" id="navApple" class="secondary">Apple Maps</button></div>`;
    $('pinBody').innerHTML=html; $('pinDialog').showModal();
    reverseGeocode(p.lat,p.lng)
      .then(addr=>{if(currentShownPinId===Number(id) && $('pinAddress'))$('pinAddress').textContent=addr;})
      .catch(()=>{if(currentShownPinId===Number(id) && $('pinAddress'))$('pinAddress').textContent='Indirizzo non disponibile';});
    // Le immagini sono recuperate con Bearer token: un normale src non può inviare l'header Authorization.
    for (const ph of photos) {
      fetch(`${APP_CONFIG.apiBase}/photos/${ph.id}`, {headers:{Authorization:`Bearer ${token}`}})
        .then(res=>{if(!res.ok)throw new Error('Foto non disponibile');return res.blob();})
        .then(blob=>{const img=$(`photo-${ph.id}`),link=$(`photo-link-${ph.id}`);if(img&&link){const url=URL.createObjectURL(blob);img.src=url;link.href=url;}})
        .catch(()=>{const img=$(`photo-${ph.id}`);if(img)img.alt='Impossibile caricare la foto';});
    }
    $('editCurrentPin')?.addEventListener('click',()=>{ $('pinDialog').close();openPinForm(p);});
    $('commentForm')?.addEventListener('submit',async e=>{e.preventDefault();try{const res=await sendOrQueue('comment',`/pins/${id}/comments`,{testo:$('commentText').value});if(res?.queued){$('commentText').value='';toast('Offline: commento in coda, verrà inviato al ritorno della connessione');}else await showPin(id);}catch(err){toast(err.message);}});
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
      backgroundTitle:'OCP: condivisione posizione attiva',
      backgroundMessage:'La posizione viene condivisa durante il servizio.'
    },async(location,error)=>{
      if(error){console.warn('Background GPS',error);return;}
      if(!location)return;
      try{await sendOrQueue('position','/position',{lat:location.latitude,lng:location.longitude,precisione:location.accuracy,velocita_ms:Number.isFinite(location.speed)?location.speed:null,direzione_gradi:Number.isFinite(location.bearing)?location.bearing:(Number.isFinite(location.heading)?location.heading:null)});}
      catch(err){console.warn(err);}
    })).then(id=>{if(sequence!==nativeGpsSequence||!shiftActive){window.ObsBackgroundGeolocation.removeWatcher({id});return;}nativeGpsWatch=id;})
      .catch(err=>{nativeGpsWatch=null;toast(`GPS in background: ${err.message}`);});
    return;
  }
  if(!navigator.geolocation){toast('Geolocalizzazione non supportata');return;}
  if(gpsWatch!==null)return;
  gpsWatch=navigator.geolocation.watchPosition(async pos=>{
    try{await sendOrQueue('position','/position',{lat:pos.coords.latitude,lng:pos.coords.longitude,precisione:pos.coords.accuracy,velocita_ms:Number.isFinite(pos.coords.speed)?pos.coords.speed:null,direzione_gradi:Number.isFinite(pos.coords.heading)?pos.coords.heading:null});}
    catch(err){console.warn(err);}
  },err=>toast(`GPS: ${err.message}`),{enableHighAccuracy:true,maximumAge:5000,timeout:15000});
  acquireWakeLock();
}
function acquireWakeLock(){if('wakeLock' in navigator&&!wakeLockSentinel&&document.visibilityState==='visible')navigator.wakeLock.request('screen').then(lock=>{wakeLockSentinel=lock;lock.addEventListener('release',()=>{if(wakeLockSentinel===lock)wakeLockSentinel=null;});}).catch(()=>{});}
function stopGps(){nativeGpsSequence++;if(gpsWatch!==null)navigator.geolocation.clearWatch(gpsWatch);gpsWatch=null;if(nativeGpsWatch&&nativeGpsWatch!=='starting')window.ObsBackgroundGeolocation?.removeWatcher({id:nativeGpsWatch})?.catch(()=>{});nativeGpsWatch=null;if(wakeLockSentinel){wakeLockSentinel.release().catch(()=>{});wakeLockSentinel=null;}}
$('logoutBtn').addEventListener('click',logout);
$('infoBtn').addEventListener('click',()=>$('infoDialog').showModal());
$('notifBtn').addEventListener('click',()=>{
  renderNotifications();
  if($('iconDialog').open)$('iconDialog').close();
  $('notifDialog').showModal();
});
$('browserNotifToggle').addEventListener('change',async e=>{
  const box=e.target;
  if(!box.checked){localStorage.setItem('ocp_browser_notif','0');return;}
  if(!('Notification' in window)){box.checked=false;toast('Notifiche browser non supportate');return;}
  const perm=await Notification.requestPermission();
  if(perm==='granted'){localStorage.setItem('ocp_browser_notif','1');toast('Notifiche browser attivate');}
  else{box.checked=false;localStorage.setItem('ocp_browser_notif','0');toast('Permesso notifiche non concesso');}
});
$('markAllReadBtn').addEventListener('click',()=>{pinNotifications.forEach(n=>n.read=true);renderNotifications();});
$('clearNotifBtn').addEventListener('click',()=>{pinNotifications=[];renderNotifications();});
$('mapAddressForm').addEventListener('submit',e=>{e.preventDefault();searchGeocode($('mapAddressInput').value,$('mapAddressResults'),focusSearchedLocation);});
$('mapAddressInput').addEventListener('input',()=>{if(!$('mapAddressInput').value.trim())$('mapAddressResults').classList.add('hidden');});
$('pinAddressSearchBtn').addEventListener('click',()=>searchGeocode($('pinAddressSearch').value,$('pinAddressResults'),item=>{
  $('pinLat').value=coordValue(item.lat);
  $('pinLng').value=coordValue(item.lng);
  if(!$('pinName').value.trim())$('pinName').value=String(item.display_name||'').split(',')[0].trim();
  if(map)map.setView([Number(item.lat),Number(item.lng)],17);
}));
$('pinAddressSearch').addEventListener('keydown',e=>{if(e.key==='Enter'){e.preventDefault();$('pinAddressSearchBtn').click();}});
$('telegramForm').addEventListener('submit',saveTelegramSettings);
$('telegramTestBtn').addEventListener('click',testTelegramSettings);
$('tgSelectAllBtn').addEventListener('click',()=>document.querySelectorAll('#telegramEventsGrid input[name="tgEvent"]').forEach(c=>c.checked=true));
$('tgSelectCoreBtn').addEventListener('click',()=>document.querySelectorAll('#telegramEventsGrid input[name="tgEvent"]').forEach(c=>c.checked=CORE_TELEGRAM_EVENTS.includes(c.value)));
$('tgSelectNoneBtn').addEventListener('click',()=>document.querySelectorAll('#telegramEventsGrid input[name="tgEvent"]').forEach(c=>c.checked=false));
$('usersBtn').addEventListener('click',()=>{setAdminTab('users');$('usersDialog').showModal();});
document.querySelectorAll('.admin-tab').forEach(b=>b.addEventListener('click',()=>setAdminTab(b.dataset.adminTab)));
$('userForm').addEventListener('submit',async e=>{
  e.preventDefault();$('userFormMessage').textContent='';
  const body={nome:$('userName').value.trim(),email:$('userEmail').value.trim(),ruolo:$('userRole').value,password:$('userPassword').value};
  try{const r=await api('/users',{method:'POST',body:JSON.stringify(body)});$('userForm').reset();$('userRole').dispatchEvent(new Event('change'));$('newUserDetails').open=false;await loadAdminUsers();$('userFormMessage').textContent='Utente creato.';toast('Utente creato');if(body.ruolo==='ospite')await openAccessEditor(Number(r.id));}
  catch(err){$('userFormMessage').textContent=err.message;}
});
$('userEditForm').addEventListener('submit',saveUserEdit);
$('cancelUserEdit').addEventListener('click',()=>$('userEditDialog').close());
$('closeUserEdit').addEventListener('click',()=>$('userEditDialog').close());
$('passwordForm').addEventListener('submit',savePasswordReset);
$('cancelPasswordReset').addEventListener('click',()=>$('passwordDialog').close());
$('closePasswordReset').addEventListener('click',()=>$('passwordDialog').close());
$('toggleResetPasswordBtn').addEventListener('click',()=>{
  const inp=$('resetPasswordInput');
  const show=inp.type==='password';
  inp.type=show?'text':'password';
  $('toggleResetPasswordBtn').textContent=show?'Nascondi':'Mostra';
});
$('generatePasswordBtn').addEventListener('click',()=>{
  const inp=$('resetPasswordInput');
  inp.value=generateRandomPassword(16);
  inp.type='text';
  $('toggleResetPasswordBtn').textContent='Nascondi';
});
$('auditRefreshBtn').addEventListener('click',()=>loadAuditLogs(false));
$('auditActionFilter').addEventListener('change',()=>loadAuditLogs(false));
$('auditUserFilter').addEventListener('change',()=>loadAuditLogs(false));
$('auditLimit').addEventListener('change',()=>loadAuditLogs(false));
$('auditSearch').addEventListener('keydown',e=>{if(e.key==='Enter'){e.preventDefault();loadAuditLogs(false);}});
$('auditMoreBtn').addEventListener('click',()=>loadAuditLogs(true));
$('backupBtn').addEventListener('click',async()=>{
  const btn=$('backupBtn');btn.disabled=true;$('backupMessage').textContent='';
  try{await downloadFile('/maintenance/backup','backup-ocp.zip');toast('Backup scaricato');}
  catch(err){$('backupMessage').textContent=err.message;}
  finally{btn.disabled=false;}
});
$('retentionForm').addEventListener('submit',saveRetention);
$('mapSettingsForm').addEventListener('submit',saveMapSettings);
const diagBtn=$('diagnosticsBtn'); if(diagBtn)diagBtn.addEventListener('click',async()=>{const out=$('diagnosticsOutput');out.textContent='Caricamento…';try{const r=await api('/maintenance/diagnostics');out.textContent=JSON.stringify(r.diagnostics,null,2);}catch(err){out.textContent=err.message;}});
$('runRetentionBtn').addEventListener('click',runRetentionNow);
$('userRole').addEventListener('change',()=>{$('guestRoleHelp').classList.toggle('hidden',$('userRole').value!=='ospite');});
$('accessPinSearch').addEventListener('input',renderAccessPins);
$('saveAccess').addEventListener('click',saveGuestPinAccess);
$('cancelAccess').addEventListener('click',()=>$('accessDialog').close());
function closeMainMenu(){$('mainMenu').classList.add('hidden');$('mainMenuBtn').setAttribute('aria-expanded','false');}
$('mainMenuBtn').addEventListener('click',e=>{e.stopPropagation();const menu=$('mainMenu');const open=menu.classList.toggle('hidden')===false;$('mainMenuBtn').setAttribute('aria-expanded',String(open));});
document.addEventListener('click',e=>{if(!$('mainMenu').classList.contains('hidden')&&!e.target.closest('.main-menu-wrap'))closeMainMenu();});
document.addEventListener('keydown',e=>{if(e.key==='Escape')closeMainMenu();});
document.querySelectorAll('.main-menu-item').forEach(b=>b.addEventListener('click',closeMainMenu));
$('profileBtn').addEventListener('click',()=>{
  $('userColor').value=/^#[0-9a-f]{6}$/i.test(String(me?.colore||''))?me.colore:'#2563eb';
  $('userColorMessage').textContent='';
  $('browserNotifToggle').checked=localStorage.getItem('ocp_browser_notif')==='1' && 'Notification' in window && Notification.permission==='granted';
  $('iconDialog').showModal();
});
$('saveUserColorBtn').addEventListener('click',async()=>{
  try{const r=await api('/me/preferences',{method:'PUT',body:JSON.stringify({colore:$('userColor').value})});me=r.user;$('userColorMessage').textContent='';toast('Colore salvato');await refresh();}
  catch(err){$('userColorMessage').textContent=err.message;}
});
$('iconPicker').addEventListener('click',async e=>{
  const b=e.target.closest('[data-icon]');if(!b)return;
  try{const r=await api('/me/icon',{method:'PUT',body:JSON.stringify({icona:b.dataset.icon})});me=r.user;$('who').textContent=`${me.nome} · ${roleLabel(me.ruolo)}`;fillUserIconPicker();$('iconDialog').close();await refresh();}
  catch(err){toast(err.message);}
});
$('pinForm').addEventListener('submit',savePin);
$('cancelPin').addEventListener('click',()=>$('editDialog').close());
$('deletePinBtn').addEventListener('click',deletePin);
$('newPinBtn').addEventListener('click',()=>{const c=map.getCenter();openPinForm(null,c);});
$('editModeBtn').addEventListener('click',()=>{if(!editMode){if(window.confirm('Attivare la modalità modifica? I pin diventeranno trascinabili.'))setEditMode(true);}else setEditMode(false);});
$('shiftBtn').addEventListener('click',()=>shiftActive?shiftEnd():shiftStart());
$('layerBtn').addEventListener('click',()=>{if(!satelliteLayer)return;if(map.hasLayer(baseLayer)){map.removeLayer(baseLayer);satelliteLayer.addTo(map);$('layerBtn').textContent='Strada';}else{map.removeLayer(satelliteLayer);baseLayer.addTo(map);$('layerBtn').textContent='Satellite';}});
document.addEventListener('pointerdown',touchEditTimer);
document.addEventListener('visibilitychange',()=>{if(document.visibilityState==='visible'&&shiftActive&&me?.ruolo!=='ospite'&&!window.Capacitor?.isNativePlatform?.()){if(gpsWatch===null)startGps();acquireWakeLock();}});
$('investigationsBtn').addEventListener('click',async()=>{$('investigationsDialog').showModal();await refreshInvestigationsDialog();});
$('newInvestigationForm').addEventListener('submit',async e=>{
  e.preventDefault();
  const name=$('newInvestigationName').value.trim();
  if(!name)return;
  try{
    await api('/investigations',{method:'POST',body:JSON.stringify({nome:name})});
    $('newInvestigationName').value='';
    await afterInvestigationChange(`Indagine "${name}" aperta`);
  }catch(err){$('investigationsMessage').textContent=err.message;}
});
$('exportCsvBtn').addEventListener('click',async()=>{try{await downloadFile('/export/report?format=csv','report.csv');toast('Report CSV scaricato');}catch(err){$('investigationsMessage').textContent=err.message;}});
$('exportPdfBtn').addEventListener('click',async()=>{try{await downloadFile('/export/report?format=pdf','report.pdf');toast('Report PDF scaricato');}catch(err){$('investigationsMessage').textContent=err.message;}});
$('pinFilterSearch').addEventListener('input',redrawPins);
$('pinFilterState').addEventListener('change',redrawPins);
$('pinFilterIcon').addEventListener('change',redrawPins);
$('pinFilterReset').addEventListener('click',()=>{$('pinFilterSearch').value='';$('pinFilterState').value='';$('pinFilterIcon').value='';redrawPins();});
window.addEventListener('online',()=>{syncOfflineQueue();});
updateOfflineIndicator();
if('serviceWorker' in navigator) navigator.serviceWorker.register(APP_CONFIG.serviceWorkerUrl).catch(()=>{});
(async()=>{
  if(!token){location.replace('./');return;}
  try{const r=await api('/me');me=r.user;setLoggedIn(true);initMap();const sh=await api('/shift/status');shiftActive=!!sh.active;$('shiftBtn').textContent=shiftActive?'Fine servizio':'Inizio servizio';if(shiftActive)startGps();await syncOfflineQueue();await refresh();startPolling();}
  catch{token='';sessionStorage.removeItem('obs_token');location.replace('./');}
})();
})();

// Satellite opzionale. Verificare termini e attribuzione del provider prima dell'attivazione.
const appRoot = new URL('./', document.baseURI);
window.APP_CONFIG = {
  appName: 'OCP',
  appVersion: '1.8.3',
  // Personalizza il nome autore mostrato nella pagina di accesso e nella finestra Info.
  authorName: 'xorse.it',
  apiBase: window.OBSERVAZIONE_API_BASE || new URL('api', appRoot).pathname.replace(/\/$/, ''),
  serviceWorkerUrl: new URL('sw.js', appRoot).pathname,
  pollMs: 8000,
  allowOperatorPinCreate: false,
  satelliteUrl: null, // Es. 'https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}'
  satelliteAttribution: 'Tiles © Esri'
};
window.APP_ICONS = [
  ['user','👤','Persona'],['person','🧍','In piedi'],['group','👥','Gruppo'],['eye','👁️','Osservazione'],
  ['car','🚗','Auto'],['taxi','🚕','Taxi'],['van','🚐','Furgone'],['truck','🚚','Camion'],['bus','🚌','Autobus'],
  ['motorcycle','🏍️','Moto'],['bicycle','🚲','Bicicletta'],['walk','🚶','A piedi'],['run','🏃','Corsa'],['train','🚆','Treno'],
  ['boat','🚤','Barca'],['plane','✈️','Aereo'],['camera','📷','Fotocamera'],['shield','🛡️','Scudo'],['star','⭐','Stella'],
  ['flag','🚩','Bandiera'],['pin','📍','Segnaposto'],['home','🏠','Casa'],['building','🏢','Edificio'],['shop','🏪','Negozio'],
  ['factory','🏭','Fabbrica'],['school','🏫','Scuola'],['hospital','🏥','Ospedale'],['roadwork','🚧','Lavori'],['parking','🅿️','Parcheggio'],
  ['warning','⚠️','Attenzione'],['info','ℹ️','Informazioni'],['search','🔎','Ricerca'],['key','🔑','Chiave'],['tools','🛠️','Attrezzi'],
  ['fuel','⛽','Carburante'],['cart','🛒','Carrello'],['dog','🐕','Cane'],['heart','❤️','Cuore'],['check','✅','Confermato'],['target','🎯','Obiettivo']
].map(([id,glyph,label])=>({id,glyph,label}));

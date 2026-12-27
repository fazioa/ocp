<?php
declare(strict_types=1);
ini_set('display_errors','0');
ini_set('log_errors','1');

// Intestazioni di sicurezza anche sulle risposte API/download, nel caso
// mod_headers non sia attivo: stesse policy di public/.htaccess.
header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
header("Content-Security-Policy: default-src 'self'; script-src 'self' https://unpkg.com; style-src 'self' 'unsafe-inline' https://unpkg.com; img-src 'self' data: blob: https://tile.openstreetmap.org https://*.tile.openstreetmap.org https://server.arcgisonline.com; font-src 'self' data:; connect-src 'self'; worker-src 'self'; manifest-src 'self'; object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'; upgrade-insecure-requests");
header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: strict-origin-when-cross-origin');
header('Permissions-Policy: geolocation=(self), camera=(self), microphone=(), payment=(), usb=()');
header('Cross-Origin-Opener-Policy: same-origin');
header('Cross-Origin-Resource-Policy: same-origin');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function out(int $status, array $data): never { http_response_code($status); echo json_encode($data, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES); exit; }
function body(): array {
  $raw=file_get_contents('php://input');
  if($raw===false||trim($raw)==='')return [];
  $v=json_decode($raw,true);
  if(!is_array($v))out(422,['error'=>'Corpo della richiesta JSON non valido']);
  return $v;
}
function need(bool $ok,string $msg='Dati non validi'): void { if(!$ok) out(422,['error'=>$msg]); }
function role(array $u,array $roles): void { if(!in_array($u['ruolo'],$roles,true)) out(403,['error'=>'Operazione non autorizzata']); }
function allowedIcons(): array { return ['user','person','group','eye','car','taxi','van','truck','bus','motorcycle','bicycle','walk','run','train','boat','plane','camera','shield','star','flag','pin','home','building','shop','factory','school','hospital','roadwork','parking','warning','info','search','key','tools','fuel','cart','dog','heart','check','target']; }
function iconInput(mixed $value,string $fallback='pin'): string { $value=trim((string)($value??''));if($value==='')$value=$fallback;need(in_array($value,allowedIcons(),true),'Icona non valida');return $value; }
function pinColor(mixed $value,string $fallback='#dc2626'): string { $value=trim((string)($value??''));if($value==='')$value=$fallback;need((bool)preg_match('/^#[0-9a-fA-F]{6}$/',$value),'Colore non valido');return strtolower($value); }
function authorizationHeader(): string {
  foreach(['HTTP_AUTHORIZATION','REDIRECT_HTTP_AUTHORIZATION'] as $key)if(!empty($_SERVER[$key]))return (string)$_SERVER[$key];
  if(function_exists('getallheaders'))foreach(getallheaders() as $name=>$value)if(strcasecmp((string)$name,'Authorization')===0)return (string)$value;
  return '';
}
function currentTokenHash(): ?string {
  $auth=authorizationHeader();
  if(!preg_match('/^Bearer\s+([A-Fa-f0-9]{64})\s*$/i',$auth,$m))return null;
  return hash('sha256',$m[1]);
}
function user(PDO $db): array {
  $hash=currentTokenHash();
  if($hash===null) out(401,['error'=>'Autenticazione richiesta']);
  $colorSelect=tableColumnExists($db,'users','colore')?',u.colore':",'#2563eb' colore";
  $q=$db->prepare("SELECT u.id,u.nome,u.email,u.ruolo,u.icona$colorSelect FROM auth_tokens t JOIN users u ON u.id=t.user_id WHERE t.token_hash=? AND t.scade_il>NOW() AND u.attivo=1");
  $q->execute([$hash]); $u=$q->fetch(PDO::FETCH_ASSOC);
  if(!$u) out(401,['error'=>'Token non valido o scaduto']); return $u;
}
function jsonInput(string $key,int $max=5000): string { $b=body(); $v=trim((string)($b[$key]??'')); need($v!=='' && mb_strlen($v)<=$max,"Campo $key mancante o troppo lungo"); return $v; }
function coords(array $b): array {
  $normalize=static fn(mixed $v): mixed => is_string($v)?str_replace(',','.',trim($v)):$v;
  $lat=filter_var($normalize($b['lat']??null),FILTER_VALIDATE_FLOAT);
  $lng=filter_var($normalize($b['lng']??null),FILTER_VALIDATE_FLOAT);
  need($lat!==false&&$lng!==false&&$lat>=-90&&$lat<=90&&$lng>=-180&&$lng<=180,'Coordinate non valide');
  return [round((float)$lat,6),round((float)$lng,6)];
}
function pinManage(array $u): void { role($u,['admin','ufficio']); }
function canViewPin(PDO $db,array $u,int $pinId): bool {
  if($u['ruolo']!=='ospite')return true;
  $q=$db->prepare('SELECT 1 FROM guest_pin_access WHERE user_id=? AND pin_id=?');$q->execute([$u['id'],$pinId]);return (bool)$q->fetchColumn();
}
function requirePinAccess(PDO $db,array $u,int $pinId): void { if(!canViewPin($db,$u,$pinId))out(404,['error'=>'Pin non trovato']); }
function activeShift(PDO $db,int $uid): bool { $q=$db->prepare('SELECT id FROM shifts WHERE user_id=? AND fine IS NULL ORDER BY id DESC LIMIT 1');$q->execute([$uid]);return (bool)$q->fetchColumn(); }

function closeStaleShifts(PDO $db,array $config): int {
  // Chiusura automatica del servizio rimasto attivo senza aggiornamenti di
  // posizione per oltre 6 ore (impostabile in app_settings con la chiave
  // shift_auto_close_hours, 0 = disattivata). La fine turno viene registrata
  // all'ultimo aggiornamento ricevuto (o all'inizio se nessuna posizione),
  // la posizione corrente viene rimossa e l'utente sparisce dalla lista
  // "in servizio". Viene eseguita in modo opportunistico sulle richieste
  // /positions e /shift/*, senza bisogno di cron.
  try{
    $settings=readAppSettings($db);
    $hours=array_key_exists('shift_auto_close_hours',$settings)?(float)$settings['shift_auto_close_hours']:6.0;
    if($hours<=0)return 0;
    $seconds=(int)round($hours*3600);
    $q=$db->prepare('SELECT s.id,s.user_id,s.inizio,COALESCE(p.aggiornato_il,s.inizio) ultimo_aggiornamento FROM shifts s LEFT JOIN positions p ON p.user_id=s.user_id WHERE s.fine IS NULL AND COALESCE(p.aggiornato_il,s.inizio) < DATE_SUB(NOW(),INTERVAL ? SECOND)');
    $q->bindValue(1,$seconds,PDO::PARAM_INT);$q->execute();
    $stale=$q->fetchAll();
    if(!$stale)return 0;
    $closed=0;
    foreach($stale as $shift){
      $upd=$db->prepare('UPDATE shifts SET fine=? WHERE id=? AND fine IS NULL');
      $upd->execute([$shift['ultimo_aggiornamento'],$shift['id']]);
      if($upd->rowCount()===0)continue;
      $closed++;
      $still=$db->prepare('SELECT 1 FROM shifts WHERE user_id=? AND fine IS NULL LIMIT 1');
      $still->execute([$shift['user_id']]);
      if(!$still->fetchColumn()){
        $del=$db->prepare('DELETE FROM positions WHERE user_id=?');
        $del->execute([$shift['user_id']]);
      }
      audit($db,$config,(int)$shift['user_id'],'turno_chiuso_automaticamente','shift',(int)$shift['id'],['inizio'=>$shift['inizio'],'ultimo_aggiornamento'=>$shift['ultimo_aggiornamento'],'ore_senza_aggiornamenti'=>$hours]);
    }
    return $closed;
  }catch(Throwable $e){
    error_log('[ocp-shift] chiusura automatica: '.$e->getMessage());
    return 0;
  }
}
function captureTime(string $tmp,string $mime,string $manual,array $config): ?string {
  $timezoneName=(string)($config['app']['timezone']??'Europe/Rome');
  try{$timezone=new DateTimeZone($timezoneName);}catch(Throwable){$timezone=new DateTimeZone('Europe/Rome');}
  if($manual!==''){
    $dt=DateTimeImmutable::createFromFormat('!Y-m-d\\TH:i',$manual,$timezone);
    need($dt!==false,'Data e ora di scatto non valide');
    return $dt->format('Y-m-d H:i:s');
  }
  if($mime!=='image/jpeg'||!function_exists('exif_read_data'))return null;
  $exif=@exif_read_data($tmp,'EXIF',true,false);$raw=$exif['EXIF']['DateTimeOriginal']??$exif['DateTimeOriginal']??null;
  if(!is_string($raw)||!preg_match('/^\\d{4}:\\d{2}:\\d{2} \\d{2}:\\d{2}:\\d{2}$/',$raw))return null;
  $offset=$exif['EXIF']['OffsetTimeOriginal']??$exif['OffsetTime']??null;$sourceZone=$timezone;
  if(is_string($offset)&&preg_match('/^[+-](?:0\\d|1\\d|2[0-3]):[0-5]\\d$/',$offset))$sourceZone=new DateTimeZone($offset);
  $dt=DateTimeImmutable::createFromFormat('!Y:m:d H:i:s',$raw,$sourceZone);
  return $dt?$dt->setTimezone($timezone)->format('Y-m-d H:i:s'):null;
}
function httpRequest(string $url,string $method='GET',array $headers=[],?string $body=null,int $timeout=4): array {
  if(function_exists('curl_init')){
    $ch=curl_init($url);
    curl_setopt_array($ch,[
      CURLOPT_RETURNTRANSFER=>true,
      CURLOPT_CUSTOMREQUEST=>$method,
      CURLOPT_TIMEOUT=>$timeout,
      CURLOPT_CONNECTTIMEOUT=>3,
      CURLOPT_HTTPHEADER=>$headers,
      CURLOPT_FOLLOWLOCATION=>true,
      CURLOPT_MAXREDIRS=>2,
    ]);
    if($body!==null)curl_setopt($ch,CURLOPT_POSTFIELDS,$body);
    $resp=curl_exec($ch);
    $status=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE);
    $err=curl_error($ch);
    curl_close($ch);
    return ['ok'=>$resp!==false&&$status>=200&&$status<300,'status'=>$status,'body'=>$resp===false?'':(string)$resp,'error'=>$err];
  }
  $opts=['http'=>['method'=>$method,'timeout'=>$timeout,'ignore_errors'=>true,'header'=>implode("\r\n",$headers)]];
  if($body!==null)$opts['http']['content']=$body;
  $ctx=stream_context_create($opts);
  $resp=@file_get_contents($url,false,$ctx);
  $status=0;
  $respHeaders=function_exists('http_get_last_response_headers')?http_get_last_response_headers():($http_response_header??[]);
  if(isset($respHeaders[0])&&preg_match('/\s(\d{3})\s/',$respHeaders[0],$m))$status=(int)$m[1];
  return ['ok'=>$resp!==false&&$status>=200&&$status<300,'status'=>$status,'body'=>$resp===false?'':(string)$resp,'error'=>$resp===false?'Richiesta HTTP fallita':''];
}
function telegramAvailableEvents(): array {
  return [
    'login'=>'Accesso utente',
    'login_fallito'=>'Accesso fallito',
    'logout'=>'Disconnessione utente',
    'turno_iniziato'=>'Inizio servizio',
    'turno_terminato'=>'Fine servizio',
    'turno_chiuso_automaticamente'=>'Fine servizio automatica (senza aggiornamenti)',
    'pin_creato'=>'Aggiunta pin',
    'pin_modificato'=>'Modifica pin',
    'pin_spostato'=>'Spostamento pin',
    'pin_eliminato'=>'Eliminazione pin',
    'commento_creato'=>'Inserimento commento',
    'foto_caricata'=>'Caricamento foto',
    'utente_creato'=>'Creazione utente',
    'utente_modificato'=>'Modifica/disabilitazione utente',
    'utente_eliminato'=>'Eliminazione utente',
    'password_reimpostata'=>'Reset password',
    'permessi_pin_ospite_modificati'=>'Permessi pin ospite',
    'retention_eseguita'=>'Pulizia retention manuale',
    'retention_automatica'=>'Pulizia retention automatica',
    'retention_cron'=>'Pulizia retention cron',
    'mappa_configurata'=>'Impostazioni mappa configurate',
    'indagine_creata'=>'Nuova indagine aperta',
    'indagine_aperta'=>'Indagine resa corrente',
    'indagine_rinominata'=>'Indagine rinominata',
    'indagine_eliminata'=>'Indagine eliminata',
    'report_esportato'=>'Report esportato',
    'backup_scaricato'=>'Backup scaricato',
  ];
}
function telegramSettings(PDO $db): array {
  $saved=readAppSettings($db);
  $defaultEvents=['login','turno_iniziato','pin_creato','pin_modificato','pin_spostato','pin_eliminato','commento_creato'];
  $events=$defaultEvents;
  if(array_key_exists('telegram_events',$saved)){
    $decoded=json_decode((string)$saved['telegram_events'],true);
    if(is_array($decoded)){
      $valid=array_keys(telegramAvailableEvents());
      $events=array_values(array_intersect($decoded,$valid));
    }
  }
  return [
    'schema_ready'=>appSettingsExists($db),
    'enabled'=>($saved['telegram_enabled']??'0')==='1',
    'bot_token'=>trim((string)($saved['telegram_bot_token']??'')),
    'chat_id'=>trim((string)($saved['telegram_chat_id']??'')),
    'events'=>$events,
  ];
}
function telegramPublicSettings(PDO $db): array {
  $s=telegramSettings($db);
  $tok=$s['bot_token'];
  $preview='';
  if($tok!==''){
    $preview=strlen($tok)>10?substr($tok,0,6).'…'.substr($tok,-4):'***';
  }
  return [
    'schema_ready'=>$s['schema_ready'],
    'enabled'=>$s['enabled'],
    'has_token'=>$tok!=='',
    'token_preview'=>$preview,
    'chat_id'=>$s['chat_id'],
    'events'=>$s['events'],
    'available_events'=>telegramAvailableEvents(),
  ];
}
function sendTelegramMessage(string $token,string $chatId,string $html): array {
  $payload=json_encode(['chat_id'=>$chatId,'text'=>$html,'parse_mode'=>'HTML','disable_web_page_preview'=>true],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
  $res=httpRequest("https://api.telegram.org/bot{$token}/sendMessage",'POST',['Content-Type: application/json'],$payload,3);
  $decoded=json_decode($res['body'],true);
  if(!$res['ok']||empty($decoded['ok'])){
    $desc=is_array($decoded)?(string)($decoded['description']??'Errore Telegram'):($res['error']?:'Errore HTTP '.$res['status']);
    return ['ok'=>false,'error'=>$desc];
  }
  return ['ok'=>true];
}
function sendTelegramAudit(PDO $db,array $config,?int $uid,string $action,?string $type,?int $id,array $details): void {
  try{
    if($action==='telegram_configurato'||!appSettingsExists($db))return;
    $tg=telegramSettings($db);
    if(!$tg['enabled']||$tg['bot_token']===''||$tg['chat_id']===''||!in_array($action,$tg['events'],true))return;
    $labels=telegramAvailableEvents();
    $label=$labels[$action]??$action;
    $escHtml=static fn(string $v): string => htmlspecialchars($v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
    $actor='Sistema / Anonimo';
    if($uid!==null){
      $q=$db->prepare('SELECT nome FROM users WHERE id=?');$q->execute([$uid]);
      $n=$q->fetchColumn();
      if($n!==false)$actor=(string)$n;
    }
    $target='';
    if($type==='pin'&&$id!==null){
      $q=$db->prepare('SELECT titolo FROM pins WHERE id=?');$q->execute([$id]);
      $t=$q->fetchColumn();
      $target=$t!==false?("Pin #{$id}: ".$t):"Pin #{$id}";
    }elseif($type==='investigation'&&$id!==null){
      $target='Indagine #'.$id.(isset($details['nome'])?': '.$details['nome']:'');
    }elseif($type!==null){
      $target=$id!==null?"{$type} #{$id}":$type;
    }
    $tzName=(string)($config['app']['timezone']??'Europe/Rome');
    try{$dt=new DateTimeImmutable('now',new DateTimeZone($tzName));}catch(Throwable){$dt=new DateTimeImmutable('now');}
    $lines=['<b>[OCP] '.$escHtml($label).'</b>','<b>Utente:</b> '.$escHtml($actor)];
    if($target!=='')$lines[]='<b>Oggetto:</b> '.$escHtml($target);
    if($details)$lines[]='<b>Dettagli:</b> <code>'.$escHtml((string)json_encode($details,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)).'</code>';
    $lines[]='<b>Data:</b> '.$escHtml($dt->format('d/m/Y H:i:s'));
    sendTelegramMessage($tg['bot_token'],$tg['chat_id'],implode("\n",$lines));
  }catch(Throwable $e){
    error_log('[ocp-telegram] '.$e->getMessage());
  }
}
function audit(PDO $db,array $config,?int $uid,string $action,?string $type=null,?int $id=null,array $details=[]): void {
  $key=(string)($config['app']['audit_hash_key']??'');
  $ip=$_SERVER['REMOTE_ADDR']??'';
  $ipHash=$key!==''&&$ip!==''?hash_hmac('sha256',$ip,$key):null;
  try{
    $q=$db->prepare('INSERT INTO audit_logs(user_id,azione,tipo_oggetto,oggetto_id,dettagli,ip_hash) VALUES(?,?,?,?,?,?)');
    $q->execute([$uid,$action,$type,$id,$details?json_encode($details,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES):null,$ipHash]);
  }catch(Throwable $e){
    // Non far fallire l'operazione principale (es. salvataggio pin) se lo
    // schema audit non e' allineato: l'errore resta nei log del server.
    error_log('[ocp-audit] '.$action.': '.$e->getMessage());
  }
  sendTelegramAudit($db,$config,$uid,$action,$type,$id,$details);
}
function appSettingsExists(PDO $db): bool {
  if(array_key_exists('ocp_app_settings_exists',$GLOBALS))return (bool)$GLOBALS['ocp_app_settings_exists'];
  try{$cached=(bool)$db->query("SHOW TABLES LIKE 'app_settings'")->fetchColumn();}
  catch(Throwable){$cached=false;}
  return $GLOBALS['ocp_app_settings_exists']=$cached;
}
function readAppSettings(PDO $db): array {
  if(!appSettingsExists($db))return [];
  $rows=$db->query('SELECT chiave,valore FROM app_settings')->fetchAll();
  $out=[];
  foreach($rows as $r)$out[(string)$r['chiave']]=$r['valore'];
  return $out;
}
function saveAppSetting(PDO $db,string $key,?string $value): void {
  $q=$db->prepare('INSERT INTO app_settings(chiave,valore) VALUES(?,?) ON DUPLICATE KEY UPDATE valore=VALUES(valore)');
  $q->execute([$key,$value]);
}

function tableColumnExists(PDO $db,string $table,string $column): bool {
  $cache=$GLOBALS['ocp_column_exists']??[];
  $key=$table.'.'.$column;
  if(array_key_exists($key,$cache))return $cache[$key];
  try{
    $q=$db->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=?');
    $q->execute([$table,$column]);
    $cache[$key]=(int)$q->fetchColumn()>0;
  }catch(Throwable){$cache[$key]=false;}
  $GLOBALS['ocp_column_exists']=$cache;
  return $cache[$key];
}

function requiredPinColumnValues(PDO $db,array $knownColumns,array $body): array {
  return requiredColumnValues($db,'pins',$knownColumns,$body);
}
function tableExists(PDO $db,string $table): bool {
  $cache=$GLOBALS['ocp_table_exists']??[];
  if(array_key_exists($table,$cache))return $cache[$table];
  try{
    $q=$db->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');
    $q->execute([$table]);
    $cache[$table]=(int)$q->fetchColumn()>0;
  }catch(Throwable){$cache[$table]=false;}
  $GLOBALS['ocp_table_exists']=$cache;
  return $cache[$table];
}
function markTableExists(string $table,bool $exists=true): void {
  $cache=$GLOBALS['ocp_table_exists']??[];$cache[$table]=$exists;$GLOBALS['ocp_table_exists']=$cache;
}
function markColumnExists(string $table,string $column,bool $exists=true): void {
  $cache=$GLOBALS['ocp_column_exists']??[];$cache[$table.'.'.$column]=$exists;$GLOBALS['ocp_column_exists']=$cache;
}
function tableColumns(PDO $db,string $table): array {
  try{
    $q=$db->prepare('SELECT COLUMN_NAME,DATA_TYPE,COLUMN_TYPE,IS_NULLABLE,COLUMN_DEFAULT,EXTRA,COLUMN_KEY FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? ORDER BY ORDINAL_POSITION');
    $q->execute([$table]);return $q->fetchAll();
  }catch(Throwable){return [];}
}
function requiredColumnValues(PDO $db,string $table,array $knownColumns,array $body): array {
  // Compatibilita' con schemi di produzione piu' avanti del codice (es.
  // pins.investigation_id NOT NULL senza default, o colonne obbligatorie
  // aggiuntive in investigations): per ogni colonna obbligatoria non gestita
  // si fornisce un valore valido, preferendo la prima riga della tabella
  // referenziata dalla FK.
  if(!preg_match('/^[A-Za-z0-9_]+$/',$table))return [[],[]];
  $columns=tableColumns($db,$table);
  if(!$columns)return [[],[]];
  $fk=[];
  try{
    $q=$db->prepare("SELECT COLUMN_NAME,REFERENCED_TABLE_NAME,REFERENCED_COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND REFERENCED_TABLE_NAME IS NOT NULL");
    $q->execute([$table]);
    foreach($q->fetchAll() as $r)$fk[$r['COLUMN_NAME']]=$r;
  }catch(Throwable){}
  $names=[];$values=[];
  foreach($columns as $c){
    $name=(string)$c['COLUMN_NAME'];
    if(in_array($name,$knownColumns,true))continue;
    if($c['IS_NULLABLE']==='YES'||$c['COLUMN_DEFAULT']!==null||str_contains((string)$c['EXTRA'],'auto_increment'))continue;
    if(array_key_exists($name,$body)&&$body[$name]!==null&&$body[$name]!==''){
      $names[]=$name;$values[]=$body[$name];continue;
    }
    $value=null;
    if(isset($fk[$name])){
      $refTable=(string)$fk[$name]['REFERENCED_TABLE_NAME'];
      $refColumn=(string)$fk[$name]['REFERENCED_COLUMN_NAME'];
      if(preg_match('/^[A-Za-z0-9_]+$/',$refTable)&&preg_match('/^[A-Za-z0-9_]+$/',$refColumn)){
        try{
          $value=$db->query("SELECT `$refColumn` FROM `$refTable` ORDER BY `$refColumn` LIMIT 1")->fetchColumn();
          if($value===false)$value=null;
        }catch(Throwable){$value=null;}
      }
    }
    if($value===null){
      $type=strtolower((string)$c['DATA_TYPE']);
      if(in_array($type,['tinyint','smallint','mediumint','int','bigint','decimal','float','double'],true))$value=1;
      elseif($type==='enum'&&preg_match("/^enum\\('([^']*)'/",(string)$c['COLUMN_TYPE'],$m))$value=$m[1];
      elseif(in_array($type,['date','datetime','timestamp'],true))$value=date($type==='date'?'Y-m-d':'Y-m-d H:i:s');
      else $value='';
    }
    $names[]=$name;$values[]=$value;
  }
  return [$names,$values];
}
function investigationNameColumn(PDO $db): ?string {
  if(!tableExists($db,'investigations'))return null;
  $names=array_map(static fn($c)=>(string)$c['COLUMN_NAME'],tableColumns($db,'investigations'));
  foreach(['nome','titolo','name','descrizione'] as $candidate){
    if(in_array($candidate,$names,true))return $candidate;
  }
  return null;
}
function insertInvestigation(PDO $db,string $name): int {
  $nameColumn=investigationNameColumn($db)??'nome';
  $columns=[$nameColumn];$values=[$name];
  if(tableColumnExists($db,'investigations','creato_il')){$columns[]='creato_il';$values[]=date('Y-m-d H:i:s');}
  [$extraColumns,$extraValues]=requiredColumnValues($db,'investigations',$columns,[]);
  $columns=array_merge($columns,$extraColumns);$values=array_merge($values,$extraValues);
  $q=$db->prepare('INSERT INTO investigations('.implode(',',$columns).') VALUES('.implode(',',array_fill(0,count($columns),'?')).')');
  $q->execute($values);
  return (int)$db->lastInsertId();
}
function ensureInvestigationsSchema(PDO $db): void {
  // Rende lo schema compatibile in modo dinamico: in produzione la tabella
  // investigations e pins.investigation_id esistono gia' (indagine Wingless)
  // ma con schema non noto al codice; nelle installazioni vecchie mancano.
  if(!appSettingsExists($db)){
    $db->exec("CREATE TABLE IF NOT EXISTS app_settings (chiave VARCHAR(64) PRIMARY KEY, valore TEXT NULL, aggiornato_il DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $GLOBALS['ocp_app_settings_exists']=true;
  }
  $createdTable=false;$addedColumn=false;
  if(!tableExists($db,'investigations')){
    $db->exec("CREATE TABLE investigations (id INT AUTO_INCREMENT PRIMARY KEY, nome VARCHAR(120) NOT NULL, creato_il DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    markTableExists('investigations');markColumnExists('investigations','nome');markColumnExists('investigations','creato_il');
    $createdTable=true;
  }
  if(investigationNameColumn($db)===null){
    $db->exec("ALTER TABLE investigations ADD COLUMN nome VARCHAR(120) NOT NULL DEFAULT ''");
    markColumnExists('investigations','nome');
  }
  if(!tableColumnExists($db,'pins','investigation_id')){
    $idType='INT';
    foreach(tableColumns($db,'investigations') as $c){
      if($c['COLUMN_NAME']==='id'&&preg_match('/^[a-z]+(?:\(\d+\))?(?: unsigned)?$/i',(string)$c['COLUMN_TYPE']))$idType=(string)$c['COLUMN_TYPE'];
    }
    $db->exec("ALTER TABLE pins ADD COLUMN investigation_id $idType NULL, ADD INDEX idx_pins_investigation (investigation_id)");
    markColumnExists('pins','investigation_id');
    $addedColumn=true;
    try{$db->exec('ALTER TABLE pins ADD CONSTRAINT fk_pins_investigation FOREIGN KEY (investigation_id) REFERENCES investigations(id) ON DELETE CASCADE');}catch(Throwable $e){error_log('[ocp-investigations] FK non aggiunta: '.$e->getMessage());}
  }
  $settings=readAppSettings($db);
  $count=(int)$db->query('SELECT COUNT(*) FROM investigations')->fetchColumn();
  if($count===0&&empty($settings['investigations_initialized'])&&($createdTable||$addedColumn||appSettingsExists($db))){
    // Prima attivazione della funzione: l'indagine in corso e' Wingless.
    // Il flag evita di ricrearla dopo la cancellazione di tutte le indagini.
    insertInvestigation($db,'Wingless');
    $count=1;
  }
  if($count>0&&empty($settings['investigations_initialized']))saveAppSetting($db,'investigations_initialized','1');
  if($count>0&&$db->query('SELECT 1 FROM pins WHERE investigation_id IS NULL LIMIT 1')->fetchColumn()){
    // Pin legacy senza indagine: assegnati alla prima indagine esistente.
    $db->exec('UPDATE pins SET investigation_id=(SELECT MIN(id) FROM investigations) WHERE investigation_id IS NULL');
  }
}
function investigationRow(PDO $db,int $id): ?array {
  $nameColumn=investigationNameColumn($db)??'nome';
  $q=$db->prepare("SELECT id,`$nameColumn` nome FROM investigations WHERE id=?");
  $q->execute([$id]);$row=$q->fetch();
  return $row?['id'=>(int)$row['id'],'nome'=>(string)$row['nome']]:null;
}
function listInvestigations(PDO $db): array {
  $nameColumn=investigationNameColumn($db)??'nome';
  $pinCount=tableColumnExists($db,'pins','investigation_id')
    ?'(SELECT COUNT(*) FROM pins p WHERE p.investigation_id=i.id)'
    :'0';
  $rows=$db->query("SELECT i.id,i.`$nameColumn` nome,$pinCount pin_count FROM investigations i ORDER BY i.id")->fetchAll();
  return array_map(static fn($r)=>['id'=>(int)$r['id'],'nome'=>(string)$r['nome'],'pin_count'=>(int)$r['pin_count']],$rows);
}
function currentInvestigation(PDO $db): ?array {
  ensureInvestigationsSchema($db);
  $settings=readAppSettings($db);
  $savedId=isset($settings['current_investigation_id'])?(int)$settings['current_investigation_id']:0;
  $current=$savedId>0?investigationRow($db,$savedId):null;
  if($current===null){
    // Prima attivazione: l'indagine in corso dichiarata e' Wingless, anche
    // se in tabella esistono indagini precedenti con id piu' basso.
    $nameColumn=investigationNameColumn($db)??'nome';
    $q=$db->prepare("SELECT MIN(id) FROM investigations WHERE `$nameColumn`=?");$q->execute(['Wingless']);
    $firstId=$q->fetchColumn();
    if($firstId===false||$firstId===null)$firstId=$db->query('SELECT MIN(id) FROM investigations')->fetchColumn();
    if($firstId!==false&&$firstId!==null)$current=investigationRow($db,(int)$firstId);
    $newValue=$current!==null?(string)$current['id']:null;
    if(appSettingsExists($db)&&($settings['current_investigation_id']??null)!==$newValue)saveAppSetting($db,'current_investigation_id',$newValue);
  }
  return $current;
}
function setCurrentInvestigation(PDO $db,?int $id): void {
  ensureInvestigationsSchema($db);
  saveAppSetting($db,'current_investigation_id',$id!==null?(string)$id:null);
}
function deletePinDependents(PDO $db,array $pinIds): array {
  // Rimuove commenti, foto, spostamenti, permessi ospiti ed eventuali tabelle
  // aggiuntive con FK verso pins. Restituisce i nomi file delle foto.
  $pinIds=array_values(array_unique(array_map('intval',$pinIds)));
  if(!$pinIds)return [];
  $photoFiles=[];
  if(tableColumnExists($db,'pin_photos','file')){
    foreach(array_chunk($pinIds,500) as $chunk){
      $in=implode(',',array_fill(0,count($chunk),'?'));
      $q=$db->prepare("SELECT file FROM pin_photos WHERE pin_id IN ($in)");$q->execute($chunk);
      $photoFiles=array_merge($photoFiles,$q->fetchAll(PDO::FETCH_COLUMN));
    }
  }
  $deps=[];
  try{
    $q=$db->query("SELECT TABLE_NAME,COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND REFERENCED_TABLE_NAME='pins' AND REFERENCED_COLUMN_NAME='id'");
    $deps=$q->fetchAll();
  }catch(Throwable){}
  $seen=[];
  $deleteFrom=function(string $table,string $column) use($db,$pinIds): void {
    foreach(array_chunk($pinIds,500) as $chunk){
      $in=implode(',',array_fill(0,count($chunk),'?'));
      $del=$db->prepare("DELETE FROM `$table` WHERE `$column` IN ($in)");$del->execute($chunk);
    }
  };
  foreach($deps as $dep){
    $table=(string)$dep['TABLE_NAME'];$column=(string)$dep['COLUMN_NAME'];
    if($table==='pins'||isset($seen[$table.'.'.$column]))continue;
    if(!preg_match('/^[A-Za-z0-9_]+$/',$table)||!preg_match('/^[A-Za-z0-9_]+$/',$column))continue;
    $seen[$table.'.'.$column]=true;
    $deleteFrom($table,$column);
  }
  foreach(['pin_moves','pin_comments','pin_photos','guest_pin_access'] as $table){
    if(isset($seen[$table.'.pin_id'])||!tableExists($db,$table))continue;
    $deleteFrom($table,'pin_id');
  }
  return $photoFiles;
}
function unlinkPhotoFiles(array $config,array $photoFiles): void {
  $dir=rtrim((string)($config['photo_storage']??''),'/');
  if($dir==='')return;
  foreach($photoFiles as $file){$full=$dir.'/'.basename((string)$file);if(is_file($full))@unlink($full);}
}
function auditQuery(PDO $db,int $limit,int $offset,string $search,string $actionFilter,int $userFilter): array {
  $where=[];$params=[];
  if($actionFilter!==''){$where[]='a.azione=?';$params[]=$actionFilter;}
  if($userFilter>0){$where[]='a.user_id=?';$params[]=$userFilter;}
  if($search!==''){
    $like='%'.str_replace(['\\','%','_'],['\\\\','\\%','\\_'],$search).'%';
    $where[]='(a.azione LIKE ? OR COALESCE(u.nome,\'\') LIKE ? OR COALESCE(a.tipo_oggetto,\'\') LIKE ? OR COALESCE(CAST(a.dettagli AS CHAR),\'\') LIKE ? OR CAST(a.oggetto_id AS CHAR) LIKE ?)';
    array_push($params,$like,$like,$like,$like,$like);
  }
  $from='FROM audit_logs a LEFT JOIN users u ON u.id=a.user_id';
  $whereSql=$where?' WHERE '.implode(' AND ',$where):'';
  $q=$db->prepare("SELECT COUNT(*) $from$whereSql");$q->execute($params);
  $total=(int)$q->fetchColumn();
  $q=$db->prepare("SELECT a.id,a.user_id,u.nome utente,a.azione,a.tipo_oggetto,a.oggetto_id,a.dettagli,a.ip_hash,a.data $from$whereSql ORDER BY a.id DESC LIMIT ? OFFSET ?");
  foreach($params as $idx=>$val)$q->bindValue($idx+1,$val,is_int($val)?PDO::PARAM_INT:PDO::PARAM_STR);
  $q->bindValue(count($params)+1,$limit,PDO::PARAM_INT);
  $q->bindValue(count($params)+2,$offset,PDO::PARAM_INT);
  $q->execute();
  $actions=$db->query('SELECT DISTINCT azione FROM audit_logs ORDER BY azione')->fetchAll(PDO::FETCH_COLUMN);
  return ['items'=>$q->fetchAll(),'actions'=>$actions,'total'=>$total,'has_more'=>($offset+$limit)<$total];
}
function reportData(PDO $db,?array $current): array {
  $hasInvestigation=tableColumnExists($db,'pins','investigation_id');
  $sql='SELECT p.*,COALESCE(u.nome,\'Utente eliminato\') creatore FROM pins p LEFT JOIN users u ON u.id=p.creato_da';
  $params=[];
  if($hasInvestigation&&$current!==null){$sql.=' WHERE p.investigation_id=?';$params[]=$current['id'];}
  $sql.=' ORDER BY p.id';
  $q=$db->prepare($sql);$q->execute($params);$pins=$q->fetchAll();
  $pinIds=array_map(static fn($p)=>(int)$p['id'],$pins);
  $comments=[];$photos=[];
  if($pinIds){
    foreach(array_chunk($pinIds,500) as $chunk){
      $in=implode(',',array_fill(0,count($chunk),'?'));
      $q=$db->prepare("SELECT c.id,c.pin_id,c.testo,c.data,COALESCE(u.nome,'Utente eliminato') autore FROM pin_comments c LEFT JOIN users u ON u.id=c.user_id WHERE c.pin_id IN ($in) ORDER BY c.pin_id,c.data,c.id");
      $q->execute($chunk);
      foreach($q->fetchAll() as $row)$comments[(int)$row['pin_id']][]=$row;
      $fileSelect=tableColumnExists($db,'pin_photos','file')?'ph.file':"'' file";
      $q=$db->prepare("SELECT ph.id,ph.pin_id,$fileSelect,ph.didascalia,ph.data,ph.scattata_il,COALESCE(u.nome,'Utente eliminato') caricata_da_nome FROM pin_photos ph LEFT JOIN users u ON u.id=ph.caricata_da WHERE ph.pin_id IN ($in) ORDER BY ph.pin_id,ph.data,ph.id");
      $q->execute($chunk);
      foreach($q->fetchAll() as $row)$photos[(int)$row['pin_id']][]=$row;
    }
  }
  return [$pins,$comments,$photos];
}
function csvField(mixed $value): string {
  $s=$value===null?'':(string)$value;
  // Neutralizza le formule Excel nelle celle testuali.
  if($s!==''&&preg_match('/^[=+\-@\t\r]/',$s)&&!is_numeric($s))$s="'".$s;
  if(preg_match('/[;"\r\n]/',$s))$s='"'.str_replace('"','""',$s).'"';
  return $s;
}
function buildReportCsv(array $current,array $pins,array $comments,array $photos): string {
  $header=['tipo','pin_id','titolo','descrizione','stato','lat','lng','icona','colore','creatore','creato_il','modificato_il','commento_id','commento_autore','commento_data','commento_testo','foto_id','foto_didascalia','foto_data','foto_scattata_il','foto_file','foto_caricata_da'];
  $lines=[implode(';',array_map('csvField',$header))];
  $row=static function(array $values) use($header): string {
    $cells=[];
    foreach($header as $key)$cells[]=csvField($values[$key]??'');
    return implode(';',$cells);
  };
  $lines[]=$row(['tipo'=>'report','titolo'=>$current['nome'],'creato_il'=>date('Y-m-d H:i:s'),'descrizione'=>'Pin: '.count($pins)]);
  foreach($pins as $p){
    $lines[]=$row([
      'tipo'=>'pin','pin_id'=>$p['id'],'titolo'=>$p['titolo'],'descrizione'=>$p['descrizione']??'','stato'=>$p['stato']??'',
      'lat'=>$p['lat'],'lng'=>$p['lng'],'icona'=>$p['icona']??'','colore'=>$p['colore']??'','creatore'=>$p['creatore']??'',
      'creato_il'=>$p['creato_il']??'','modificato_il'=>$p['modificato_il']??'',
    ]);
    foreach($comments[(int)$p['id']]??[] as $c){
      $lines[]=$row(['tipo'=>'commento','pin_id'=>$p['id'],'titolo'=>$p['titolo'],'commento_id'=>$c['id'],'commento_autore'=>$c['autore'],'commento_data'=>$c['data'],'commento_testo'=>$c['testo']]);
    }
    foreach($photos[(int)$p['id']]??[] as $ph){
      $lines[]=$row(['tipo'=>'foto','pin_id'=>$p['id'],'titolo'=>$p['titolo'],'foto_id'=>$ph['id'],'foto_didascalia'=>$ph['didascalia']??'','foto_data'=>$ph['data'],'foto_scattata_il'=>$ph['scattata_il']??'','foto_file'=>basename((string)($ph['file']??'')),'foto_caricata_da'=>$ph['caricata_da_nome']??'']);
    }
  }
  return "\xEF\xBB\xBF".implode("\r\n",$lines)."\r\n";
}
function pdfText(string $s): string {
  $converted=function_exists('iconv')?@iconv('UTF-8','Windows-1252//TRANSLIT//IGNORE',$s):false;
  if($converted===false)$converted=mb_convert_encoding($s,'Windows-1252','UTF-8');
  $out='';
  foreach(str_split($converted) as $ch){
    $code=ord($ch);
    if($ch==='\\'||$ch==='('||$ch===')')$out.='\\'.$ch;
    elseif($code<32||$code===127)$out.=sprintf('\\%03o',$code);
    else $out.=$ch;
  }
  return $out;
}
function pdfPhotoImage(string $path): ?array {
  // Restituisce [jpegBytes, larghezzaPx, altezzaPx] ridimensionando a max
  // 900 px di lato lungo (qualita' 82) per non appesantire il report.
  if(!is_file($path))return null;
  $info=@getimagesize($path);
  if($info===false)return null;
  $mime=$info['mime']??'';
  if(function_exists('imagecreatefromstring')){
    $raw=@file_get_contents($path);
    $im=$raw!==false?@imagecreatefromstring($raw):false;
    if($im!==false){
      if($mime==='image/jpeg'&&function_exists('exif_read_data')){
        $exif=@exif_read_data($path);
        $orientation=(int)($exif['Orientation']??1);
        if($orientation===3)$im=imagerotate($im,180,0);
        elseif($orientation===6)$im=imagerotate($im,-90,0);
        elseif($orientation===8)$im=imagerotate($im,90,0);
      }
      $w=imagesx($im);$h=imagesy($im);
      $scale=min(1.0,900/max($w,$h));
      if($scale<1.0){
        $nw=max(1,(int)round($w*$scale));$nh=max(1,(int)round($h*$scale));
        $resized=imagecreatetruecolor($nw,$nh);
        imagefill($resized,0,0,imagecolorallocate($resized,255,255,255));
        imagecopyresampled($resized,$im,0,0,0,0,$nw,$nh,$w,$h);
        imagedestroy($im);$im=$resized;$w=$nw;$h=$nh;
      }
      ob_start();imagejpeg($im,null,82);$bytes=(string)ob_get_clean();
      imagedestroy($im);
      if($bytes!=='')return [$bytes,$w,$h];
    }
  }
  if($mime==='image/jpeg'){
    $bytes=@file_get_contents($path);
    if($bytes!==false&&$bytes!=='')return [$bytes,(int)$info[0],(int)$info[1]];
  }
  return null;
}
function buildReportPdf(array $current,array $pins,array $comments,array $photos,string $photoStorage=''): string {
  // PDF minimale scritto a mano (nessuna libreria): A4 verticale, Helvetica,
  // testo WinAnsi, piu' pagine. Fotografie incorporate ridimensionate in
  // riquadri circa 9,4x14,2 cm (proporzione 10x15), due per riga, con
  // didascalia sotto ciascuna. Niente percorsi.
  $margin=24.0;$usable=595.0-2*$margin;
  $photoGap=12.0;
  $boxW=($usable-$photoGap)/2;$boxH=$boxW*1.5; // circa 9,4 x 14,2 cm
  $captionH=30.0;$rowH=$boxH+$captionH+10.0;
  $blocks=[]; // ['text',testo,dimensione,grassetto,spazioPrima] | ['photos',[foto,foto]]
  $add=function(string $text,int $size=10,bool $bold=false,int $spaceBefore=0) use(&$blocks,$usable): void {
    $maxChars=max(20,(int)floor($usable/($size*0.52)));
    foreach(preg_split('/\r\n|\r|\n/',$text) as $paragraph){
      $paragraph=trim($paragraph);
      if($paragraph===''){$blocks[]=['text','',$size,$bold,$spaceBefore];$spaceBefore=0;continue;}
      $currentLine='';
      foreach(preg_split('/\s+/u',$paragraph) as $word){
        while(mb_strlen($word)>$maxChars){
          if($currentLine!==''){$blocks[]=['text',$currentLine,$size,$bold,$spaceBefore];$spaceBefore=0;$currentLine='';}
          $blocks[]=['text',mb_substr($word,0,$maxChars),$size,$bold,$spaceBefore];$spaceBefore=0;
          $word=mb_substr($word,$maxChars);
        }
        $candidate=$currentLine===''?$word:$currentLine.' '.$word;
        if(mb_strlen($candidate)>$maxChars&&$currentLine!==''){
          $blocks[]=['text',$currentLine,$size,$bold,$spaceBefore];$spaceBefore=0;$currentLine=$word;
        }else $currentLine=$candidate;
      }
      if($currentLine!=='')$blocks[]=['text',$currentLine,$size,$bold,$spaceBefore];
    }
  };
  $fmtDate=static function(mixed $v): string {
    if(!$v)return '-';
    $ts=strtotime((string)$v);
    return $ts?date('d/m/Y H:i',$ts):(string)$v;
  };
  $add('Report indagine: '.$current['nome'],16,true);
  $add('Generato il '.date('d/m/Y H:i').' - Pin: '.count($pins),10,false,4);
  if(!$pins)$add('Nessun pin in questa indagine.',10,false,10);
  foreach($pins as $p){
    $add('#'.$p['id'].' '.(string)$p['titolo'],13,true,14);
    $add('Stato: '.($p['stato']??'-').' - Coordinate: '.$p['lat'].', '.$p['lng'].' - Icona: '.($p['icona']??'-').' - Colore: '.($p['colore']??'-'));
    $add('Creatore: '.($p['creatore']??'-').' - Creato: '.$fmtDate($p['creato_il']??null).' - Modificato: '.$fmtDate($p['modificato_il']??null));
    if(trim((string)($p['descrizione']??''))!=='')$add('Descrizione: '.(string)$p['descrizione']);
    $pinComments=$comments[(int)$p['id']]??[];
    $add('Commenti ('.count($pinComments).'):',11,true,6);
    if(!$pinComments)$add('  Nessun commento.');
    foreach($pinComments as $c)$add('  - '.$fmtDate($c['data']).' '.$c['autore'].': '.$c['testo']);
    $pinPhotos=$photos[(int)$p['id']]??[];
    $add('Foto ('.count($pinPhotos).'):',11,true,6);
    if(!$pinPhotos)$add('  Nessuna foto.');
    foreach(array_chunk($pinPhotos,2) as $pairIndex=>$pair)$blocks[]=['photos',$pair,$pairIndex===0?12.0:0.0];
  }
  // Impaginazione: ogni pagina e' una lista di elementi con y gia' calcolata.
  $pages=[];$page=[];$y=812.0;
  foreach($blocks as $block){
    if($block[0]==='text'){
      [, $text,$size,$bold,$spaceBefore]=$block;
      $height=$size+4+$spaceBefore;
      if($y-$height<36&&$page){$pages[]=$page;$page=[];$y=812.0;}
      $y-=$height;
      $page[]=['text',$text,$size,$bold,$y];
    }else{
      $spaceBefore=(float)($block[2]??0.0);
      if($y-$rowH-$spaceBefore<36&&$page){$pages[]=$page;$page=[];$y=812.0;$spaceBefore=0.0;}
      $y-=$rowH+$spaceBefore;
      $page[]=['photos',$block[1],$y+$captionH+10.0]; // y del bordo inferiore riquadro
    }
  }
  if($page||!$pages)$pages[]=$page;
  // Prepara le immagini una sola volta.
  $images=[];$imageIndexByPhotoId=[];
  foreach($pages as $pageItems){
    foreach($pageItems as $item){
      if($item[0]!=='photos')continue;
      foreach($item[1] as $ph){
        $photoId=(int)$ph['id'];
        if(isset($imageIndexByPhotoId[$photoId]))continue;
        $file=basename((string)($ph['file']??''));
        $img=$file!==''&&$photoStorage!==''?pdfPhotoImage(rtrim($photoStorage,'/').'/'.$file):null;
        $imageIndexByPhotoId[$photoId]=$img!==null?count($images):-1;
        if($img!==null)$images[]=$img;
      }
    }
  }
  $objects=[];$pageObjectIds=[];$pageContents=[];
  $nextId=5; // 1 catalogo, 2 pagine, 3 Helvetica, 4 Helvetica-Bold
  $imageObjectIds=[];
  foreach($images as $idx=>$img){$imageObjectIds[$idx]=$nextId;$nextId++;}
  foreach($pages as $pageItems){
    $stream='';$usedImages=[];
    foreach($pageItems as $item){
      if($item[0]==='text'){
        [, $text,$size,$bold,$lineY]=$item;
        if($text==='')continue;
        $font=$bold?'/F2':'/F1';
        $stream.='BT '.$font.' '.$size.' Tf '.number_format($margin,2,'.','').' '.number_format($lineY,2,'.','').' Td ('.pdfText($text).") Tj ET\n";
      }else{
        $pair=$item[1];$boxBottom=$item[2];
        foreach($pair as $col=>$ph){
          $x=$margin+$col*($boxW+$photoGap);
          // Cornice del riquadro foto.
          $stream.='0.8 g '.number_format($x,2,'.','').' '.number_format($boxBottom,2,'.','').' '.number_format($boxW,2,'.','').' '.number_format($boxH,2,'.','')." re f 0 g\n";
          $idx=$imageIndexByPhotoId[(int)$ph['id']]??-1;
          if($idx>=0){
            [, $iw,$ih]=$images[$idx];
            $scale=min($boxW/$iw,$boxH/$ih);
            $dw=$iw*$scale;$dh=$ih*$scale;
            $dx=$x+($boxW-$dw)/2;$dy=$boxBottom+($boxH-$dh)/2;
            $name='/Im'.$idx;$usedImages[$name]=$imageObjectIds[$idx];
            $stream.='q '.number_format($dw,2,'.','').' 0 0 '.number_format($dh,2,'.','').' '.number_format($dx,2,'.','').' '.number_format($dy,2,'.','').' cm '.$name." Do Q\n";
          }else{
            $stream.='BT /F1 9 Tf '.number_format($x+8,2,'.','').' '.number_format($boxBottom+$boxH/2,2,'.','').' Td ('.pdfText('Foto non disponibile').") Tj ET\n";
          }
          $caption=trim((string)($ph['didascalia']??''));
          $captionText='#'.$ph['id'].($caption!==''?' '.$caption:'').' - '.$fmtDate($ph['scattata_il']??$ph['data']??null).' - '.($ph['caricata_da_nome']??'-');
          $maxChars=(int)floor($boxW/(8*0.52));
          if(mb_strlen($captionText)>$maxChars)$captionText=mb_substr($captionText,0,$maxChars-1).'…';
          $stream.='BT /F1 8 Tf '.number_format($x,2,'.','').' '.number_format($boxBottom-12,2,'.','').' Td ('.pdfText($captionText).") Tj ET\n";
          $stream.='BT /F1 8 Tf '.number_format($x,2,'.','').' '.number_format($boxBottom-23,2,'.','').' Td ('.pdfText(basename((string)($ph['file']??''))).") Tj ET\n";
        }
      }
    }
    $pageContents[]=[$stream,$usedImages];
    $pageObjectIds[]=$nextId;$nextId+=2;
  }
  $kids=implode(' ',array_map(static fn($id)=>$id.' 0 R',$pageObjectIds));
  $objects[1]='<< /Type /Catalog /Pages 2 0 R >>';
  $objects[2]='<< /Type /Pages /Kids ['.$kids.'] /Count '.count($pages).' >>';
  $objects[3]='<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
  $objects[4]='<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';
  foreach($images as $idx=>[$bytes,$iw,$ih]){
    $objects[$imageObjectIds[$idx]]='<< /Type /XObject /Subtype /Image /Width '.$iw.' /Height '.$ih.' /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode /Length '.strlen($bytes)." >>\nstream\n".$bytes."\nendstream";
  }
  foreach($pageContents as $idx=>[$stream,$usedImages]){
    $pageId=$pageObjectIds[$idx];$contentId=$pageId+1;
    $xobject='';
    if($usedImages){
      $refs=[];foreach($usedImages as $name=>$oid)$refs[]=$name.' '.$oid.' 0 R';
      $xobject=' /XObject << '.implode(' ',$refs).' >>';
    }
    $objects[$pageId]='<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 3 0 R /F2 4 0 R >>'.$xobject.' >> /Contents '.$contentId.' 0 R >>';
    $objects[$contentId]='<< /Length '.strlen($stream)." >>\nstream\n".$stream.'endstream';
  }
  ksort($objects);
  $pdf="%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
  $offsets=[];
  foreach($objects as $id=>$content){
    $offsets[$id]=strlen($pdf);
    $pdf.=$id." 0 obj\n".$content."\nendobj\n";
  }
  $xrefPos=strlen($pdf);
  $maxId=max(array_keys($objects));
  $pdf.="xref\n0 ".($maxId+1)."\n0000000000 65535 f \n";
  for($id=1;$id<=$maxId;$id++)$pdf.=sprintf('%010d 00000 n ',$offsets[$id])."\n";
  $pdf.="trailer\n<< /Size ".($maxId+1)." /Root 1 0 R >>\nstartxref\n".$xrefPos."\n%%EOF\n";
  return $pdf;
}
function downloadFilename(string $prefix,string $name,string $extension): string {
  $ascii=function_exists('iconv')?(@iconv('UTF-8','ASCII//TRANSLIT//IGNORE',$name)?:$name):$name;
  $slug=strtolower((string)preg_replace('/[^A-Za-z0-9]+/','-',$ascii));
  $slug=trim($slug,'-');
  if($slug==='')$slug='indagine';
  return $prefix.'-'.$slug.'-'.date('Ymd-His').'.'.$extension;
}
function mapSettings(PDO $db): array {
  $saved=readAppSettings($db);
  $boolVal=static fn(string $key,bool $default): bool => array_key_exists($key,$saved)?$saved[$key]==='1':$default;
  $intVal=static fn(string $key,int $default,int $min,int $max): int => max($min,min($max,(int)($saved[$key]??$default)));
  $floatVal=static fn(string $key,float $default,float $min,float $max): float => max($min,min($max,(float)($saved[$key]??$default)));
  return [
    'schema_ready'=>appSettingsExists($db),
    'breadcrumbs_enabled'=>$boolVal('map_breadcrumbs_enabled',true),
    'breadcrumbs_count'=>$intVal('map_breadcrumbs_count',100,1,500),
    'breadcrumbs_min_distance_m'=>$intVal('map_breadcrumbs_min_distance_m',10,0,1000),
    'breadcrumbs_size'=>$intVal('map_breadcrumbs_size',4,2,12),
    'breadcrumbs_opacity'=>$floatVal('map_breadcrumbs_opacity',0.65,0.1,1.0),
    'show_direction'=>$boolVal('map_show_direction',true),
    'show_speed'=>$boolVal('map_show_speed',true),
    'stopped_threshold_kmh'=>$floatVal('map_stopped_threshold_kmh',2.0,0.0,30.0),
  ];
}
function geoDistanceMeters(float $lat1,float $lng1,float $lat2,float $lng2): float {
  $earth=6371000.0;
  $dLat=deg2rad($lat2-$lat1);$dLng=deg2rad($lng2-$lng1);
  $a=sin($dLat/2)**2+cos(deg2rad($lat1))*cos(deg2rad($lat2))*sin($dLng/2)**2;
  return 2*$earth*asin(min(1.0,sqrt($a)));
}
function geoBearingDegrees(float $lat1,float $lng1,float $lat2,float $lng2): float {
  $phi1=deg2rad($lat1);$phi2=deg2rad($lat2);$dLng=deg2rad($lng2-$lng1);
  $y=sin($dLng)*cos($phi2);
  $x=cos($phi1)*sin($phi2)-sin($phi1)*cos($phi2)*cos($dLng);
  return fmod(rad2deg(atan2($y,$x))+360.0,360.0);
}
function movementFromPoints(array $newer,?array $older,float $stoppedThresholdKmh): array {
  $speedKmh=isset($newer['velocita_ms'])&&$newer['velocita_ms']!==null?max(0.0,(float)$newer['velocita_ms'])*3.6:null;
  $heading=isset($newer['direzione_gradi'])&&$newer['direzione_gradi']!==null?fmod((float)$newer['direzione_gradi']+360.0,360.0):null;
  $distance=null;$elapsed=null;
  if($older){
    $distance=geoDistanceMeters((float)$older['lat'],(float)$older['lng'],(float)$newer['lat'],(float)$newer['lng']);
    $elapsed=strtotime((string)$newer['data'])-strtotime((string)$older['data']);
    if($elapsed>0&&$elapsed<=300){
      $computedKmh=($distance/$elapsed)*3.6;
      // Il GPS puo' dare velocita' istantanee rumorose da fermo: se lo
      // spostamento reale e' sotto soglia, prevale il calcolo sulle posizioni.
      if($speedKmh===null||$computedKmh<$stoppedThresholdKmh)$speedKmh=$computedKmh;
      if($distance>=3)$heading=geoBearingDegrees((float)$older['lat'],(float)$older['lng'],(float)$newer['lat'],(float)$newer['lng']);
    }
  }
  if($speedKmh===null)$speedKmh=0.0;
  $moving=$speedKmh>0&&$speedKmh>=$stoppedThresholdKmh;
  return [
    'velocita_kmh'=>round($speedKmh,1),
    'direzione_gradi'=>$heading!==null?round($heading,1):null,
    'in_movimento'=>$moving,
    'distanza_m'=>$distance!==null?round($distance,1):null,
    'intervallo_s'=>$elapsed,
  ];
}

function retentionSettings(PDO $db,array $config): array {
  $cfg=$config['retention']??[];
  $saved=readAppSettings($db);
  $intVal=function(string $dbKey,string $cfgKey,int $default,int $min,int $max) use($saved,$cfg): int {
    $raw=$saved[$dbKey]??($cfg[$cfgKey]??$default);
    return max($min,min($max,(int)$raw));
  };
  $autoRaw=$saved['retention_auto_enabled']??null;
  $autoEnabled=$autoRaw!==null?$autoRaw==='1':true;
  $lastSummary=null;
  if(!empty($saved['retention_last_summary'])){
    $decoded=json_decode((string)$saved['retention_last_summary'],true);
    if(is_array($decoded))$lastSummary=$decoded;
  }
  return [
    'schema_ready'=>appSettingsExists($db),
    'position_log_days'=>$intVal('retention_position_log_days','position_log_days',0,0,3650),
    'audit_logs_days'=>$intVal('retention_audit_logs_days','audit_logs_days',0,0,3650),
    'login_attempts_days'=>$intVal('retention_login_attempts_days','login_attempts_days',1,1,365),
    'auth_tokens_expired_days'=>$intVal('retention_auth_tokens_expired_days','auth_tokens_expired_days',1,0,365),
    'auto_enabled'=>$autoEnabled,
    'interval_minutes'=>max(5,min(1440,(int)($cfg['auto_cleanup_interval_minutes']??60))),
    'last_run_at'=>$saved['retention_last_run_at']??null,
    'last_summary'=>$lastSummary,
  ];
}
function retentionStats(PDO $db): array {
  $stats=[];
  $queries=[
    'position_log'=>'SELECT COUNT(*) total, MIN(data) oldest FROM position_log',
    'audit_logs'=>'SELECT COUNT(*) total, MIN(data) oldest FROM audit_logs',
    'login_attempts'=>'SELECT COUNT(*) total, MIN(tentato_il) oldest FROM login_attempts',
    'auth_tokens_expired'=>'SELECT COUNT(*) total, MIN(scade_il) oldest FROM auth_tokens WHERE scade_il < NOW()',
  ];
  foreach($queries as $key=>$sql){
    $row=$db->query($sql)->fetch();
    $stats[$key]=['total'=>(int)($row['total']??0),'oldest'=>$row['oldest']??null];
  }
  return $stats;
}
function executeRetention(PDO $db,array $config,?int $actorUserId,string $auditAction): array {
  $s=retentionSettings($db,$config);
  $deleted=['position_log'=>0,'audit_logs'=>0,'login_attempts'=>0,'auth_tokens_expired'=>0];
  if($s['position_log_days']>0){
    $q=$db->prepare('DELETE FROM position_log WHERE data < DATE_SUB(NOW(), INTERVAL ? DAY)');
    $q->bindValue(1,$s['position_log_days'],PDO::PARAM_INT);$q->execute();
    $deleted['position_log']=$q->rowCount();
  }
  if($s['audit_logs_days']>0){
    $q=$db->prepare('DELETE FROM audit_logs WHERE data < DATE_SUB(NOW(), INTERVAL ? DAY)');
    $q->bindValue(1,$s['audit_logs_days'],PDO::PARAM_INT);$q->execute();
    $deleted['audit_logs']=$q->rowCount();
  }
  if($s['login_attempts_days']>0){
    $q=$db->prepare('DELETE FROM login_attempts WHERE tentato_il < DATE_SUB(NOW(), INTERVAL ? DAY)');
    $q->bindValue(1,$s['login_attempts_days'],PDO::PARAM_INT);$q->execute();
    $deleted['login_attempts']=$q->rowCount();
  }
  if($s['auth_tokens_expired_days']>0){
    $q=$db->prepare('DELETE FROM auth_tokens WHERE scade_il < DATE_SUB(NOW(), INTERVAL ? DAY)');
    $q->bindValue(1,$s['auth_tokens_expired_days'],PDO::PARAM_INT);$q->execute();
    $deleted['auth_tokens_expired']=$q->rowCount();
  }
  $ranAt=$db->query('SELECT NOW()')->fetchColumn();
  if($s['schema_ready']){
    saveAppSetting($db,'retention_last_run_at',(string)$ranAt);
    saveAppSetting($db,'retention_last_summary',json_encode($deleted,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
  }
  if($actorUserId!==null||array_sum($deleted)>0){
    audit($db,$config,$actorUserId,$auditAction,'retention',null,['deleted'=>$deleted,'policy'=>[
      'position_log_days'=>$s['position_log_days'],
      'audit_logs_days'=>$s['audit_logs_days'],
      'login_attempts_days'=>$s['login_attempts_days'],
      'auth_tokens_expired_days'=>$s['auth_tokens_expired_days'],
    ]]);
  }
  return ['ran_at'=>$ranAt,'deleted'=>$deleted];
}
function maybeRunRetention(PDO $db,array $config): void {
  try{
    $s=retentionSettings($db,$config);
    if(!$s['auto_enabled'])return;
    $hasPolicy=$s['position_log_days']>0||$s['audit_logs_days']>0||$s['login_attempts_days']>0||$s['auth_tokens_expired_days']>0;
    if(!$hasPolicy)return;
    $interval=$s['interval_minutes'];
    if($s['schema_ready']){
      $due=$db->prepare('SELECT 1 FROM app_settings WHERE chiave=? AND valore >= DATE_SUB(NOW(), INTERVAL ? MINUTE)');
      $due->execute(['retention_last_run_at',$interval]);
      if($due->fetchColumn())return;
      $lock=$db->query("SELECT GET_LOCK('ocp_retention', 0)")->fetchColumn();
      if((int)$lock!==1)return;
      try{
        $due->execute(['retention_last_run_at',$interval]);
        if($due->fetchColumn())return;
        executeRetention($db,$config,null,'retention_automatica');
      }finally{
        $db->query("SELECT RELEASE_LOCK('ocp_retention')");
      }
      return;
    }
    $stampFile=rtrim(sys_get_temp_dir(),'/\\').'/obs_retention_'.md5((string)($config['db']['name']??'')).'.stamp';
    if(is_file($stampFile)&&(time()-filemtime($stampFile))<($interval*60))return;
    @touch($stampFile);
    executeRetention($db,$config,null,'retention_automatica');
  }catch(Throwable $e){
    error_log('[ocp-retention] '.$e->getMessage());
  }
}
function activeAdminCountExcluding(PDO $db,int $excludeId): int {
  $q=$db->prepare("SELECT COUNT(*) FROM users WHERE ruolo='admin' AND attivo=1 AND id<>?");
  $q->execute([$excludeId]);
  return (int)$q->fetchColumn();
}

try {
  $configPath=dirname(__DIR__,2).'/config/config.php';
  if(!is_file($configPath)) throw new RuntimeException('Configurazione non trovata: '.$configPath);
  require $configPath;
  $db=$config['db']; $pdo=new PDO("mysql:host={$db['host']};dbname={$db['name']};charset=utf8mb4",$db['user'],$db['pass'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
  $path=parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH);$path=preg_replace('#^.*/api(?=/|$)#','',$path);$path=rtrim($path,'/')?:'/';$method=$_SERVER['REQUEST_METHOD'];
  if($method==='POST'&&$path==='/login'){
    $b=body();$email=filter_var($b['email']??'',FILTER_VALIDATE_EMAIL);$pass=(string)($b['password']??'');need($email&&$pass!=='','Credenziali mancanti');
    $key=(string)($config['app']['audit_hash_key']??'');$ip=$_SERVER['REMOTE_ADDR']??'';
    if(strlen($key)<32||str_starts_with($key,'CAMBIA_'))throw new RuntimeException('Configurare app.audit_hash_key con almeno 32 caratteri casuali');
    $pdo->exec('DELETE FROM login_attempts WHERE tentato_il < DATE_SUB(NOW(), INTERVAL 1 DAY)');
    $emailHash=hash_hmac('sha256',strtolower((string)$email),$key);$ipHash=hash_hmac('sha256',$ip,$key);
    $window=max(1,min(60,(int)($config['app']['login_window_minutes']??15)));$limit=max(3,min(30,(int)($config['app']['login_max_attempts']??8)));
    $q=$pdo->prepare("SELECT COUNT(*) FROM login_attempts WHERE tentato_il>=DATE_SUB(NOW(),INTERVAL ? MINUTE) AND (email_hash=? OR ip_hash=?)");$q->execute([$window,$emailHash,$ipHash]);
    if((int)$q->fetchColumn()>=$limit)out(429,['error'=>'Troppi tentativi. Riprova più tardi.']);
    $colorSelect=tableColumnExists($pdo,'users','colore')?',colore':",'#2563eb' colore";$q=$pdo->prepare("SELECT id,nome,email,password_hash,ruolo,icona$colorSelect FROM users WHERE email=? AND attivo=1");$q->execute([$email]);$u=$q->fetch();
    if(!$u||!password_verify($pass,$u['password_hash'])){$q=$pdo->prepare('INSERT INTO login_attempts(email_hash,ip_hash) VALUES(?,?)');$q->execute([$emailHash,$ipHash]);audit($pdo,$config,null,'login_fallito',null,null,[]);out(401,['error'=>'Email o password non corretti']);}
    $q=$pdo->prepare('DELETE FROM login_attempts WHERE email_hash=? OR ip_hash=?');$q->execute([$emailHash,$ipHash]);audit($pdo,$config,(int)$u['id'],'login', 'user',(int)$u['id']);
    $raw=bin2hex(random_bytes(32));$days=max(1,min(90,(int)$config['app']['token_days']));
    $q=$pdo->prepare('INSERT INTO auth_tokens(user_id,token_hash,scade_il) VALUES(?,?,DATE_ADD(NOW(),INTERVAL ? DAY))');$q->execute([$u['id'],hash('sha256',$raw),$days]);
    unset($u['password_hash']);maybeRunRetention($pdo,$config);out(200,['token'=>$raw,'user'=>$u]);
  }
  if($method==='POST'&&$path==='/cron/retention'){
    $expected=(string)($config['retention']['cron_token']??'');
    if(strlen($expected)<32)out(403,['error'=>'Cron token non configurato']);
    $provided=(string)($_SERVER['HTTP_X_CRON_TOKEN']??'');
    if($provided===''&&preg_match('/^Bearer\s+(\S+)\s*$/i',authorizationHeader(),$m))$provided=$m[1];
    if($provided===''||!hash_equals($expected,$provided))out(401,['error'=>'Cron token non valido']);
    $res=executeRetention($pdo,$config,null,'retention_cron');
    out(200,$res);
  }
  $u=user($pdo);
  maybeRunRetention($pdo,$config);
  if($method==='GET'&&$path==='/me')out(200,['user'=>$u]);
  if($method==='PUT'&&$path==='/me/icon'){$b=body();$icon=iconInput($b['icona']??null);$q=$pdo->prepare('UPDATE users SET icona=? WHERE id=?');$q->execute([$icon,$u['id']]);audit($pdo,$config,(int)$u['id'],'icona_utente_modificata','user',(int)$u['id'],['icona'=>$icon]);$u['icona']=$icon;out(200,['user'=>$u]);}
  if($method==='PUT'&&$path==='/me/preferences'){
    $b=body();$sets=[];$values=[];
    if(array_key_exists('icona',$b)){$icon=iconInput($b['icona']);$sets[]='icona=?';$values[]=$icon;$u['icona']=$icon;}
    if(array_key_exists('colore',$b)){
      if(!tableColumnExists($pdo,'users','colore'))out(409,['error'=>'Colonna colore mancante: esegui database/upgrade-v1.8.4.sql']);
      $color=pinColor($b['colore'],'#2563eb');$sets[]='colore=?';$values[]=$color;$u['colore']=$color;
    }
    need($sets!==[],'Nessun parametro da aggiornare');
    $values[]=$u['id'];
    $q=$pdo->prepare('UPDATE users SET '.implode(',',$sets).' WHERE id=?');$q->execute($values);
    audit($pdo,$config,(int)$u['id'],'parametri_utente_modificati','user',(int)$u['id'],['icona'=>$u['icona'],'colore'=>$u['colore']??null]);
    out(200,['user'=>$u]);
  }
  if($method==='POST'&&$path==='/logout'){preg_match('/^Bearer\s+([A-Fa-f0-9]{64})\s*$/i',authorizationHeader(),$m);$q=$pdo->prepare('DELETE FROM auth_tokens WHERE token_hash=?');$q->execute([hash('sha256',$m[1]??'')]);audit($pdo,$config,(int)$u['id'],'logout','user',(int)$u['id']);out(200,['ok'=>true]);}
  if($path==='/investigations'&&$method==='GET'){
    $current=currentInvestigation($pdo);
    $items=listInvestigations($pdo);
    if($u['ruolo']==='ospite'){
      $items=$current!==null?array_values(array_filter($items,static fn($i)=>$i['id']===$current['id'])):[];
    }
    out(200,['items'=>$items,'current_id'=>$current['id']??null,'current'=>$current]);
  }
  if($path==='/investigations'&&$method==='POST'){
    pinManage($u);
    ensureInvestigationsSchema($pdo);
    $name=trim((string)(body()['nome']??''));
    need($name!==''&&mb_strlen($name)<=120,'Nome indagine non valido');
    $id=insertInvestigation($pdo,$name);
    saveAppSetting($pdo,'investigations_initialized','1');
    setCurrentInvestigation($pdo,$id);
    audit($pdo,$config,(int)$u['id'],'indagine_creata','investigation',$id,['nome'=>$name]);
    out(201,['id'=>$id,'nome'=>$name,'current_id'=>$id,'current'=>['id'=>$id,'nome'=>$name]]);
  }
  if(preg_match('#^/investigations/(\d+)$#',$path,$m)&&$method==='PUT'){
    pinManage($u);$id=(int)$m[1];
    ensureInvestigationsSchema($pdo);
    $existing=investigationRow($pdo,$id);
    if($existing===null)out(404,['error'=>'Indagine non trovata']);
    $name=trim((string)(body()['nome']??''));
    need($name!==''&&mb_strlen($name)<=120,'Nome indagine non valido');
    $nameColumn=investigationNameColumn($pdo)??'nome';
    $q=$pdo->prepare("UPDATE investigations SET `$nameColumn`=? WHERE id=?");$q->execute([$name,$id]);
    audit($pdo,$config,(int)$u['id'],'indagine_rinominata','investigation',$id,['nome'=>$name,'nome_precedente'=>$existing['nome']]);
    $current=currentInvestigation($pdo);
    out(200,['ok'=>true,'id'=>$id,'nome'=>$name,'current_id'=>$current['id']??null,'current'=>$current]);
  }
  if(preg_match('#^/investigations/(\d+)/open$#',$path,$m)&&$method==='POST'){
    pinManage($u);$id=(int)$m[1];
    ensureInvestigationsSchema($pdo);
    $existing=investigationRow($pdo,$id);
    if($existing===null)out(404,['error'=>'Indagine non trovata']);
    setCurrentInvestigation($pdo,$id);
    audit($pdo,$config,(int)$u['id'],'indagine_aperta','investigation',$id,['nome'=>$existing['nome']]);
    out(200,['ok'=>true,'current_id'=>$id,'current'=>$existing]);
  }
  if(preg_match('#^/investigations/(\d+)$#',$path,$m)&&$method==='DELETE'){
    pinManage($u);$id=(int)$m[1];
    ensureInvestigationsSchema($pdo);
    $existing=investigationRow($pdo,$id);
    if($existing===null)out(404,['error'=>'Indagine non trovata']);
    $settings=readAppSettings($pdo);
    $wasCurrent=isset($settings['current_investigation_id'])&&(int)$settings['current_investigation_id']===$id;
    $pinIds=[];
    if(tableColumnExists($pdo,'pins','investigation_id')){
      $q=$pdo->prepare('SELECT id FROM pins WHERE investigation_id=?');$q->execute([$id]);
      $pinIds=array_map('intval',$q->fetchAll(PDO::FETCH_COLUMN));
    }
    $photoFiles=[];
    $pdo->beginTransaction();
    try{
      $photoFiles=deletePinDependents($pdo,$pinIds);
      foreach(array_chunk($pinIds,500) as $chunk){
        $in=implode(',',array_fill(0,count($chunk),'?'));
        $del=$pdo->prepare("DELETE FROM pins WHERE id IN ($in)");$del->execute($chunk);
      }
      // Eventuali altre tabelle con FK verso investigations (schema di
      // produzione non noto): azzera i riferimenti nullable, rimuovi gli altri.
      $fkDeps=[];
      try{
        $q=$pdo->query("SELECT k.TABLE_NAME,k.COLUMN_NAME,c.IS_NULLABLE FROM information_schema.KEY_COLUMN_USAGE k JOIN information_schema.COLUMNS c ON c.TABLE_SCHEMA=k.TABLE_SCHEMA AND c.TABLE_NAME=k.TABLE_NAME AND c.COLUMN_NAME=k.COLUMN_NAME WHERE k.TABLE_SCHEMA=DATABASE() AND k.REFERENCED_TABLE_NAME='investigations' AND k.REFERENCED_COLUMN_NAME='id'");
        $fkDeps=$q->fetchAll();
      }catch(Throwable $e){error_log('[ocp-investigations] lettura FK: '.$e->getMessage());}
      foreach($fkDeps as $dep){
        $table=(string)$dep['TABLE_NAME'];$column=(string)$dep['COLUMN_NAME'];
        if($table==='pins'||$table==='investigations')continue;
        if(!preg_match('/^[A-Za-z0-9_]+$/',$table)||!preg_match('/^[A-Za-z0-9_]+$/',$column))continue;
        try{
          if($dep['IS_NULLABLE']==='YES')$pdo->prepare("UPDATE `$table` SET `$column`=NULL WHERE `$column`=?")->execute([$id]);
          else $pdo->prepare("DELETE FROM `$table` WHERE `$column`=?")->execute([$id]);
        }catch(Throwable $e){error_log('[ocp-investigations] pulizia FK '.$table.': '.$e->getMessage());}
      }
      $del=$pdo->prepare('DELETE FROM investigations WHERE id=?');$del->execute([$id]);
      if($wasCurrent){
        $nextId=$pdo->query('SELECT MIN(id) FROM investigations')->fetchColumn();
        saveAppSetting($pdo,'current_investigation_id',($nextId===false||$nextId===null)?null:(string)(int)$nextId);
      }
      $pdo->commit();
    }catch(Throwable $e){
      if($pdo->inTransaction())$pdo->rollBack();
      throw $e;
    }
    unlinkPhotoFiles($config,$photoFiles);
    audit($pdo,$config,(int)$u['id'],'indagine_eliminata','investigation',$id,['nome'=>$existing['nome'],'pin_eliminati'=>count($pinIds)]);
    $current=currentInvestigation($pdo);
    out(200,['ok'=>true,'pin_eliminati'=>count($pinIds),'current_id'=>$current['id']??null,'current'=>$current]);
  }
  if($path==='/export/report'&&$method==='GET'){
    pinManage($u);
    $format=strtolower((string)($_GET['format']??'csv'));
    need(in_array($format,['csv','pdf'],true),'Formato non valido: usa csv o pdf');
    $current=currentInvestigation($pdo);
    if($current===null)out(409,['error'=>'Nessuna indagine aperta: creane una da Indagini']);
    [$pins,$comments,$photos]=reportData($pdo,$current);
    audit($pdo,$config,(int)$u['id'],'report_esportato','investigation',$current['id'],['nome'=>$current['nome'],'formato'=>$format,'pin'=>count($pins)]);
    $filename=downloadFilename('report',$current['nome'],$format);
    if($format==='csv'){
      $content=buildReportCsv($current,$pins,$comments,$photos);
      header('Content-Type: text/csv; charset=utf-8');
    }else{
      $content=buildReportPdf($current,$pins,$comments,$photos,(string)($config['photo_storage']??''));
      header('Content-Type: application/pdf');
    }
    header('Content-Disposition: attachment; filename="'.$filename.'"');
    header('Content-Length: '.strlen($content));
    echo $content;exit;
  }
  if($path==='/pins'&&$method==='GET'){
    $since=$_GET['since']??null;
    $guest=$u['ruolo']==='ospite';
    $where=[];$params=[];
    if($guest){
      $params[]=$u['id'];
    }else{
      $current=currentInvestigation($pdo);
      if(tableColumnExists($pdo,'pins','investigation_id')){
        if($current!==null){$where[]='p.investigation_id=?';$params[]=$current['id'];}
        else $where[]='1=0';
      }
    }
    if($since){$where[]='p.modificato_il>?';$params[]=$since;}
    $sql='SELECT p.*,COALESCE(u.nome,\'Utente eliminato\') creatore FROM pins p LEFT JOIN users u ON u.id=p.creato_da'.($guest?' JOIN guest_pin_access gpa ON gpa.pin_id=p.id AND gpa.user_id=?':'').($where?' WHERE '.implode(' AND ',$where):'').' ORDER BY p.id DESC';
    $q=$pdo->prepare($sql);$q->execute($params);out(200,['items'=>$q->fetchAll()]);
  }
  if($path==='/pins'&&$method==='POST'){
    if($u['ruolo']==='operatore'&&empty($config['app']['allow_operator_pin_create']))out(403,['error'=>'Creazione pin non consentita']);
    role($u,['admin','ufficio','operatore']);$b=body();$title=trim((string)($b['titolo']??''));need($title!==''&&mb_strlen($title)<=120,'Titolo non valido');[$lat,$lng]=coords($b);
    $description=mb_substr((string)($b['descrizione']??''),0,10000);
    $state=in_array($b['stato']??null,['attivo','chiuso'],true)?$b['stato']:'attivo';
    $icon=iconInput($b['icona']??'pin');$color=pinColor($b['colore']??'#dc2626');
    $hasIcon=tableColumnExists($pdo,'pins','icona');$hasColor=tableColumnExists($pdo,'pins','colore');
    $columns=['titolo','descrizione','lat','lng','stato'];$values=[$title,$description,$lat,$lng,$state];
    if($hasIcon){$columns[]='icona';$values[]=$icon;}
    if($hasColor){$columns[]='colore';$values[]=$color;}
    $columns[]='creato_da';$values[]=$u['id'];
    $current=currentInvestigation($pdo);
    if(tableColumnExists($pdo,'pins','investigation_id')){
      if($current===null)out(409,['error'=>'Nessuna indagine aperta: creane una da Indagini']);
      $columns[]='investigation_id';$values[]=$current['id'];
    }
    [$extraColumns,$extraValues]=requiredPinColumnValues($pdo,$columns,$b);
    $columns=array_merge($columns,$extraColumns);$values=array_merge($values,$extraValues);
    $sql='INSERT INTO pins('.implode(',',$columns).') VALUES('.implode(',',array_fill(0,count($columns),'?')).')';
    $q=$pdo->prepare($sql);$q->execute($values);$id=(int)$pdo->lastInsertId();
    audit($pdo,$config,(int)$u['id'],'pin_creato','pin',$id,['icona'=>$icon,'colore'=>$color,'investigation_id'=>$current['id']??null]);
    out(201,['id'=>$id]);
  }
  if(preg_match('#^/pins/(\d+)$#',$path,$m)){
    $id=(int)$m[1];
    if($method==='GET'){
      requirePinAccess($pdo,$u,$id);
      $q=$pdo->prepare('SELECT p.*,COALESCE(u.nome,\'Utente eliminato\') creatore FROM pins p LEFT JOIN users u ON u.id=p.creato_da WHERE p.id=?');$q->execute([$id]);$p=$q->fetch();if(!$p)out(404,['error'=>'Pin non trovato']);
      $q=$pdo->prepare('SELECT c.id,c.testo,c.data,COALESCE(u.nome,\'Utente eliminato\') autore FROM pin_comments c LEFT JOIN users u ON u.id=c.user_id WHERE c.pin_id=? ORDER BY c.data');$q->execute([$id]);$comments=$q->fetchAll();
      $q=$pdo->prepare('SELECT id,didascalia,data,scattata_il FROM pin_photos WHERE pin_id=? ORDER BY data');$q->execute([$id]);out(200,['pin'=>$p,'comments'=>$comments,'photos'=>$q->fetchAll()]);
    }
    if($method==='PUT'){
      pinManage($u);$b=body();$title=trim((string)($b['titolo']??''));need($title!==''&&mb_strlen($title)<=120,'Titolo non valido');
      [$lat,$lng]=coords($b);
      $description=mb_substr((string)($b['descrizione']??''),0,10000);
      $state=in_array($b['stato']??null,['attivo','chiuso'],true)?$b['stato']:'attivo';
      $icon=iconInput($b['icona']??'pin');$color=pinColor($b['colore']??'#dc2626');
      $exists=$pdo->prepare('SELECT 1 FROM pins WHERE id=?');$exists->execute([$id]);if(!$exists->fetchColumn())out(404,['error'=>'Pin non trovato']);
      $sets=['titolo=?','descrizione=?','lat=?','lng=?','stato=?'];$values=[$title,$description,$lat,$lng,$state];
      if(tableColumnExists($pdo,'pins','icona')){$sets[]='icona=?';$values[]=$icon;}
      if(tableColumnExists($pdo,'pins','colore')){$sets[]='colore=?';$values[]=$color;}
      $values[]=$id;
      $q=$pdo->prepare('UPDATE pins SET '.implode(',',$sets).' WHERE id=?');$q->execute($values);
      audit($pdo,$config,(int)$u['id'],'pin_modificato','pin',$id,['stato'=>$state,'icona'=>$icon,'colore'=>$color,'lat'=>$lat,'lng'=>$lng]);
      out(200,['ok'=>true]);
    }
  }

  if(preg_match('#^/pins/(\d+)$#',$path,$m)&&$method==='DELETE'){
    pinManage($u);$id=(int)$m[1];
    $q=$pdo->prepare('SELECT titolo FROM pins WHERE id=?');$q->execute([$id]);$title=$q->fetchColumn();
    if($title===false)out(404,['error'=>'Pin non trovato']);
    $photoFiles=[];
    $pdo->beginTransaction();
    try{
      $photoFiles=deletePinDependents($pdo,[$id]);
      $del=$pdo->prepare('DELETE FROM pins WHERE id=?');$del->execute([$id]);
      $pdo->commit();
    }catch(Throwable $e){
      if($pdo->inTransaction())$pdo->rollBack();
      throw $e;
    }
    unlinkPhotoFiles($config,$photoFiles);
    audit($pdo,$config,(int)$u['id'],'pin_eliminato','pin',$id,['titolo'=>(string)$title]);
    out(200,['ok'=>true]);
  }
  if(preg_match('#^/pins/(\d+)/move$#',$path,$m)&&$method==='PUT'){
    pinManage($u);$id=(int)$m[1];[$lat,$lng]=coords(body());$pdo->beginTransaction();$q=$pdo->prepare('SELECT lat,lng FROM pins WHERE id=? FOR UPDATE');$q->execute([$id]);$old=$q->fetch();if(!$old){$pdo->rollBack();out(404,['error'=>'Pin non trovato']);}
    $q=$pdo->prepare('UPDATE pins SET lat=?,lng=? WHERE id=?');$q->execute([$lat,$lng,$id]);$q=$pdo->prepare('INSERT INTO pin_moves(pin_id,user_id,lat_old,lng_old,lat_new,lng_new) VALUES(?,?,?,?,?,?)');$q->execute([$id,$u['id'],$old['lat'],$old['lng'],$lat,$lng]);$pdo->commit();audit($pdo,$config,(int)$u['id'],'pin_spostato','pin',$id);out(200,['ok'=>true]);
  }
  if(preg_match('#^/pins/(\d+)/comments$#',$path,$m)){
    $id=(int)$m[1];
    requirePinAccess($pdo,$u,$id);
    $check=$pdo->prepare('SELECT 1 FROM pins WHERE id=?');$check->execute([$id]);if(!$check->fetchColumn())out(404,['error'=>'Pin non trovato']);
    if($method==='GET'){$q=$pdo->prepare('SELECT c.*,COALESCE(u.nome,\'Utente eliminato\') autore FROM pin_comments c LEFT JOIN users u ON u.id=c.user_id WHERE c.pin_id=? ORDER BY c.data');$q->execute([$id]);out(200,['items'=>$q->fetchAll()]);}
    if($method==='POST'){role($u,['admin','ufficio','operatore']);$text=jsonInput('testo',5000);$q=$pdo->prepare('INSERT INTO pin_comments(pin_id,user_id,testo) VALUES(?,?,?)');$q->execute([$id,$u['id'],$text]);$commentId=(int)$pdo->lastInsertId();audit($pdo,$config,(int)$u['id'],'commento_creato','pin',$id,['comment_id'=>$commentId]);out(201,['id'=>$commentId]);}
  }
  if(preg_match('#^/pins/(\d+)/photos$#',$path,$m)&&$method==='POST'){
    role($u,['admin','ufficio','operatore']);
    $id=(int)$m[1];$check=$pdo->prepare('SELECT 1 FROM pins WHERE id=?');$check->execute([$id]);if(!$check->fetchColumn())out(404,['error'=>'Pin non trovato']);need(isset($_FILES['photo'])&&$_FILES['photo']['error']===UPLOAD_ERR_OK,'File non ricevuto');$f=$_FILES['photo'];need($f['size']<=(int)$config['app']['max_photo_bytes'],'Foto troppo grande');
    $info=getimagesize($f['tmp_name']);need($info!==false,'Formato immagine non valido');$mime=$info['mime'];$ext=['image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp'][$mime]??null;need($ext!==null,'Sono accettati JPG, PNG e WebP');$captureAt=captureTime($f['tmp_name'],$mime,trim((string)($_POST['scattata_il']??'')),$config);
    $dir=rtrim($config['photo_storage'],'/');if(!is_dir($dir)&&!mkdir($dir,0750,true))throw new RuntimeException('Cartella foto non creabile');
    $name=bin2hex(random_bytes(20)).'.'.$ext;$dest=$dir.'/'.$name;
    // Ricodifica via GD: rimuove i metadati EXIF dai formati supportati.
    if($mime==='image/jpeg'&&function_exists('imagecreatefromjpeg')){$im=imagecreatefromjpeg($f['tmp_name']);imagejpeg($im,$dest,88);imagedestroy($im);}
    elseif($mime==='image/png'&&function_exists('imagecreatefrompng')){$im=imagecreatefrompng($f['tmp_name']);imagepng($im,$dest,6);imagedestroy($im);}
    elseif($mime==='image/webp'&&function_exists('imagecreatefromwebp')){$im=imagecreatefromwebp($f['tmp_name']);imagewebp($im,$dest,88);imagedestroy($im);}
    else{if(!move_uploaded_file($f['tmp_name'],$dest))throw new RuntimeException('Salvataggio foto non riuscito');}
    $q=$pdo->prepare('INSERT INTO pin_photos(pin_id,file,didascalia,scattata_il,caricata_da) VALUES(?,?,?,?,?)');$q->execute([$id,$name,mb_substr((string)($_POST['didascalia']??''),0,255),$captureAt,$u['id']]);$photoId=(int)$pdo->lastInsertId();audit($pdo,$config,(int)$u['id'],'foto_caricata','pin',$id,['photo_id'=>$photoId,'scattata_il'=>$captureAt]);out(201,['id'=>$photoId]);
  }
  if(preg_match('#^/photos/(\d+)$#',$path,$m)&&$method==='GET'){
    $q=$pdo->prepare('SELECT file,pin_id FROM pin_photos WHERE id=?');$q->execute([(int)$m[1]]);$photo=$q->fetch();if(!$photo)out(404,['error'=>'Foto non trovata']);requirePinAccess($pdo,$u,(int)$photo['pin_id']);$f=$photo['file'];
    $full=rtrim($config['photo_storage'],'/').'/'.basename($f);if(!is_file($full))out(404,['error'=>'File non trovato']);
    $mime=(new finfo(FILEINFO_MIME_TYPE))->file($full);header('Content-Type: '.$mime);header('Content-Disposition: inline; filename="foto"');header('Content-Length: '.filesize($full));readfile($full);exit;
  }
  if($path==='/shift/status'&&$method==='GET'){closeStaleShifts($pdo,$config);out(200,['active'=>activeShift($pdo,(int)$u['id'])]);}
  if($path==='/shift/start'&&$method==='POST'){
    role($u,['admin','ufficio','operatore']);
    closeStaleShifts($pdo,$config);
    if(!activeShift($pdo,(int)$u['id'])){$q=$pdo->prepare('INSERT INTO shifts(user_id,inizio) VALUES(?,NOW())');$q->execute([$u['id']]);audit($pdo,$config,(int)$u['id'],'turno_iniziato','shift',(int)$pdo->lastInsertId());}out(200,['ok'=>true]);
  }
  if($path==='/shift/end'&&$method==='POST'){role($u,['admin','ufficio','operatore']);$q=$pdo->prepare('UPDATE shifts SET fine=NOW() WHERE user_id=? AND fine IS NULL');$q->execute([$u['id']]);$q=$pdo->prepare('DELETE FROM positions WHERE user_id=?');$q->execute([$u['id']]);audit($pdo,$config,(int)$u['id'],'turno_terminato','user',(int)$u['id']);out(200,['ok'=>true]);}
  if($path==='/position'&&$method==='POST'){
    role($u,['admin','ufficio','operatore']);
    need(activeShift($pdo,(int)$u['id']),'Inizia il servizio prima di inviare la posizione');$b=body();[$lat,$lng]=coords($b);$acc=isset($b['precisione'])?max(0,(float)$b['precisione']):null;
    $speedMs=isset($b['velocita_ms'])&&is_numeric($b['velocita_ms'])?max(0.0,min(100.0,(float)$b['velocita_ms'])):null;
    $heading=isset($b['direzione_gradi'])&&is_numeric($b['direzione_gradi'])?fmod((float)$b['direzione_gradi']+360.0,360.0):null;
    if(tableColumnExists($pdo,'positions','velocita_ms')&&tableColumnExists($pdo,'positions','direzione_gradi')){
      $q=$pdo->prepare('INSERT INTO positions(user_id,lat,lng,precisione,velocita_ms,direzione_gradi,aggiornato_il) VALUES(?,?,?,?,?,?,NOW()) ON DUPLICATE KEY UPDATE lat=VALUES(lat),lng=VALUES(lng),precisione=VALUES(precisione),velocita_ms=VALUES(velocita_ms),direzione_gradi=VALUES(direzione_gradi),aggiornato_il=NOW()');$q->execute([$u['id'],$lat,$lng,$acc,$speedMs,$heading]);
    }else{
      $q=$pdo->prepare('INSERT INTO positions(user_id,lat,lng,precisione,aggiornato_il) VALUES(?,?,?,?,NOW()) ON DUPLICATE KEY UPDATE lat=VALUES(lat),lng=VALUES(lng),precisione=VALUES(precisione),aggiornato_il=NOW()');$q->execute([$u['id'],$lat,$lng,$acc]);
    }
    if(tableColumnExists($pdo,'position_log','velocita_ms')&&tableColumnExists($pdo,'position_log','direzione_gradi')){
      $q=$pdo->prepare('INSERT INTO position_log(user_id,lat,lng,velocita_ms,direzione_gradi,data) VALUES(?,?,?,?,?,NOW())');$q->execute([$u['id'],$lat,$lng,$speedMs,$heading]);
    }else{
      $q=$pdo->prepare('INSERT INTO position_log(user_id,lat,lng,data) VALUES(?,?,?,NOW())');$q->execute([$u['id'],$lat,$lng]);
    }
    out(200,['ok'=>true]);
  }
  if($path==='/positions'&&$method==='GET'){
    role($u,['admin','ufficio','operatore']);
    closeStaleShifts($pdo,$config);
    $settings=mapSettings($pdo);
    $hasMovementColumns=tableColumnExists($pdo,'positions','velocita_ms')&&tableColumnExists($pdo,'positions','direzione_gradi');
    $movementSelect=$hasMovementColumns?',p.velocita_ms,p.direzione_gradi':',NULL velocita_ms,NULL direzione_gradi';
    $userColorSelect=tableColumnExists($pdo,'users','colore')?',u.colore':",NULL colore";$q=$pdo->query("SELECT u.id user_id,u.nome,u.icona$userColorSelect,p.lat,p.lng,p.precisione,p.aggiornato_il$movementSelect,(SELECT MAX(s.inizio) FROM shifts s WHERE s.user_id=u.id AND s.fine IS NULL) turno_inizio FROM users u LEFT JOIN positions p ON p.user_id=u.id WHERE u.attivo=1 AND EXISTS (SELECT 1 FROM shifts s WHERE s.user_id=u.id AND s.fine IS NULL) ORDER BY u.nome");
    $items=$q->fetchAll();
    $logHasMovementColumns=tableColumnExists($pdo,'position_log','velocita_ms')&&tableColumnExists($pdo,'position_log','direzione_gradi');
    $logMovementSelect=$logHasMovementColumns?',velocita_ms,direzione_gradi':',NULL velocita_ms,NULL direzione_gradi';
    // Si leggono piu' punti del numero di briciole richiesto per poter
    // scartare fermate e punti troppo ravvicinati restando entro il limite.
    $fetchLimit=max(200,min(2500,$settings['breadcrumbs_count']*5));
    $logQuery=$pdo->prepare("SELECT id,lat,lng,data$logMovementSelect FROM position_log WHERE user_id=? AND data>=? ORDER BY data DESC,id DESC LIMIT $fetchLimit");
    foreach($items as &$item){
      $item['velocita_kmh']=null;$item['direzione_gradi']=null;$item['in_movimento']=false;$item['briciole']=[];
      if($item['lat']===null||$item['lng']===null||!$item['aggiornato_il'])continue;
      $shiftStart=$item['turno_inizio']?:date('Y-m-d H:i:s',strtotime((string)$item['aggiornato_il'])-3600);
      $logQuery->execute([$item['user_id'],$shiftStart]);
      $points=$logQuery->fetchAll(); // dal piu' recente al piu' vecchio
      if(!$points){
        $points=[['lat'=>$item['lat'],'lng'=>$item['lng'],'data'=>$item['aggiornato_il'],'velocita_ms'=>$item['velocita_ms']??null,'direzione_gradi'=>$item['direzione_gradi']??null]];
      }
      $currentMovement=movementFromPoints($points[0],$points[1]??null,$settings['stopped_threshold_kmh']);
      $item['velocita_kmh']=$currentMovement['velocita_kmh'];
      $item['direzione_gradi']=$currentMovement['direzione_gradi'];
      $item['in_movimento']=$currentMovement['in_movimento'];
      if($settings['breadcrumbs_enabled']){
        $crumbs=[];$lastKept=null;
        for($i=0;$i<count($points)-1&&count($crumbs)<$settings['breadcrumbs_count'];$i++){
          $movement=movementFromPoints($points[$i],$points[$i+1],$settings['stopped_threshold_kmh']);
          if(!$movement['in_movimento'])continue;
          $point=['lat'=>(float)$points[$i]['lat'],'lng'=>(float)$points[$i]['lng'],'data'=>$points[$i]['data'],'velocita_kmh'=>$movement['velocita_kmh'],'direzione_gradi'=>$movement['direzione_gradi']];
          if($lastKept!==null&&geoDistanceMeters($point['lat'],$point['lng'],$lastKept['lat'],$lastKept['lng'])<$settings['breadcrumbs_min_distance_m'])continue;
          $crumbs[]=$point;$lastKept=$point;
        }
        $item['briciole']=array_reverse($crumbs); // ordine cronologico per il client
      }
      unset($item['velocita_ms']);
    }
    unset($item);
    out(200,['items'=>$items,'map_settings'=>$settings]);
  }
  if($path==='/users'&&$method==='GET'){role($u,['admin']);$q=$pdo->query('SELECT id,nome,email,ruolo,icona,attivo,creato_il FROM users ORDER BY nome');out(200,['items'=>$q->fetchAll()]);}
  if($path==='/users/audit'&&$method==='GET'){
    role($u,['admin']);
    $limit=max(1,min(200,(int)($_GET['limit']??100)));
    out(200,auditQuery($pdo,$limit,0,trim((string)($_GET['q']??'')),trim((string)($_GET['azione']??'')),(int)($_GET['user_id']??0)));
  }
  if(preg_match('#^/users/(\d+)/pins$#',$path,$m)&&$method==='GET'){
    role($u,['admin']);$id=(int)$m[1];$q=$pdo->prepare("SELECT id,ruolo FROM users WHERE id=?");$q->execute([$id]);$target=$q->fetch();if(!$target)out(404,['error'=>'Utente non trovato']);
    $q=$pdo->query('SELECT id,titolo,descrizione,lat,lng,stato,icona,colore FROM pins ORDER BY titolo');$items=$q->fetchAll();
    $q=$pdo->prepare('SELECT pin_id FROM guest_pin_access WHERE user_id=?');$q->execute([$id]);$allowed=array_map('intval',$q->fetchAll(PDO::FETCH_COLUMN));out(200,['items'=>$items,'allowed'=>$allowed,'ruolo'=>$target['ruolo']]);
  }
  if(preg_match('#^/users/(\d+)/pins$#',$path,$m)&&$method==='PUT'){
    role($u,['admin']);$id=(int)$m[1];$q=$pdo->prepare("SELECT ruolo FROM users WHERE id=?");$q->execute([$id]);$targetRole=$q->fetchColumn();if($targetRole===false)out(404,['error'=>'Utente non trovato']);need($targetRole==='ospite','I permessi pin si applicano solo agli ospiti');$b=body();$ids=$b['pin_ids']??[];need(is_array($ids)&&count($ids)<=500,'Elenco pin non valido');$ids=array_values(array_unique(array_filter(array_map('intval',$ids),fn($v)=>$v>0)));$pdo->beginTransaction();$q=$pdo->prepare('DELETE FROM guest_pin_access WHERE user_id=?');$q->execute([$id]);$ins=$pdo->prepare('INSERT INTO guest_pin_access(user_id,pin_id) SELECT ?,id FROM pins WHERE id=?');foreach($ids as $pinId)$ins->execute([$id,$pinId]);$pdo->commit();audit($pdo,$config,(int)$u['id'],'permessi_pin_ospite_modificati','user',$id,['pin_ids'=>$ids]);out(200,['ok'=>true,'allowed'=>$ids]);
  }
  if($path==='/users'&&$method==='POST'){
    role($u,['admin']);$b=body();$email=filter_var(trim((string)($b['email']??'')),FILTER_VALIDATE_EMAIL);$name=trim((string)($b['nome']??''));$pass=(string)($b['password']??'');$r=$b['ruolo']??'operatore';
    need($email&&$name!==''&&mb_strlen($name)<=100&&mb_strlen((string)$email)<=190&&mb_strlen($pass)>=12&&in_array($r,['admin','ufficio','operatore','ospite'],true),'Dati utente non validi (password minima 12 caratteri)');
    $dup=$pdo->prepare('SELECT 1 FROM users WHERE email=?');$dup->execute([$email]);if($dup->fetchColumn())out(409,['error'=>'Esiste già un utente con questa email']);
    $q=$pdo->prepare('INSERT INTO users(nome,email,password_hash,ruolo) VALUES(?,?,?,?)');$q->execute([$name,$email,password_hash($pass,PASSWORD_DEFAULT),$r]);
    $id=(int)$pdo->lastInsertId();audit($pdo,$config,(int)$u['id'],'utente_creato','user',$id,['nome'=>$name,'ruolo'=>$r]);out(201,['id'=>$id]);
  }
  if(preg_match('#^/users/(\d+)/password$#',$path,$m)&&$method==='PUT'){
    role($u,['admin']);$id=(int)$m[1];$pass=(string)(body()['password']??'');
    need(mb_strlen($pass)>=12&&strlen($pass)<=255,'Password minima 12 caratteri');
    $exists=$pdo->prepare('SELECT 1 FROM users WHERE id=?');$exists->execute([$id]);if(!$exists->fetchColumn())out(404,['error'=>'Utente non trovato']);
    $q=$pdo->prepare('UPDATE users SET password_hash=? WHERE id=?');$q->execute([password_hash($pass,PASSWORD_DEFAULT),$id]);
    $q=$pdo->prepare('DELETE FROM auth_tokens WHERE user_id=?');$q->execute([$id]);
    audit($pdo,$config,(int)$u['id'],'password_reimpostata','user',$id);
    out(200,['ok'=>true,'self_revoked'=>$id===(int)$u['id']]);
  }
  if(preg_match('#^/users/(\d+)$#',$path,$m)&&$method==='PUT'){
    role($u,['admin']);$id=(int)$m[1];$b=body();
    $q=$pdo->prepare('SELECT id,nome,email,ruolo,attivo FROM users WHERE id=?');$q->execute([$id]);$existing=$q->fetch();
    if(!$existing)out(404,['error'=>'Utente non trovato']);
    $name=array_key_exists('nome',$b)?trim((string)$b['nome']):$existing['nome'];
    $email=array_key_exists('email',$b)?filter_var(trim((string)$b['email']),FILTER_VALIDATE_EMAIL):$existing['email'];
    $r=$b['ruolo']??$existing['ruolo'];
    $active=array_key_exists('attivo',$b)?(!empty($b['attivo'])?1:0):(int)$existing['attivo'];
    need($name!==''&&mb_strlen($name)<=100,'Nome non valido');
    need($email&&mb_strlen((string)$email)<=190,'Email non valida');
    need(in_array($r,['admin','ufficio','operatore','ospite'],true),'Ruolo non valido');
    if($id===(int)$u['id']&&(!$active||$r!=='admin'))out(422,['error'=>'Non puoi disattivare o declassare il tuo account']);
    if($existing['ruolo']==='admin'&&(int)$existing['attivo']===1&&(!$active||$r!=='admin')&&activeAdminCountExcluding($pdo,$id)<1){
      out(422,['error'=>'Deve rimanere almeno un amministratore attivo']);
    }
    $dup=$pdo->prepare('SELECT 1 FROM users WHERE email=? AND id<>?');$dup->execute([$email,$id]);if($dup->fetchColumn())out(409,['error'=>'Esiste già un altro utente con questa email']);
    $q=$pdo->prepare('UPDATE users SET nome=?,email=?,ruolo=?,attivo=? WHERE id=?');$q->execute([$name,$email,$r,$active,$id]);
    if($existing['ruolo']==='ospite'&&$r!=='ospite'){$pdo->prepare('DELETE FROM guest_pin_access WHERE user_id=?')->execute([$id]);}
    if(!$active){
      $pdo->prepare('UPDATE shifts SET fine=NOW() WHERE user_id=? AND fine IS NULL')->execute([$id]);
      $pdo->prepare('DELETE FROM positions WHERE user_id=?')->execute([$id]);
    }
    $mustRevoke=!$active||$r!==$existing['ruolo']||strcasecmp((string)$email,(string)$existing['email'])!==0;
    if($mustRevoke){
      if($id===(int)$u['id']&&currentTokenHash()!==null){
        $q=$pdo->prepare('DELETE FROM auth_tokens WHERE user_id=? AND token_hash<>?');$q->execute([$id,currentTokenHash()]);
      }else{
        $pdo->prepare('DELETE FROM auth_tokens WHERE user_id=?')->execute([$id]);
      }
    }
    audit($pdo,$config,(int)$u['id'],'utente_modificato','user',$id,['nome'=>$name,'email'=>$email,'ruolo'=>$r,'attivo'=>$active]);
    out(200,['ok'=>true]);
  }
  if(preg_match('#^/users/(\d+)$#',$path,$m)&&$method==='DELETE'){
    role($u,['admin']);$id=(int)$m[1];
    if($id===(int)$u['id'])out(422,['error'=>'Non puoi eliminare il tuo account']);
    $q=$pdo->prepare('SELECT id,nome,email,ruolo,attivo FROM users WHERE id=?');$q->execute([$id]);$target=$q->fetch();
    if(!$target)out(404,['error'=>'Utente non trovato']);
    if($target['ruolo']==='admin'&&(int)$target['attivo']===1&&activeAdminCountExcluding($pdo,$id)<1){
      out(422,['error'=>'Deve rimanere almeno un amministratore attivo']);
    }
    try{
      $pdo->prepare('DELETE FROM users WHERE id=?')->execute([$id]);
    }catch(PDOException $ex){
      if($ex->getCode()==='23000')out(409,['error'=>'Impossibile eliminare l\'utente: applica prima database/upgrade-v1.5.sql oppure disabilita l\'account.']);
      throw $ex;
    }
    audit($pdo,$config,(int)$u['id'],'utente_eliminato','user',$id,['nome'=>$target['nome'],'email'=>$target['email'],'ruolo'=>$target['ruolo']]);
    out(200,['ok'=>true]);
  }
  if($path==='/maintenance/audit'&&$method==='GET'){
    role($u,['admin']);
    $limit=max(1,min(500,(int)($_GET['limit']??100)));
    $offset=max(0,(int)($_GET['offset']??0));
    out(200,auditQuery($pdo,$limit,$offset,trim((string)($_GET['q']??'')),trim((string)($_GET['azione']??'')),(int)($_GET['user_id']??0)));
  }
  if($path==='/maintenance/backup'&&$method==='GET'){
    role($u,['admin']);
    if(!class_exists('ZipArchive'))out(501,['error'=>'Backup non disponibile: estensione PHP ZipArchive mancante sul server']);
    @set_time_limit(0);
    $stamp=date('Ymd-His');
    $dumpFile=tempnam(sys_get_temp_dir(),'ocp-dump-');
    $zipFile=tempnam(sys_get_temp_dir(),'ocp-backup-');
    if($dumpFile===false||$zipFile===false)out(500,['error'=>'Impossibile creare i file temporanei per il backup']);
    try{
      // Dump SQL scritto su file temporaneo riga per riga, senza tenere
      // l'intero database in memoria.
      $fh=fopen($dumpFile,'wb');
      if($fh===false)throw new RuntimeException('Impossibile scrivere il dump temporaneo');
      $dbName=(string)$pdo->query('SELECT DATABASE()')->fetchColumn();
      fwrite($fh,"-- Backup OCP\n-- Database: $dbName\n-- Generato: ".date('Y-m-d H:i:s')."\nSET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\n\n");
      $tables=$pdo->query("SHOW FULL TABLES WHERE Table_type='BASE TABLE'")->fetchAll(PDO::FETCH_COLUMN);
      $rowCounts=[];
      foreach($tables as $table){
        if(!preg_match('/^[A-Za-z0-9_]+$/',(string)$table))continue;
        $create=$pdo->query("SHOW CREATE TABLE `$table`")->fetch(PDO::FETCH_NUM);
        fwrite($fh,"DROP TABLE IF EXISTS `$table`;\n".$create[1].";\n\n");
        $stmt=$pdo->query("SELECT * FROM `$table`");
        $columnCount=$stmt->columnCount();
        $meta=[];
        for($i=0;$i<$columnCount;$i++)$meta[]=$stmt->getColumnMeta($i);
        $batch=[];$batchBytes=0;$count=0;
        $flushBatch=function() use(&$batch,&$batchBytes,$fh,$table): void {
          if(!$batch)return;
          fwrite($fh,"INSERT INTO `$table` VALUES\n".implode(",\n",$batch).";\n");
          $batch=[];$batchBytes=0;
        };
        while(($row=$stmt->fetch(PDO::FETCH_NUM))!==false){
          $count++;
          $values=[];
          foreach($row as $i=>$value){
            if($value===null){$values[]='NULL';continue;}
            $native=strtoupper((string)($meta[$i]['native_type']??''));
            $flags=$meta[$i]['flags']??[];
            if(in_array($native,['BINARY','VARBINARY'],true)||in_array('binary',$flags,true)){
              $values[]=$value===''?"''":'0x'.bin2hex((string)$value);
            }elseif(in_array($native,['TINY','SHORT','LONG','LONGLONG','INT24','FLOAT','DOUBLE','DECIMAL','NEWDECIMAL'],true)&&is_numeric($value)){
              $values[]=(string)$value;
            }else{
              $values[]=$pdo->quote((string)$value);
            }
          }
          $tuple='('.implode(',',$values).')';
          $batch[]=$tuple;$batchBytes+=strlen($tuple);
          if(count($batch)>=100||$batchBytes>=524288)$flushBatch();
        }
        $flushBatch();
        $rowCounts[$table]=$count;
        fwrite($fh,"\n");
      }
      fwrite($fh,"SET FOREIGN_KEY_CHECKS=1;\n");
      fclose($fh);
      $zip=new ZipArchive();
      if($zip->open($zipFile,ZipArchive::CREATE|ZipArchive::OVERWRITE)!==true)throw new RuntimeException('Impossibile creare l\'archivio ZIP');
      $zip->addFile($dumpFile,'database.sql');
      $photoCount=0;
      $photoDir=rtrim((string)($config['photo_storage']??''),'/');
      if($photoDir!==''&&is_dir($photoDir)){
        foreach(scandir($photoDir)?:[] as $entry){
          $full=$photoDir.'/'.$entry;
          if($entry==='.'||$entry==='..'||!is_file($full))continue;
          $zip->addFile($full,'foto/'.basename($entry));
          $photoCount++;
        }
      }
      $manifest="Backup OCP\nGenerato: ".date('Y-m-d H:i:s')."\nDatabase: $dbName\nFoto incluse: $photoCount\n\nTabelle:\n";
      foreach($rowCounts as $table=>$count)$manifest.="- $table: $count righe\n";
      $zip->addFromString('LEGGIMI.txt',$manifest);
      $zip->close();
      $size=(int)filesize($zipFile);
      audit($pdo,$config,(int)$u['id'],'backup_scaricato','backup',null,['tabelle'=>count($rowCounts),'foto'=>$photoCount,'byte'=>$size]);
      header('Content-Type: application/zip');
      header('Content-Disposition: attachment; filename="backup-ocp-'.$stamp.'.zip"');
      header('Content-Length: '.$size);
      readfile($zipFile);
      @unlink($dumpFile);@unlink($zipFile);
      exit;
    }catch(Throwable $e){
      @unlink($dumpFile);@unlink($zipFile);
      throw $e;
    }
  }
  if($path==='/maintenance/map'&&$method==='GET'){
    role($u,['admin']);
    out(200,['settings'=>mapSettings($pdo)]);
  }
  if($path==='/maintenance/map'&&$method==='PUT'){
    role($u,['admin']);
    if(!appSettingsExists($pdo))out(409,['error'=>'Tabella app_settings mancante: esegui prima database/upgrade-v1.5.sql']);
    $b=body();
    $count=(int)($b['breadcrumbs_count']??100);
    $minDistance=(int)($b['breadcrumbs_min_distance_m']??10);
    $size=(int)($b['breadcrumbs_size']??4);
    $opacity=(float)($b['breadcrumbs_opacity']??0.65);
    $threshold=(float)($b['stopped_threshold_kmh']??2);
    need($count>=1&&$count<=500,'Numero briciole non valido (1-500)');
    need($minDistance>=0&&$minDistance<=1000,'Distanza minima briciole non valida (0-1000 m)');
    need($size>=2&&$size<=12,'Dimensione briciole non valida (2-12)');
    need($opacity>=0.1&&$opacity<=1,'Opacita briciole non valida (0,1-1)');
    need($threshold>=0&&$threshold<=30,'Soglia fermo non valida (0-30 km/h)');
    $values=[
      'map_breadcrumbs_enabled'=>!empty($b['breadcrumbs_enabled'])?'1':'0',
      'map_breadcrumbs_count'=>(string)$count,
      'map_breadcrumbs_min_distance_m'=>(string)$minDistance,
      'map_breadcrumbs_size'=>(string)$size,
      'map_breadcrumbs_opacity'=>(string)$opacity,
      'map_show_direction'=>!empty($b['show_direction'])?'1':'0',
      'map_show_speed'=>!empty($b['show_speed'])?'1':'0',
      'map_stopped_threshold_kmh'=>(string)$threshold,
    ];
    foreach($values as $key=>$value)saveAppSetting($pdo,$key,$value);
    audit($pdo,$config,(int)$u['id'],'mappa_configurata','map',null,mapSettings($pdo));
    out(200,['ok'=>true,'settings'=>mapSettings($pdo)]);
  }

  if($path==='/maintenance/diagnostics'&&$method==='GET'){
    role($u,['admin']);
    $columns=function(string $table) use($pdo): array {
      $q=$pdo->prepare('SELECT COLUMN_NAME nome,COLUMN_TYPE tipo,IS_NULLABLE nullable,COLUMN_DEFAULT predefinito,EXTRA extra,COLUMN_KEY chiave FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? ORDER BY ORDINAL_POSITION');
      $q->execute([$table]);return $q->fetchAll();
    };
    $indexes=function(string $table) use($pdo): array {
      $q=$pdo->prepare('SELECT INDEX_NAME nome,NON_UNIQUE non_unico,GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) colonne FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? GROUP BY INDEX_NAME,NON_UNIQUE');
      $q->execute([$table]);return $q->fetchAll();
    };
    out(200,['diagnostics'=>[
      'php'=>PHP_VERSION,
      'database'=>$pdo->query('SELECT DATABASE()')->fetchColumn(),
      'pins_colonne'=>$columns('pins'),
      'pins_indici'=>$indexes('pins'),
      'audit_logs_colonne'=>$columns('audit_logs'),
      'app_settings'=>appSettingsExists($pdo),
      'positions_movimento'=>tableColumnExists($pdo,'positions','velocita_ms'),
      'position_log_movimento'=>tableColumnExists($pdo,'position_log','velocita_ms'),
    ]]);
  }
  if($path==='/maintenance/retention'&&$method==='GET'){
    role($u,['admin']);
    out(200,['settings'=>retentionSettings($pdo,$config),'stats'=>retentionStats($pdo)]);
  }
  if($path==='/maintenance/retention'&&$method==='PUT'){
    role($u,['admin']);
    if(!appSettingsExists($pdo))out(409,['error'=>'Tabella app_settings mancante: esegui prima database/upgrade-v1.5.sql']);
    $b=body();
    $posDays=(int)($b['position_log_days']??0);
    $audDays=(int)($b['audit_logs_days']??0);
    $logDays=(int)($b['login_attempts_days']??1);
    $tokDays=(int)($b['auth_tokens_expired_days']??1);
    $auto=!empty($b['auto_enabled'])?'1':'0';
    need($posDays>=0&&$posDays<=3650,'Giorni retention position_log non validi (0-3650)');
    need($audDays>=0&&$audDays<=3650,'Giorni retention audit_logs non validi (0-3650)');
    need($logDays>=1&&$logDays<=365,'Giorni retention login_attempts non validi (1-365)');
    need($tokDays>=0&&$tokDays<=365,'Giorni retention token scaduti non validi (0-365)');
    saveAppSetting($pdo,'retention_position_log_days',(string)$posDays);
    saveAppSetting($pdo,'retention_audit_logs_days',(string)$audDays);
    saveAppSetting($pdo,'retention_login_attempts_days',(string)$logDays);
    saveAppSetting($pdo,'retention_auth_tokens_expired_days',(string)$tokDays);
    saveAppSetting($pdo,'retention_auto_enabled',$auto);
    audit($pdo,$config,(int)$u['id'],'retention_configurata','retention',null,[
      'position_log_days'=>$posDays,
      'audit_logs_days'=>$audDays,
      'login_attempts_days'=>$logDays,
      'auth_tokens_expired_days'=>$tokDays,
      'auto_enabled'=>$auto==='1',
    ]);
    out(200,['ok'=>true,'settings'=>retentionSettings($pdo,$config),'stats'=>retentionStats($pdo)]);
  }
  if($path==='/maintenance/retention/run'&&$method==='POST'){
    role($u,['admin']);
    $res=executeRetention($pdo,$config,(int)$u['id'],'retention_eseguita');
    out(200,['ok'=>true,'result'=>$res,'settings'=>retentionSettings($pdo,$config),'stats'=>retentionStats($pdo)]);
  }
  if($path==='/maintenance/telegram'&&$method==='GET'){
    role($u,['admin']);
    out(200,['settings'=>telegramPublicSettings($pdo)]);
  }
  if($path==='/maintenance/telegram'&&$method==='PUT'){
    role($u,['admin']);
    if(!appSettingsExists($pdo))out(409,['error'=>'Tabella app_settings mancante: esegui prima database/upgrade-v1.5.sql']);
    $b=body();
    $enabled=!empty($b['enabled']);
    $chatId=trim((string)($b['chat_id']??''));
    $clearToken=!empty($b['clear_token']);
    $newToken=trim((string)($b['bot_token']??''));
    $current=telegramSettings($pdo);
    $finalToken=$clearToken?'':($newToken!==''?$newToken:$current['bot_token']);
    if($enabled){
      need($finalToken!==''&&preg_match('/^\d{6,12}:[A-Za-z0-9_-]{20,}$/',$finalToken),'Token bot Telegram non valido');
      need($chatId!==''&&preg_match('/^(?:-?\d+|@[A-Za-z0-9_]{5,})$/',$chatId),'Chat ID Telegram non valido');
    }else{
      if($newToken!=='')need((bool)preg_match('/^\d{6,12}:[A-Za-z0-9_-]{20,}$/',$newToken),'Token bot Telegram non valido');
      if($chatId!=='')need((bool)preg_match('/^(?:-?\d+|@[A-Za-z0-9_]{5,})$/',$chatId),'Chat ID Telegram non valido');
    }
    $rawEvents=$b['events']??[];
    need(is_array($rawEvents),'Elenco eventi non valido');
    $validEvents=array_keys(telegramAvailableEvents());
    $events=array_values(array_unique(array_intersect(array_map('strval',$rawEvents),$validEvents)));
    saveAppSetting($pdo,'telegram_enabled',$enabled?'1':'0');
    saveAppSetting($pdo,'telegram_bot_token',$finalToken);
    saveAppSetting($pdo,'telegram_chat_id',$chatId);
    saveAppSetting($pdo,'telegram_events',json_encode($events,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
    audit($pdo,$config,(int)$u['id'],'telegram_configurato','telegram',null,['enabled'=>$enabled,'events_count'=>count($events)]);
    out(200,['ok'=>true,'settings'=>telegramPublicSettings($pdo)]);
  }
  if($path==='/maintenance/telegram/test'&&$method==='POST'){
    role($u,['admin']);
    $b=body();
    $saved=telegramSettings($pdo);
    $token=trim((string)($b['bot_token']??''))?:$saved['bot_token'];
    $chatId=trim((string)($b['chat_id']??''))?:$saved['chat_id'];
    need($token!==''&&$chatId!=='','Inserisci e salva prima Bot Token e Chat ID');
    $msg="<b>[OCP] Messaggio di test</b>\nConfigurazione bot Telegram verificata da <b>".htmlspecialchars((string)$u['nome'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8')."</b>.";
    $res=sendTelegramMessage($token,$chatId,$msg);
    if(!$res['ok'])out(502,['error'=>'Invio Telegram fallito: '.$res['error']]);
    out(200,['ok'=>true]);
  }
  if($path==='/geocode/search'&&$method==='GET'){
    $q=trim((string)($_GET['q']??''));
    need(mb_strlen($q)>=2&&mb_strlen($q)<=200,'Inserisci almeno 2 caratteri per la ricerca');
    $baseUrl=(string)($config['app']['base_url']??'https://ocp.xorse.it');
    $url='https://nominatim.openstreetmap.org/search?format=jsonv2&addressdetails=1&limit=5&accept-language=it&q='.rawurlencode($q);
    $res=httpRequest($url,'GET',['User-Agent: OCP/1.9.7 (+'.$baseUrl.')','Accept: application/json'],null,5);
    if(!$res['ok'])out(502,['error'=>'Servizio ricerca indirizzi temporaneamente non disponibile']);
    $rows=json_decode($res['body'],true);
    if(!is_array($rows))$rows=[];
    $items=array_map(static fn($r)=>[
      'display_name'=>(string)($r['display_name']??''),
      'lat'=>isset($r['lat'])?(float)$r['lat']:null,
      'lng'=>isset($r['lon'])?(float)$r['lon']:null,
      'type'=>(string)($r['type']??''),
    ],$rows);
    $items=array_values(array_filter($items,static fn($r)=>$r['display_name']!==''&&$r['lat']!==null&&$r['lng']!==null));
    out(200,['items'=>$items]);
  }
  if($path==='/geocode/reverse'&&$method==='GET'){
    [$lat,$lng]=coords($_GET);
    $baseUrl=(string)($config['app']['base_url']??'https://ocp.xorse.it');
    $url='https://nominatim.openstreetmap.org/reverse?format=jsonv2&addressdetails=1&zoom=18&accept-language=it&lat='.rawurlencode((string)$lat).'&lon='.rawurlencode((string)$lng);
    $res=httpRequest($url,'GET',['User-Agent: OCP/1.9.7 (+'.$baseUrl.')','Accept: application/json'],null,5);
    if(!$res['ok'])out(502,['error'=>'Servizio reverse geocoding temporaneamente non disponibile']);
    $data=json_decode($res['body'],true);
    if(!is_array($data))out(404,['error'=>'Indirizzo non trovato']);
    $addr=$data['address']??[];
    $parts=[];
    $road=trim((string)($addr['road']??$addr['pedestrian']??$addr['footway']??$addr['path']??''));
    $house=trim((string)($addr['house_number']??''));
    if($road!=='')$parts[]=$house!==''?"$road, $house":$road;
    $city=trim((string)($addr['city']??$addr['town']??$addr['village']??$addr['municipality']??$addr['hamlet']??''));
    $postcode=trim((string)($addr['postcode']??''));
    $cityLine=trim(($postcode!==''?$postcode.' ':'').$city);
    if($cityLine!=='')$parts[]=$cityLine;
    $prov=trim((string)($addr['county']??$addr['state_district']??$addr['state']??''));
    if($prov!==''&&$prov!==$city)$parts[]=$prov;
    $formatted=$parts?implode(' – ',$parts):(string)($data['display_name']??'');
    out(200,['address'=>$formatted,'display_name'=>(string)($data['display_name']??$formatted)]);
  }
  out(404,['error'=>'Endpoint non trovato']);
} catch(Throwable $e) {
  error_log('[ocp-api] '.($_SERVER['REQUEST_METHOD']??'').' '.($_SERVER['REQUEST_URI']??'').' '.$e->getMessage());
  $isAdmin=isset($u)&&is_array($u)&&($u['ruolo']??null)==='admin';
  $detail=$isAdmin?mb_substr($e->getMessage(),0,500):null;
  if($e instanceof PDOException&&(string)$e->getCode()==='23000'){
    out(409,array_filter(['error'=>'Operazione non riuscita: vincolo del database violato (possibile duplicato o riferimento non valido)','dettaglio'=>$detail]));
  }
  out(500,array_filter(['error'=>'Errore interno del server','dettaglio'=>$detail]));
}

<?php
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');

function out(int $status, array $data): never { http_response_code($status); echo json_encode($data, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES); exit; }
function body(): array { $v=json_decode(file_get_contents('php://input'),true); return is_array($v)?$v:[]; }
function need(bool $ok,string $msg='Dati non validi'): void { if(!$ok) out(422,['error'=>$msg]); }
function role(array $u,array $roles): void { if(!in_array($u['ruolo'],$roles,true)) out(403,['error'=>'Operazione non autorizzata']); }
function allowedIcons(): array { return ['user','person','group','eye','car','taxi','van','truck','bus','motorcycle','bicycle','walk','run','train','boat','plane','camera','shield','star','flag','pin','home','building','shop','factory','school','hospital','roadwork','parking','warning','info','search','key','tools','fuel','cart','dog','heart','check','target']; }
function iconInput(mixed $value,string $fallback='pin'): string { $value=(string)$value;need(in_array($value,allowedIcons(),true),'Icona non valida');return $value?:$fallback; }
function pinColor(mixed $value,string $fallback='#dc2626'): string { $value=(string)($value??$fallback);need((bool)preg_match('/^#[0-9a-fA-F]{6}$/',$value),'Colore non valido');return strtolower($value); }
function authorizationHeader(): string {
  foreach(['HTTP_AUTHORIZATION','REDIRECT_HTTP_AUTHORIZATION'] as $key)if(!empty($_SERVER[$key]))return (string)$_SERVER[$key];
  if(function_exists('getallheaders'))foreach(getallheaders() as $name=>$value)if(strcasecmp((string)$name,'Authorization')===0)return (string)$value;
  return '';
}
function user(PDO $db): array {
  $auth=authorizationHeader();
  if(!preg_match('/^Bearer\s+([A-Fa-f0-9]{64})\s*$/i',$auth,$m)) out(401,['error'=>'Autenticazione richiesta']);
  $q=$db->prepare("SELECT u.id,u.nome,u.email,u.ruolo,u.icona FROM auth_tokens t JOIN users u ON u.id=t.user_id WHERE t.token_hash=? AND t.scade_il>NOW() AND u.attivo=1");
  $q->execute([hash('sha256',$m[1])]); $u=$q->fetch(PDO::FETCH_ASSOC);
  if(!$u) out(401,['error'=>'Token non valido o scaduto']); return $u;
}
function jsonInput(string $key,int $max=5000): string { $b=body(); $v=trim((string)($b[$key]??'')); need($v!=='' && mb_strlen($v)<=$max,"Campo $key mancante o troppo lungo"); return $v; }
function coords(array $b): array { $lat=filter_var($b['lat']??null,FILTER_VALIDATE_FLOAT);$lng=filter_var($b['lng']??null,FILTER_VALIDATE_FLOAT);need($lat!==false&&$lng!==false&&$lat>=-90&&$lat<=90&&$lng>=-180&&$lng<=180,'Coordinate non valide');return [$lat,$lng]; }
function pinManage(array $u): void { role($u,['admin','ufficio']); }
function canViewPin(PDO $db,array $u,int $pinId): bool {
  if($u['ruolo']!=='ospite')return true;
  $q=$db->prepare('SELECT 1 FROM guest_pin_access WHERE user_id=? AND pin_id=?');$q->execute([$u['id'],$pinId]);return (bool)$q->fetchColumn();
}
function requirePinAccess(PDO $db,array $u,int $pinId): void { if(!canViewPin($db,$u,$pinId))out(404,['error'=>'Pin non trovato']); }
function activeShift(PDO $db,int $uid): bool { $q=$db->prepare('SELECT id FROM shifts WHERE user_id=? AND fine IS NULL ORDER BY id DESC LIMIT 1');$q->execute([$uid]);return (bool)$q->fetchColumn(); }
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
function audit(PDO $db,array $config,?int $uid,string $action,?string $type=null,?int $id=null,array $details=[]): void {
  $key=(string)($config['app']['audit_hash_key']??'');
  $ip=$_SERVER['REMOTE_ADDR']??'';
  $ipHash=$key!==''&&$ip!==''?hash_hmac('sha256',$ip,$key):null;
  $q=$db->prepare('INSERT INTO audit_logs(user_id,azione,tipo_oggetto,oggetto_id,dettagli,ip_hash) VALUES(?,?,?,?,?,?)');
  $q->execute([$uid,$action,$type,$id,$details?json_encode($details,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES):null,$ipHash]);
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
    $q=$pdo->prepare('SELECT id,nome,email,password_hash,ruolo,icona FROM users WHERE email=? AND attivo=1');$q->execute([$email]);$u=$q->fetch();
    if(!$u||!password_verify($pass,$u['password_hash'])){$q=$pdo->prepare('INSERT INTO login_attempts(email_hash,ip_hash) VALUES(?,?)');$q->execute([$emailHash,$ipHash]);audit($pdo,$config,null,'login_fallito',null,null,[]);out(401,['error'=>'Email o password non corretti']);}
    $q=$pdo->prepare('DELETE FROM login_attempts WHERE email_hash=? OR ip_hash=?');$q->execute([$emailHash,$ipHash]);audit($pdo,$config,(int)$u['id'],'login', 'user',(int)$u['id']);
    $raw=bin2hex(random_bytes(32));$days=max(1,min(90,(int)$config['app']['token_days']));
    $q=$pdo->prepare('INSERT INTO auth_tokens(user_id,token_hash,scade_il) VALUES(?,?,DATE_ADD(NOW(),INTERVAL ? DAY))');$q->execute([$u['id'],hash('sha256',$raw),$days]);
    unset($u['password_hash']);out(200,['token'=>$raw,'user'=>$u]);
  }
  $u=user($pdo);
  if($method==='GET'&&$path==='/me')out(200,['user'=>$u]);
  if($method==='PUT'&&$path==='/me/icon'){$b=body();$icon=iconInput($b['icona']??null);$q=$pdo->prepare('UPDATE users SET icona=? WHERE id=?');$q->execute([$icon,$u['id']]);audit($pdo,$config,(int)$u['id'],'icona_utente_modificata','user',(int)$u['id'],['icona'=>$icon]);$u['icona']=$icon;out(200,['user'=>$u]);}
  if($method==='POST'&&$path==='/logout'){preg_match('/^Bearer\s+([A-Fa-f0-9]{64})\s*$/i',authorizationHeader(),$m);$q=$pdo->prepare('DELETE FROM auth_tokens WHERE token_hash=?');$q->execute([hash('sha256',$m[1]??'')]);audit($pdo,$config,(int)$u['id'],'logout','user',(int)$u['id']);out(200,['ok'=>true]);}
  if($path==='/pins'&&$method==='GET'){
    $since=$_GET['since']??null;
    $guest=$u['ruolo']==='ospite';
    $sql='SELECT p.*,u.nome creatore FROM pins p JOIN users u ON u.id=p.creato_da'.($guest?' JOIN guest_pin_access gpa ON gpa.pin_id=p.id AND gpa.user_id=?':'').($since?' WHERE p.modificato_il>?':'').' ORDER BY p.id DESC';
    $params=[];if($guest)$params[]=$u['id'];if($since)$params[]=$since;
    $q=$pdo->prepare($sql);$q->execute($params);out(200,['items'=>$q->fetchAll()]);
  }
  if($path==='/pins'&&$method==='POST'){
    if($u['ruolo']==='operatore'&&!$config['app']['allow_operator_pin_create'])out(403,['error'=>'Creazione pin non consentita']);
    role($u,['admin','ufficio','operatore']);$b=body();$title=trim((string)($b['titolo']??''));need($title!==''&&mb_strlen($title)<=120,'Titolo non valido');[$lat,$lng]=coords($b);
    $icon=iconInput($b['icona']??'pin');$color=pinColor($b['colore']??'#dc2626');$q=$pdo->prepare("INSERT INTO pins(titolo,descrizione,lat,lng,stato,icona,colore,creato_da) VALUES(?,?,?,?,?,?,?,?)");$q->execute([$title,(string)($b['descrizione']??''),$lat,$lng,in_array($b['stato']??'attivo',['attivo','chiuso'],true)?$b['stato']:'attivo',$icon,$color,$u['id']]);$id=(int)$pdo->lastInsertId();audit($pdo,$config,(int)$u['id'],'pin_creato','pin',$id,['icona'=>$icon,'colore'=>$color]);out(201,['id'=>$id]);
  }
  if(preg_match('#^/pins/(\d+)$#',$path,$m)){
    $id=(int)$m[1];
    if($method==='GET'){
      requirePinAccess($pdo,$u,$id);
      $q=$pdo->prepare('SELECT p.*,u.nome creatore FROM pins p JOIN users u ON u.id=p.creato_da WHERE p.id=?');$q->execute([$id]);$p=$q->fetch();if(!$p)out(404,['error'=>'Pin non trovato']);
      $q=$pdo->prepare('SELECT c.id,c.testo,c.data,u.nome autore FROM pin_comments c JOIN users u ON u.id=c.user_id WHERE c.pin_id=? ORDER BY c.data');$q->execute([$id]);$comments=$q->fetchAll();
      $q=$pdo->prepare('SELECT id,didascalia,data,scattata_il FROM pin_photos WHERE pin_id=? ORDER BY data');$q->execute([$id]);out(200,['pin'=>$p,'comments'=>$comments,'photos'=>$q->fetchAll()]);
    }
    if($method==='PUT'){pinManage($u);$b=body();$title=trim((string)($b['titolo']??''));need($title!==''&&mb_strlen($title)<=120,'Titolo non valido');$state=in_array($b['stato']??'attivo',['attivo','chiuso'],true)?$b['stato']:'attivo';$icon=iconInput($b['icona']??'pin');$color=pinColor($b['colore']??'#dc2626');$q=$pdo->prepare('UPDATE pins SET titolo=?,descrizione=?,stato=?,icona=?,colore=? WHERE id=?');$q->execute([$title,(string)($b['descrizione']??''),$state,$icon,$color,$id]);audit($pdo,$config,(int)$u['id'],'pin_modificato','pin',$id,['stato'=>$state,'icona'=>$icon,'colore'=>$color]);out(200,['ok'=>true]);}
  }
  if(preg_match('#^/pins/(\d+)/move$#',$path,$m)&&$method==='PUT'){
    pinManage($u);$id=(int)$m[1];[$lat,$lng]=coords(body());$pdo->beginTransaction();$q=$pdo->prepare('SELECT lat,lng FROM pins WHERE id=? FOR UPDATE');$q->execute([$id]);$old=$q->fetch();if(!$old){$pdo->rollBack();out(404,['error'=>'Pin non trovato']);}
    $q=$pdo->prepare('UPDATE pins SET lat=?,lng=? WHERE id=?');$q->execute([$lat,$lng,$id]);$q=$pdo->prepare('INSERT INTO pin_moves(pin_id,user_id,lat_old,lng_old,lat_new,lng_new) VALUES(?,?,?,?,?,?)');$q->execute([$id,$u['id'],$old['lat'],$old['lng'],$lat,$lng]);$pdo->commit();audit($pdo,$config,(int)$u['id'],'pin_spostato','pin',$id);out(200,['ok'=>true]);
  }
  if(preg_match('#^/pins/(\d+)/comments$#',$path,$m)){
    $id=(int)$m[1];
    requirePinAccess($pdo,$u,$id);
    $check=$pdo->prepare('SELECT 1 FROM pins WHERE id=?');$check->execute([$id]);if(!$check->fetchColumn())out(404,['error'=>'Pin non trovato']);
    if($method==='GET'){$q=$pdo->prepare('SELECT c.*,u.nome autore FROM pin_comments c JOIN users u ON u.id=c.user_id WHERE c.pin_id=? ORDER BY c.data');$q->execute([$id]);out(200,['items'=>$q->fetchAll()]);}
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
  if($path==='/shift/status'&&$method==='GET')out(200,['active'=>activeShift($pdo,(int)$u['id'])]);
  if($path==='/shift/start'&&$method==='POST'){
    role($u,['admin','ufficio','operatore']);
    if(!activeShift($pdo,(int)$u['id'])){$q=$pdo->prepare('INSERT INTO shifts(user_id,inizio) VALUES(?,NOW())');$q->execute([$u['id']]);audit($pdo,$config,(int)$u['id'],'turno_iniziato','shift',(int)$pdo->lastInsertId());}out(200,['ok'=>true]);
  }
  if($path==='/shift/end'&&$method==='POST'){role($u,['admin','ufficio','operatore']);$q=$pdo->prepare('UPDATE shifts SET fine=NOW() WHERE user_id=? AND fine IS NULL');$q->execute([$u['id']]);$q=$pdo->prepare('DELETE FROM positions WHERE user_id=?');$q->execute([$u['id']]);audit($pdo,$config,(int)$u['id'],'turno_terminato','user',(int)$u['id']);out(200,['ok'=>true]);}
  if($path==='/position'&&$method==='POST'){
    role($u,['admin','ufficio','operatore']);
    need(activeShift($pdo,(int)$u['id']),'Inizia il servizio prima di inviare la posizione');$b=body();[$lat,$lng]=coords($b);$acc=isset($b['precisione'])?max(0,(float)$b['precisione']):null;
    $q=$pdo->prepare('INSERT INTO positions(user_id,lat,lng,precisione,aggiornato_il) VALUES(?,?,?,?,NOW()) ON DUPLICATE KEY UPDATE lat=VALUES(lat),lng=VALUES(lng),precisione=VALUES(precisione),aggiornato_il=NOW()');$q->execute([$u['id'],$lat,$lng,$acc]);
    $q=$pdo->prepare('INSERT INTO position_log(user_id,lat,lng,data) VALUES(?,?,?,NOW())');$q->execute([$u['id'],$lat,$lng]);out(200,['ok'=>true]);
  }
  if($path==='/positions'&&$method==='GET'){
    role($u,['admin','ufficio','operatore']);
    $q=$pdo->query("SELECT u.id user_id,u.nome,u.icona,p.lat,p.lng,p.precisione,p.aggiornato_il FROM users u LEFT JOIN positions p ON p.user_id=u.id WHERE u.attivo=1 AND EXISTS (SELECT 1 FROM shifts s WHERE s.user_id=u.id AND s.fine IS NULL) ORDER BY u.nome");out(200,['items'=>$q->fetchAll()]);
  }
  if($path==='/users'&&$method==='GET'){role($u,['admin']);$q=$pdo->query('SELECT id,nome,email,ruolo,icona,attivo,creato_il FROM users ORDER BY nome');out(200,['items'=>$q->fetchAll()]);}
  if($path==='/users/audit'&&$method==='GET'){role($u,['admin']);$limit=max(1,min(200,(int)($_GET['limit']??100)));$q=$pdo->prepare('SELECT a.id,a.user_id,u.nome utente,a.azione,a.tipo_oggetto,a.oggetto_id,a.dettagli,a.ip_hash,a.data FROM audit_logs a LEFT JOIN users u ON u.id=a.user_id ORDER BY a.id DESC LIMIT ?');$q->bindValue(1,$limit,PDO::PARAM_INT);$q->execute();out(200,['items'=>$q->fetchAll()]);}
  if(preg_match('#^/users/(\d+)/pins$#',$path,$m)&&$method==='GET'){
    role($u,['admin']);$id=(int)$m[1];$q=$pdo->prepare("SELECT id,ruolo FROM users WHERE id=?");$q->execute([$id]);$target=$q->fetch();if(!$target)out(404,['error'=>'Utente non trovato']);
    $q=$pdo->query('SELECT id,titolo,descrizione,lat,lng,stato,icona,colore FROM pins ORDER BY titolo');$items=$q->fetchAll();
    $q=$pdo->prepare('SELECT pin_id FROM guest_pin_access WHERE user_id=?');$q->execute([$id]);$allowed=array_map('intval',$q->fetchAll(PDO::FETCH_COLUMN));out(200,['items'=>$items,'allowed'=>$allowed,'ruolo'=>$target['ruolo']]);
  }
  if(preg_match('#^/users/(\d+)/pins$#',$path,$m)&&$method==='PUT'){
    role($u,['admin']);$id=(int)$m[1];$q=$pdo->prepare("SELECT ruolo FROM users WHERE id=?");$q->execute([$id]);$targetRole=$q->fetchColumn();if($targetRole===false)out(404,['error'=>'Utente non trovato']);need($targetRole==='ospite','I permessi pin si applicano solo agli ospiti');$b=body();$ids=$b['pin_ids']??[];need(is_array($ids)&&count($ids)<=500,'Elenco pin non valido');$ids=array_values(array_unique(array_filter(array_map('intval',$ids),fn($v)=>$v>0)));$pdo->beginTransaction();$q=$pdo->prepare('DELETE FROM guest_pin_access WHERE user_id=?');$q->execute([$id]);$ins=$pdo->prepare('INSERT INTO guest_pin_access(user_id,pin_id) SELECT ?,id FROM pins WHERE id=?');foreach($ids as $pinId)$ins->execute([$id,$pinId]);$pdo->commit();audit($pdo,$config,(int)$u['id'],'permessi_pin_ospite_modificati','user',$id,['pin_ids'=>$ids]);out(200,['ok'=>true,'allowed'=>$ids]);
  }
  if($path==='/users'&&$method==='POST'){role($u,['admin']);$b=body();$email=filter_var($b['email']??'',FILTER_VALIDATE_EMAIL);$name=trim((string)($b['nome']??''));$pass=(string)($b['password']??'');$r=$b['ruolo']??'operatore';need($email&&$name!==''&&strlen($pass)>=12&&in_array($r,['admin','ufficio','operatore','ospite'],true),'Dati utente non validi (password minima 12 caratteri)');$q=$pdo->prepare('INSERT INTO users(nome,email,password_hash,ruolo) VALUES(?,?,?,?)');$q->execute([$name,$email,password_hash($pass,PASSWORD_DEFAULT),$r]);$id=(int)$pdo->lastInsertId();audit($pdo,$config,(int)$u['id'],'utente_creato','user',$id,['ruolo'=>$r]);out(201,['id'=>$id]);}
  if(preg_match('#^/users/(\d+)/password$#',$path,$m)&&$method==='PUT'){role($u,['admin']);$id=(int)$m[1];$pass=(string)(body()['password']??'');need(strlen($pass)>=12,'Password minima 12 caratteri');$q=$pdo->prepare('UPDATE users SET password_hash=? WHERE id=?');$q->execute([password_hash($pass,PASSWORD_DEFAULT),$id]);if(!$q->rowCount()){$exists=$pdo->prepare('SELECT 1 FROM users WHERE id=?');$exists->execute([$id]);if(!$exists->fetchColumn())out(404,['error'=>'Utente non trovato']);}$q=$pdo->prepare('DELETE FROM auth_tokens WHERE user_id=?');$q->execute([$id]);audit($pdo,$config,(int)$u['id'],'password_reimpostata','user',$id);out(200,['ok'=>true]);}
  if(preg_match('#^/users/(\d+)$#',$path,$m)&&$method==='PUT'){role($u,['admin']);$id=(int)$m[1];$b=body();$r=$b['ruolo']??'operatore';need(in_array($r,['admin','ufficio','operatore','ospite'],true),'Ruolo non valido');$active=!empty($b['attivo'])?1:0;if($id===(int)$u['id']&&(!$active||$r!=='admin'))out(422,['error'=>'Non puoi disattivare o declassare il tuo account']);$q=$pdo->prepare('UPDATE users SET ruolo=?,attivo=? WHERE id=?');$q->execute([$r,$active,$id]);if(!$q->rowCount()){$exists=$pdo->prepare('SELECT 1 FROM users WHERE id=?');$exists->execute([$id]);if(!$exists->fetchColumn())out(404,['error'=>'Utente non trovato']);}$q=$pdo->prepare('DELETE FROM auth_tokens WHERE user_id=?');$q->execute([$id]);audit($pdo,$config,(int)$u['id'],'utente_modificato','user',$id,['ruolo'=>$r,'attivo'=>$active]);out(200,['ok'=>true]);}
  out(404,['error'=>'Endpoint non trovato']);
} catch(Throwable $e) {
  error_log('[osservazione-api] '.$e->getMessage());
  out(500,['error'=>'Errore interno del server']);
}

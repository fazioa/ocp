# Installazione su Aruba – sottodominio

## A. Preparazione hosting
È preferibile creare il sottodominio `ocp.tuodominio.it` (sostituire `tuodominio.it` con il dominio reale) e associare la cartella dell'app come sua document root. La versione supporta anche l'installazione in una sottocartella come `https://www.tuodominio.it/ocp/`.
1. Dal pannello Aruba creare il sottodominio `ocp` e associarlo alla cartella dedicata, se si sceglie la modalità sottodominio.
2. Attivare/verificare il certificato SSL. L'app forza HTTPS.
3. Verificare che il piano supporti PHP 8.1 o superiore, MySQL/MariaDB e le estensioni PDO MySQL, GD e fileinfo.
4. Creare database e utente MySQL dal pannello Aruba. Annotare host, nome database, utente e password.

## B. Database
1. Aprire phpMyAdmin dal pannello Aruba.
2. Selezionare il database appena creato.
3. Importare `database/install.sql`.
4. Verificare che le tabelle siano state create.

## C. Configurazione privata
1. Creare la cartella `config` come sorella della cartella dell'app. Esempio: se i file pubblici dell'app sono in `/web/tuodominio/home/ocp/`, creare `/web/tuodominio/home/config/`. L'API e lo script bootstrap cercano `../config/config.php` rispetto alla cartella dell'app.
2. Caricare lì `config/config.example.php` rinominandolo `config.php`. Non mettere `config.php` dentro `ocp/`.
3. Se la cartella `config` ricade comunque nella document root del sito principale, inserirvi un file `.htaccess` con `Require all denied` e verificare che `https://www.tuodominio.it/config/config.php` restituisca 403. PHP potrà continuare a includere il file dal filesystem.
4. Modificare tutti i valori `CAMBIA_...`, in particolare DB, URL e `PHOTO_STORAGE`.
5. Impostare anche `audit_hash_key` con almeno 32 caratteri casuali e unici. Creare `PHOTO_STORAGE` come cartella scrivibile dall'utente PHP.
6. Non collocare mai la cartella foto dentro la document root.

Se Aruba non consente una cartella sorella a `public_html`, usare una cartella protetta con regole Apache `Require all denied` e verificare dall'esterno che l'accesso diretto restituisca 403. La soluzione fuori web root resta preferibile.

## D. Pubblicazione
1. Caricare **il contenuto** della cartella `public/` nella document root dell'app. In modalità sottocartella, caricarlo in `/ocp/` e aprire `https://www.tuodominio.it/ocp/`.
2. Copiare `public/.htaccess` e verificare che Apache applichi `mod_rewrite`.
3. Modificare `config/config.php`: `app.base_url` deve essere `https://ocp.tuodominio.it` oppure `https://www.tuodominio.it/ocp`, secondo la modalità scelta.
4. Modificare `public/assets/config.js` solo se si desidera abilitare il livello satellite.
5. Aprire l'URL configurato. La prima pagina deve mostrare il login.

## E. Creazione del primo admin
Creare temporaneamente un file `create-admin-once.php` nella document root con il seguente contenuto, modificando i dati. Aprirlo una sola volta via HTTPS e **cancellarlo immediatamente**.

```php
<?php
require '/PERCORSO/PRIVATO/config.php';
$pdo = new PDO(
  'mysql:host='.$config['db']['host'].';dbname='.$config['db']['name'].';charset=utf8mb4',
  $config['db']['user'], $config['db']['pass'],
  [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]
);
$name='Amministratore';
$email='INSERISCI_EMAIL_ADMIN';
$password='INSERISCI_PASSWORD_LUNGA_CASUALE';
$stmt=$pdo->prepare("INSERT INTO users(nome,email,password_hash,ruolo) VALUES(?,?,?,'admin')");
$stmt->execute([$name,$email,password_hash($password,PASSWORD_DEFAULT)]);
echo 'Admin creato. Cancellare subito questo file.';
```

## F. Verifiche iniziali
- login e logout; verificare che dopo 8 tentativi falliti nella finestra di 15 minuti il server risponda `429` (valori configurabili);
- apertura della pagina login e richiesta `POST .../api/login` sotto il corretto prefisso (ad esempio `/ocp/api/login` in modalità sottocartella);
- creazione/disattivazione utente, reimpostazione password e revoca dei token;
- consultazione audit da `GET /api/users/audit` con ruolo admin;
- creazione pin da utente ufficio/admin;
- commento e caricamento foto;
- spostamento pin solo in modalità modifica e verifica dello storico;
- inizio/fine turno e invio GPS;
- verifica che `GET /api/photos/{id}` senza token sia negato;
- installazione PWA dalla funzione del browser;
- test su rete mobile e Wi-Fi.

## G. Cron e conservazione
La retention è configurabile da interfaccia admin (`Gestione utenti > Retention`, salvata in `app_settings` dopo aver eseguito `database/upgrade-v1.5.sql`) oppure in `config/config.php` (`retention.*`). Quando `Esecuzione automatica periodica attiva` è abilitata e i giorni configurati sono `> 0`, l'API esegue automaticamente la pulizia in modo periodico (per default al massimo ogni 60 minuti). È inoltre disponibile la pulizia manuale da interfaccia, lo script CLI `scripts/retention.php` per cron di sistema e l'endpoint protetto `POST /api/cron/retention` (header `X-Cron-Token` configurato in `retention.cron_token` con almeno 32 caratteri). Non impostare un periodo arbitrario: deve essere deciso e documentato dal titolare del trattamento.

## Diagnostica
- `500`: controllare error log PHP e percorso `config.php`.
- `404` API: verificare `.htaccess`, `mod_rewrite` e document root.
- errore DB: verificare host MySQL (non sempre coincide con `localhost`).
- GPS non disponibile: HTTPS obbligatorio e permesso posizione concesso al browser.
- dopo un aggiornamento, ricaricare la pagina senza cache; la PWA aggiorna la shell e usa uno scope relativo alla cartella di installazione.

## Aggiornamento da una installazione precedente
Le tabelle `login_attempts` e `audit_logs` sono necessarie per il rate limit e l'audit. Su un database già creato, eseguire solo i due `CREATE TABLE` corrispondenti in `database/install.sql` tramite phpMyAdmin prima di pubblicare la nuova API. Conservare prima un backup del database.

Per aggiornare un database già alla versione 1.3, fare prima un backup ed eseguire una sola volta `database/upgrade-v1.4.sql`. La migrazione aggiunge il ruolo `ospite` e la tabella dei pin assegnati. In Gestione utenti, creando un ospite, si apre la schermata per assegnare i pin; l'ospite vede esclusivamente quelli assegnati e li può consultare in sola lettura. I permessi si possono riaprire dal pulsante “Pin visibili”.

Per aggiornare un database dalla versione 1.4 alla 1.5, fare prima un backup ed eseguire una sola volta `database/upgrade-v1.5.sql`: abilita la cancellazione degli utenti preservando pin, foto, commenti e spostamenti storici, aggiunge l'indice `idx_position_log_data` e crea la tabella `app_settings` per la retention configurabile da interfaccia.

Per aggiornare alla versione 1.8, fare prima un backup ed eseguire una sola volta `database/upgrade-v1.8.sql`: aggiunge velocità e direzione GPS a `positions` e `position_log`. La mappa mostra poi freccia di direzione sulla circonferenza dell'icona, velocità, stop sfumato da fermo e briciole delle ultime posizioni in movimento (100 per utente di default), configurabili da **Amministrazione > Mappa**. Senza la migrazione l'app continua a funzionare calcolando velocità e direzione dallo storico posizioni, ma non conserva i valori GPS istantanei.

Per aggiornare alla versione 1.9, fare prima un backup ed eseguire una sola volta `database/upgrade-v1.9.sql`: crea la tabella `investigations` e la colonna `pins.investigation_id` se mancano, crea l'indagine iniziale **Wingless** se non esiste ancora nessuna indagine e assegna i pin senza indagine alla prima indagine esistente. Su un database dove indagini e colonna esistono già (produzione Wingless) la migrazione non ricrea nulla. L'API 1.9 rende comunque lo schema compatibile in modo dinamico anche senza migrazione, ma eseguirla è consigliato. Da **Menu > Indagini** (admin/ufficio) si aprono, rinominano ed eliminano le indagini e si esporta il report CSV/PDF dell'indagine corrente; da **Amministrazione > Audit e backup** si consulta il registro audit e si scarica il backup completo (ZIP con dump SQL e foto, richiede l'estensione PHP ZipArchive).

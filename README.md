# OCP – PWA per servizi sul campo

Versione 1.9.1 – PHP 8.x + MySQL/MariaDB + PWA Leaflet.

## Struttura

- `public/`: documenti pubblici del sottodominio (PWA e API).
- `config/config.example.php`: configurazione da copiare fuori dalla web root.
- `database/install.sql`: schema MySQL.
- `database/upgrade-v1.4.sql`: migrazione per ospiti e accesso ai pin.
- `database/upgrade-v1.5.sql`: migrazione per eliminazione utenti con storico e tabella `app_settings` per la retention.
- `database/upgrade-v1.8.sql`: migrazione per velocità/direzione GPS e traccia a briciole degli utenti in servizio.
- `database/upgrade-v1.9.sql`: migrazione per le indagini (tabella `investigations`, `pins.investigation_id`, indagine iniziale Wingless).
- `scripts/retention.php`: script CLI opzionale per eseguire la pulizia retention da cron.
- `docs/DECISIONI.md`: decisioni e limiti noti.
- `docs/INSTALL-ARUBA.md`: installazione senza SSH/Composer.
- `public/api/index.php`: API REST JSON.
- `public/assets/`: interfaccia PWA.

L'app può essere pubblicata sia alla radice di un sottodominio (per esempio `https://ocp.dominio.it/`) sia sotto una sottocartella (`https://www.dominio.it/ocp/`). In entrambi i casi caricare il contenuto di `public/` nella cartella web dell'app. Il client e l'API ricavano automaticamente il prefisso dell'installazione.

## Sviluppo con Visual Studio 2026 Community

Aprire la cartella `ocp` con **File > Apri > Cartella**. Non serve una soluzione `.sln`: il progetto è una PWA con backend PHP, non un'applicazione .NET. È possibile aggiungere estensioni PHP/JavaScript, usare il terminale integrato e configurare un server PHP locale.

Per test locale: PHP 8.1+ con estensioni PDO MySQL, fileinfo, GD e mbstring; MySQL/MariaDB. Configurare il virtual host affinché punti a `public/`, oppure usare un ambiente locale PHP/MySQL.

## Prima installazione

1. Creare un database MySQL e un utente dedicato dal pannello Aruba.
2. Importare `database/install.sql` con phpMyAdmin.
3. Copiare `config/config.example.php` in `config/config.php`, fuori da `public_html`, e inserire credenziali e URL.
4. Caricare il contenuto di `public/` nella document root del sottodominio.
5. Creare una cartella privata per le foto, fuori dalla document root, scrivibile da PHP.
6. Modificare `config/config.php` indicando il percorso assoluto della cartella foto.
7. Accedere al sottodominio e creare il primo utente admin con lo script una tantum descritto in `docs/INSTALL-ARUBA.md`.
8. Eliminare lo script di bootstrap admin dopo averlo eseguito.

**Non caricare mai `config.php`, le foto private o dump del database dentro la cartella pubblica.**

## API

Base URL: `https://sottodominio.dominio.it/api`

Autenticazione: `Authorization: Bearer <token>`. Il token in chiaro viene mostrato solo al login; nel database è conservato il suo SHA-256.

Principali rotte:
- `POST /login`, `POST /logout`
- `GET/POST /pins`, `GET/PUT /pins/{id}`, `PUT /pins/{id}/move`
- `GET /pins/{id}/comments`, `POST /pins/{id}/comments`
- `POST /pins/{id}/photos`, `GET /photos/{id}`
- `POST /shift/start`, `POST /shift/end`, `POST /position`, `GET /positions`
- `GET/POST/PUT/DELETE /users` e `PUT /users/{id}/password` (admin)
- `GET/PUT /users/{id}/pins` (admin, assegnazione dei pin visibili a un ospite)
- `GET /users/audit` (admin, fino a 200 eventi con filtri `azione`, `user_id`, `q`)
- `GET/PUT /maintenance/retention`, `POST /maintenance/retention/run` (admin, configurazione ed esecuzione pulizia)
- `GET/PUT /maintenance/telegram`, `POST /maintenance/telegram/test` (admin, configurazione bot Telegram audit)
- `GET/PUT /maintenance/map` (admin, freccia di direzione, velocità e briciole degli utenti in servizio)
- `GET/POST /investigations`, `PUT/DELETE /investigations/{id}`, `POST /investigations/{id}/open` (indagini; gestione admin/ufficio, indagine corrente visibile a tutti)
- `GET /export/report?format=csv|pdf` (admin/ufficio, report pin/commenti/foto dell'indagine corrente, senza percorsi)
- `GET /maintenance/audit?limit=&offset=&q=` (admin, registro audit paginato, fino a 500 righe)
- `GET /maintenance/backup` (admin, ZIP con dump SQL completo e foto; richiede ZipArchive)
- `GET /geocode/search`, `GET /geocode/reverse` (ricerca e reverse geocoding indirizzi via Nominatim)
- `POST /cron/retention` (opzionale con header `X-Cron-Token` configurato)

Il login limita i tentativi per IP e indirizzo email (valori in `config.php`), con un intervallo massimo di 15 minuti per default. Il database deve includere le tabelle `login_attempts` e `audit_logs`. Le sessioni vengono revocate quando un amministratore modifica un account o reimposta la password. Configurare `app.audit_hash_key` con una chiave casuale segreta di almeno 32 caratteri.

L'API recupera il bearer token anche da `HTTP_AUTHORIZATION` e `REDIRECT_HTTP_AUTHORIZATION`; `.htaccess` inoltra l'header per hosting Apache/PHP-FPM.

## Importante prima dell'uso reale

Questa è una base applicativa funzionante da collaudare e completare nel contesto reale. Prima di trattare dati operativi o personali:
- eseguire test di sicurezza, autorizzazioni e concorrenza;
- l'interfaccia admin consente gestione utenti (creazione, modifica, disabilitazione/riattivazione, eliminazione), reset password, assegnazione pin agli ospiti, consultazione del registro audit con filtri, gestione della retention automatica e configurazione della mappa (direzione, velocità e briciole, predefinite a 100 posizioni in movimento per utente); configurare i periodi di conservazione approvati prima dell'uso reale;
- definire e implementare autenticazione a due fattori e durata sessioni prima dell'uso reale;
- definire informativa, base giuridica, tempi di conservazione, procedure di cancellazione e ruoli;
- verificare con il consulente del lavoro/legale gli adempimenti dell'art. 4 L. 300/1970 e GDPR;
- verificare i termini del provider cartografico satellite;
- collaudare il GPS in background su ogni modello di telefono: una PWA non garantisce tracking continuo a schermo spento.

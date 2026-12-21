# Decisioni tecniche

1. **Client PWA**: HTML/CSS/JavaScript e Leaflet, come richiesto. È installabile da browser; la pagina di accesso (`public/index.html`) contiene solo splash screen e login, mentre la mappa operativa e i pannelli applicativi risiedono in `public/app.html`.
2. **Backend PHP senza framework**: riduce dipendenze e consente deploy FTP/File Manager su hosting condiviso Aruba senza SSH/Composer.
3. **Database MySQL/MariaDB**: schema coerente con il modello fornito; coordinate DECIMAL(9,6).
4. **Aggiornamenti**: polling HTTP ogni 8 secondi. Il parametro `since` è previsto per i pin; posizioni aggiornate tramite snapshot periodico. Non sono usati WebSocket.
5. **Autenticazione**: bearer token casuale, conservato nel DB solo come hash SHA-256; scadenza configurabile.
6. **Foto**: archivio fuori dalla web root e consegna tramite endpoint autenticato. Le immagini vengono ricodificate con GD quando possibile per rimuovere i metadati incorporati.
7. **Mappa**: OpenStreetMap per strada. Satellite configurabile in `public/assets/config.js`; Esri World Imagery è disabilitato di default e soggetto ai termini del provider.
8. **Permessi**: admin e ufficio possono creare/modificare/spostare/chiudere pin; operatore può consultare, commentare e caricare foto. Creazione pin operatori disabilitata di default.
9. **Spostamento pin**: bloccato di default nel client e ricontrollato dal server; conferma esplicita e registrazione in `pin_moves`.
10. **Posizione**: invio solo con turno attivo; il pulsante fine turno chiude il turno. La PWA necessita pagina aperta e condizioni compatibili per mantenere il GPS.
11. **Primo admin**: creato con script temporaneo manuale e poi lo script va cancellato.
12. **Framework .NET**: non utilizzato. Visual Studio 2026 Community è l'IDE; non occorre una `.sln` perché il target è web/PHP.
13. **Mobile**: `mobile/` contiene un wrapper Capacitor che integra `@capacitor-community/background-geolocation`. Le autorizzazioni native per Android/iOS e la firma dell'app vanno configurate e provate sui dispositivi reali; la PWA non garantisce il GPS in background.
14. **Privacy**: il log posizioni è predisposto e la retention automatica è configurabile da interfaccia (`Gestione utenti > Retention`), tramite `config/config.php` o con `scripts/retention.php` / `POST /api/cron/retention`. Impostare i giorni di conservazione solo in base al periodo approvato e completare gli adempimenti applicabili prima di attivare il tracciamento.

15. **Ospiti**: ruolo in sola lettura con autorizzazione per singolo pin, controllata sia nelle liste sia nei dettagli, commenti e foto. L'admin gestisce le autorizzazioni da mappa, lista e ricerca testuale; il passaggio sul nome attenua i pin non autorizzati.
16. **Direzione, velocità e briciole**: le icone degli utenti in servizio mostrano una freccia sulla circonferenza nella direzione di spostamento, la velocità in km/h e uno stop semitrasparente sopra l'icona quando l'utente è fermo. Solo i tratti in movimento lasciano briciole, fino a 100 posizioni per utente di default; numero, distanza minima, dimensione, opacità e soglia di fermo sono configurabili da **Amministrazione > Mappa**. Velocità e direzione usano i dati GPS quando disponibili e sono verificate/calcolate dalle posizioni successive.
17. **Stato della consegna**: include accesso separato in `index.html`, mappa operativa in `app.html`, ricerca e reverse geocoding degli indirizzi tramite Nominatim, notifiche in-app/browser su aggiunta e modifica pin, bot Telegram configurabile per eventi di audit, gestione completa utenti, consultazione audit con filtri, icone e colori dei pin, foto protette con data di scatto, turni, posizioni e retention automatica. Prima della produzione restano da configurare i giorni di retention approvati, l'eventuale 2FA e gli adempimenti legali/privacy.

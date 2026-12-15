# Wrapper mobile Osservazione

Il wrapper Capacitor abilita il plugin `@capacitor-community/background-geolocation` su Android e iOS. In Android viene mostrata una notifica persistente durante la condivisione; iOS mostra l'indicatore di localizzazione di sistema. Le autorizzazioni e le politiche di risparmio energetico possono comunque limitare gli aggiornamenti.

## Android

1. Installare Node.js LTS, Android Studio e l'SDK Android.
2. Da questa cartella eseguire `npm install`.
3. Eseguire `npm run cap:add:android` per generare il progetto Android la prima volta.
4. Aggiungere `android.useLegacyBridge=true` al file `android/gradle.properties` generato.
5. Aprire con `npm run cap:open:android`, impostare firma e identificativo di pubblicazione, quindi compilare e installare su un dispositivo reale.
6. Concedere la posizione precisa e “Consenti sempre” quando richiesto; consentire le notifiche su Android 13 e successivi.

## iPhone

1. Su un Mac con Xcode installare Node.js LTS ed eseguire `npm install`.
2. Eseguire `npm run cap:add:ios` per generare il progetto iOS.
3. In Xcode aggiungere in Info.plist `NSLocationWhenInUseUsageDescription` e `NSLocationAlwaysAndWhenInUseUsageDescription`, con testi chiari sul servizio, e abilitare `UIBackgroundModes` con il valore `location`.
4. Abilitare in Signing & Capabilities la modalità Background Modes / Location updates, impostare Team e firma, quindi installare su iPhone reale.
5. Concedere “Sempre” per la posizione e verificare il flusso con l'app in background e schermo spento.

Per un endpoint diverso da `https://www.xorse.it/ocp/api`, impostare `OBSERVAZIONE_API_BASE` prima di eseguire `npm run build` o `npm run cap:sync`.

La compilazione iOS, la firma e le prove su dispositivi fisici richiedono un Mac e account di firma Apple; questa cartella da sola non produce un'app installabile. I browser PWA continuano a usare la geolocalizzazione in primo piano e non garantiscono aggiornamenti a pagina sospesa.

-- Aggiornamento OCP 1.7 -> 1.8
-- Eseguire una sola volta, dopo un backup, su un database gia' alla 1.5 o successiva.
-- Aggiunge velocita' e direzione GPS alle posizioni correnti e allo storico.
-- Le briciole usano lo storico position_log gia' esistente e le impostazioni
-- vengono salvate in app_settings dal pannello Amministrazione > Mappa.

ALTER TABLE positions
  ADD COLUMN velocita_ms FLOAT NULL AFTER precisione,
  ADD COLUMN direzione_gradi FLOAT NULL AFTER velocita_ms;

ALTER TABLE position_log
  ADD COLUMN velocita_ms FLOAT NULL AFTER lng,
  ADD COLUMN direzione_gradi FLOAT NULL AFTER velocita_ms,
  ADD INDEX idx_position_log_user_data_id (user_id, data, id);

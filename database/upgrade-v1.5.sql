-- Eseguire una sola volta su un database con lo schema v1.4 (fare prima un backup).
-- Consente la cancellazione degli utenti preservando i contenuti storici sui pin
-- e aggiunge la tabella app_settings per la configurazione della retention da interfaccia.
-- Nota: i nomi dei vincoli (*_ibfk_*) corrispondono a quelli generati da database/install.sql.

ALTER TABLE pins
  DROP FOREIGN KEY pins_ibfk_1;
ALTER TABLE pins
  MODIFY COLUMN creato_da INT NULL,
  ADD CONSTRAINT fk_pins_creato_da FOREIGN KEY (creato_da) REFERENCES users(id) ON DELETE SET NULL;

ALTER TABLE pin_photos
  DROP FOREIGN KEY pin_photos_ibfk_2;
ALTER TABLE pin_photos
  MODIFY COLUMN caricata_da INT NULL,
  ADD CONSTRAINT fk_pin_photos_caricata_da FOREIGN KEY (caricata_da) REFERENCES users(id) ON DELETE SET NULL;

ALTER TABLE pin_comments
  DROP FOREIGN KEY pin_comments_ibfk_2;
ALTER TABLE pin_comments
  MODIFY COLUMN user_id INT NULL,
  ADD CONSTRAINT fk_pin_comments_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL;

ALTER TABLE pin_moves
  DROP FOREIGN KEY pin_moves_ibfk_2;
ALTER TABLE pin_moves
  MODIFY COLUMN user_id INT NULL,
  ADD CONSTRAINT fk_pin_moves_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL;

ALTER TABLE shifts
  DROP FOREIGN KEY shifts_ibfk_1;
ALTER TABLE shifts
  ADD CONSTRAINT fk_shifts_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE;

ALTER TABLE position_log
  ADD INDEX idx_position_log_data (data);

CREATE TABLE IF NOT EXISTS app_settings (
  chiave VARCHAR(64) PRIMARY KEY,
  valore TEXT NULL,
  aggiornato_il DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

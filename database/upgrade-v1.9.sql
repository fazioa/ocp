-- OCP 1.9 - Eseguire una sola volta, dopo backup.
-- Indagini: tabella investigations, pins.investigation_id, indagine iniziale
-- Wingless. Idempotente: su un database di produzione dove investigations e
-- pins.investigation_id esistono gia' non ricrea ne' rinomina nulla; si limita
-- ad assegnare i pin senza indagine alla prima indagine esistente.
-- Nota: l'API 1.9 rende comunque lo schema compatibile in modo dinamico anche
-- senza questa migrazione; eseguirla resta consigliato per allineare il DB.

CREATE TABLE IF NOT EXISTS investigations (
 id INT AUTO_INCREMENT PRIMARY KEY,
 nome VARCHAR(120) NOT NULL,
 creato_il DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS app_settings (
 chiave VARCHAR(64) PRIMARY KEY,
 valore TEXT NULL,
 aggiornato_il DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

DELIMITER //
CREATE PROCEDURE ocp_upgrade_v19()
BEGIN
  -- Colonna nome se la tabella investigations preesistente non ne ha una nota.
  IF NOT EXISTS (
    SELECT 1 FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'investigations'
      AND COLUMN_NAME IN ('nome','titolo','name','descrizione')
  ) THEN
    ALTER TABLE investigations ADD COLUMN nome VARCHAR(120) NOT NULL DEFAULT '';
  END IF;

  -- pins.investigation_id se manca (nullable, con indice e FK se possibile).
  IF NOT EXISTS (
    SELECT 1 FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'pins'
      AND COLUMN_NAME = 'investigation_id'
  ) THEN
    ALTER TABLE pins ADD COLUMN investigation_id INT NULL,
      ADD INDEX idx_pins_investigation (investigation_id);
    BEGIN
      DECLARE CONTINUE HANDLER FOR SQLEXCEPTION BEGIN END;
      ALTER TABLE pins ADD CONSTRAINT fk_pins_investigation
        FOREIGN KEY (investigation_id) REFERENCES investigations(id) ON DELETE CASCADE;
    END;
  END IF;

  -- Indagine iniziale Wingless solo se non esiste ancora nessuna indagine
  -- e la funzione non e' mai stata inizializzata.
  IF (SELECT COUNT(*) FROM investigations) = 0
     AND (NOT EXISTS (SELECT 1 FROM app_settings WHERE chiave = 'investigations_initialized')
          OR EXISTS (SELECT 1 FROM pins WHERE investigation_id IS NULL)) THEN
    -- Inserimento compatibile con eventuali colonne nome alternative: se la
    -- tabella preesistente usa un altro nome colonna, l'API crea Wingless.
    IF EXISTS (
      SELECT 1 FROM information_schema.COLUMNS
      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'investigations'
        AND COLUMN_NAME = 'nome'
    ) THEN
      INSERT INTO investigations (nome) VALUES ('Wingless');
    END IF;
  END IF;

  IF (SELECT COUNT(*) FROM investigations) > 0 THEN
    INSERT INTO app_settings (chiave, valore) VALUES ('investigations_initialized', '1')
      ON DUPLICATE KEY UPDATE valore = '1';
    -- Indagine corrente: se manca o non e' valida la imposta l'API alla
    -- prima chiamata, preferendo l'indagine Wingless se esiste.
    -- Pin legacy senza indagine alla prima indagine esistente.
    UPDATE pins SET investigation_id = (SELECT MIN(id) FROM investigations)
      WHERE investigation_id IS NULL;
  END IF;
END//
DELIMITER ;

CALL ocp_upgrade_v19();
DROP PROCEDURE ocp_upgrade_v19;

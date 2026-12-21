-- OCP 1.8.2 - Eseguire una sola volta, dopo backup, solo se la tabella pins
-- contiene la colonna investigation_id obbligatoria (NOT NULL senza default)
-- che impediva l'inserimento dei pin con errore 1364.
-- Rende la colonna nullable preservandone il tipo attuale.
-- Il codice 1.8.2 funziona anche senza questa migrazione: se la colonna e'
-- obbligatoria, assegna al nuovo pin la prima investigation esistente.

DELIMITER //
CREATE PROCEDURE ocp_fix_investigation_id()
BEGIN
  DECLARE col_type VARCHAR(255) DEFAULT NULL;
  SELECT COLUMN_TYPE INTO col_type
  FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'pins' AND COLUMN_NAME = 'investigation_id';
  IF col_type IS NOT NULL THEN
    SET @sql = CONCAT('ALTER TABLE pins MODIFY COLUMN investigation_id ', col_type, ' NULL');
    PREPARE stmt FROM @sql;
    EXECUTE stmt;
    DEALLOCATE PREPARE stmt;
  END IF;
END//
DELIMITER ;

CALL ocp_fix_investigation_id();
DROP PROCEDURE ocp_fix_investigation_id;

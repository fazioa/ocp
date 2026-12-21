-- OCP 1.8.4 - Eseguire una sola volta, dopo backup.
-- Aggiunge il colore personale dell'utente (indicatore e briciole sulla mappa),
-- configurabile da Menu > Parametri utente.

DELIMITER //
CREATE PROCEDURE ocp_add_user_color()
BEGIN
  IF NOT EXISTS (
    SELECT 1 FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'colore'
  ) THEN
    ALTER TABLE users ADD COLUMN colore CHAR(7) NOT NULL DEFAULT '#2563eb';
  END IF;
END//
DELIMITER ;

CALL ocp_add_user_color();
DROP PROCEDURE ocp_add_user_color;

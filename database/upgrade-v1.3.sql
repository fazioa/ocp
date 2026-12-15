-- Eseguire una sola volta su un database creato con una versione precedente.
ALTER TABLE users
  ADD COLUMN icona VARCHAR(32) NOT NULL DEFAULT 'user';

ALTER TABLE pins
  ADD COLUMN icona VARCHAR(32) NOT NULL DEFAULT 'pin',
  ADD COLUMN colore CHAR(7) NOT NULL DEFAULT '#dc2626';

ALTER TABLE pin_photos
  ADD COLUMN scattata_il DATETIME NULL;

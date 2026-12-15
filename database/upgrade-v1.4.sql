-- Eseguire una sola volta su un database con lo schema v1.3.
ALTER TABLE users
  MODIFY COLUMN ruolo ENUM('admin','ufficio','operatore','ospite') NOT NULL DEFAULT 'operatore';

CREATE TABLE guest_pin_access (
 user_id INT NOT NULL,
 pin_id INT NOT NULL,
 PRIMARY KEY(user_id,pin_id),
 FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
 FOREIGN KEY (pin_id) REFERENCES pins(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

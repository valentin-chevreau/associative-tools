-- Mailing : listes de diffusion personnalisées.
-- Une liste personnalisée est créée à la main (nom + description) ; ses membres sont stockés dans
-- mailing_manual_contacts avec list_key = 'list_<id>'. Idempotent.

CREATE TABLE IF NOT EXISTS mailing_custom_lists (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  label VARCHAR(80) NOT NULL,
  description VARCHAR(190) NOT NULL DEFAULT '',
  created_by INT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

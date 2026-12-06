-- Fiche contact commune à toutes les listes : une personne = une adresse, avec son nom et son téléphone.
-- Les appartenances aux listes restent dans mailing_manual_contacts (ajouts) et mailing_exclusions (retraits).
-- Idempotent.
CREATE TABLE IF NOT EXISTS mailing_contacts (
  email VARCHAR(190) NOT NULL PRIMARY KEY,
  name VARCHAR(190) NOT NULL DEFAULT '',
  phone VARCHAR(30) NOT NULL DEFAULT '',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO mailing_contacts (email, name)
SELECT email, MAX(name) FROM mailing_manual_contacts GROUP BY email;

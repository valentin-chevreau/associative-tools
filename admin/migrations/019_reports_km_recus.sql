-- Rapports : suivi des reçus fiscaux émis pour les abandons de frais des bénévoles. Idempotent.
CREATE TABLE IF NOT EXISTS volunteer_km_receipts (
  year         SMALLINT UNSIGNED NOT NULL,
  volunteer_id INT UNSIGNED NOT NULL,
  issued_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (year, volunteer_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Rapports : barème kilométrique forfaitaire des présences bénévoles. Idempotent.
--  * volunteer_km_bareme : kilomètres forfaitaires comptés pour une présence, par type d'événement.
--  * volunteer_km_rate   : tarif en euros du kilomètre, par année.
CREATE TABLE IF NOT EXISTS volunteer_km_bareme (
  event_type VARCHAR(64) NOT NULL PRIMARY KEY,
  km         DECIMAL(6,1) NOT NULL DEFAULT 0,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS volunteer_km_rate (
  year       SMALLINT UNSIGNED NOT NULL PRIMARY KEY,
  eur_per_km DECIMAL(6,3) NOT NULL DEFAULT 0,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

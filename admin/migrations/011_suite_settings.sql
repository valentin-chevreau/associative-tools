-- Réglages généraux de la suite (clé / valeur), modifiables depuis l'interface.
-- Premier usage : identité de l'association (Administration → Association) : nom, RNA, SIRET, adresse…
-- utilisée par les reçus fiscaux et le CMR. Idempotent.
--   Pas de ligne pour une clé -> repli sur la variable ORG_* correspondante du .env (s'il existe)
--   Ligne présente           -> la valeur de l'application l'emporte (même vide)
CREATE TABLE IF NOT EXISTS suite_settings (
  name       VARCHAR(64) NOT NULL PRIMARY KEY,
  value      TEXT NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  updated_by VARCHAR(120) NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

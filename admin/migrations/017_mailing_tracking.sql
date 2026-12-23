-- Mailing : suivi des ouvertures et des clics des newsletters. Idempotent.
--  * mailing_recipients : première / dernière ouverture, nombre d'ouvertures, premier clic, nombre de clics (par destinataire)
--  * mailing_tracking_links : les liens des newsletters passent par mailing/c.php?t=<jeton>&l=<id> ; l'adresse réelle est
--    stockée ici (jamais dans l'URL), ce qui évite toute redirection vers un lien quelconque.
SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mailing_recipients' AND COLUMN_NAME = 'opened_at');
SET @s := IF(@c = 0, 'ALTER TABLE mailing_recipients ADD COLUMN opened_at DATETIME NULL, ADD COLUMN last_open_at DATETIME NULL, ADD COLUMN open_count INT UNSIGNED NOT NULL DEFAULT 0, ADD COLUMN clicked_at DATETIME NULL, ADD COLUMN click_count INT UNSIGNED NOT NULL DEFAULT 0', 'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

CREATE TABLE IF NOT EXISTS mailing_tracking_links (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  campaign_id INT UNSIGNED NOT NULL,
  url         VARCHAR(1000) NOT NULL,
  url_hash    CHAR(32) NOT NULL,
  click_count INT UNSIGNED NOT NULL DEFAULT 0,
  UNIQUE KEY uq_campaign_url (campaign_id, url_hash)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

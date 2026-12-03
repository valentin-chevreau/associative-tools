-- Mailing : suivi de la remise réelle des messages.
-- Chaque message envoyé garde son identifiant (Message-ID). Une tâche planifiée (mailing/cron/sync_delivery.php)
-- le retrouve dans le journal du serveur de messagerie (Postfix) et inscrit le résultat :
--   delivery_status : delivered (accepté par le serveur du destinataire) | deferred (refus temporaire, nouvel essai
--                     automatique) | bounced (refusé définitivement) | NULL (pas encore vérifié)
--   delivery_detail : réponse du serveur du destinataire (ex. « 550 5.7.1 … »)
-- Idempotent.

SET @c = (SELECT COUNT(*) FROM information_schema.COLUMNS
          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mailing_recipients' AND COLUMN_NAME = 'message_id');
SET @sql = IF(@c = 0,
  'ALTER TABLE mailing_recipients
     ADD COLUMN message_id VARCHAR(120) NULL,
     ADD COLUMN delivery_status VARCHAR(10) NULL,
     ADD COLUMN delivery_detail VARCHAR(255) NULL,
     ADD COLUMN delivery_at DATETIME NULL,
     ADD KEY idx_mr_message_id (message_id),
     ADD KEY idx_mr_delivery (delivery_status)',
  'DO 0');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @c = (SELECT COUNT(*) FROM information_schema.COLUMNS
          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mailing_auto_log' AND COLUMN_NAME = 'message_id');
SET @sql = IF(@c = 0,
  'ALTER TABLE mailing_auto_log
     ADD COLUMN message_id VARCHAR(120) NULL,
     ADD COLUMN delivery_status VARCHAR(10) NULL,
     ADD COLUMN delivery_detail VARCHAR(255) NULL,
     ADD COLUMN delivery_at DATETIME NULL,
     ADD KEY idx_mal_message_id (message_id),
     ADD KEY idx_mal_delivery (delivery_status)',
  'DO 0');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

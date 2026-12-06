-- Une seule table pour toutes les personnes : users.
-- Nouveau type « contact » (users.is_contact = 1) : une personne qui ne reçoit que des e-mails (mairie, presse, partenaire…).
-- Elle n'a pas d'accès, n'apparaît pas dans « Bénévoles du planning » ni dans les listes de bénévoles, ne reçoit pas le
-- message de bienvenue des nouveaux bénévoles, mais peut être ajoutée à un évènement du planning par un admin.
-- Les personnes existantes restent des bénévoles (is_contact = 0). Idempotent.

SET @s = (SELECT IF(COUNT(*) = 0,
  'ALTER TABLE users ADD COLUMN is_contact TINYINT(1) NOT NULL DEFAULT 0, ADD KEY idx_users_is_contact (is_contact)',
  'SELECT 1')
  FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'is_contact');
PREPARE p FROM @s; EXECUTE p; DEALLOCATE PREPARE p;

-- Reprise de la version précédente (table mailing_contacts de l'étape intermédiaire), si elle existe : ses fiches
-- rejoignent users (sans doublon d'adresse) puis la table est supprimée.
SET @t = (SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mailing_contacts');
SET @s = IF(@t = 0, 'SELECT 1',
  "INSERT INTO users (first_name, last_name, email, phone, presence_status, is_active, is_contact)
   SELECT SUBSTRING_INDEX(TRIM(IF(c.name = '', SUBSTRING_INDEX(c.email, '@', 1), c.name)), ' ', 1),
          TRIM(SUBSTRING(TRIM(c.name), LENGTH(SUBSTRING_INDEX(TRIM(c.name), ' ', 1)) + 1)),
          c.email, NULLIF(c.phone, ''), 'permanent', 1, 1
   FROM mailing_contacts c
   WHERE NOT EXISTS (SELECT 1 FROM users u WHERE LOWER(u.email) = c.email AND u.deleted_at IS NULL)");
PREPARE p FROM @s; EXECUTE p; DEALLOCATE PREPARE p;
SET @s = IF(@t = 0, 'SELECT 1',
  "UPDATE users u JOIN mailing_contacts c ON LOWER(u.email) = c.email
   SET u.phone = c.phone WHERE c.phone <> '' AND (u.phone IS NULL OR u.phone = '')");
PREPARE p FROM @s; EXECUTE p; DEALLOCATE PREPARE p;
DROP TABLE IF EXISTS mailing_contacts;

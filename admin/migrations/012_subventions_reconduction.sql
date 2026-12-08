-- Subventions : reconduction d'une demande d'une année sur l'autre.
-- Ajoute subventions.reconduction_de (id de la demande dont celle-ci est la reconduction). Idempotent.
SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'subventions' AND COLUMN_NAME = 'reconduction_de');
SET @s := IF(@c = 0, 'ALTER TABLE subventions ADD COLUMN reconduction_de INT NULL AFTER annee', 'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @i := (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'subventions' AND INDEX_NAME = 'idx_subventions_reconduction');
SET @s := IF(@i = 0, 'ALTER TABLE subventions ADD INDEX idx_subventions_reconduction (reconduction_de)', 'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

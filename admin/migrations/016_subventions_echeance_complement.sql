-- Subventions : date d'échéance + nouveau statut « Complément demandé ». Idempotent.
--  * subventions.date_echeance : prochaine date à tenir (dépôt, réponse à un complément…), modifiable à tout moment.
--  * statut : ajoute la valeur 'complement' à la liste existante, sans toucher aux autres.
SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'subventions' AND COLUMN_NAME = 'date_echeance');
SET @s := IF(@c = 0, 'ALTER TABLE subventions ADD COLUMN date_echeance DATE NULL AFTER annee', 'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @t := (SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'subventions' AND COLUMN_NAME = 'statut');
SET @n := (SELECT IS_NULLABLE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'subventions' AND COLUMN_NAME = 'statut');
SET @s := IF(@t LIKE 'enum(%' AND @t NOT LIKE '%''complement''%',
             CONCAT('ALTER TABLE subventions MODIFY COLUMN statut ', REPLACE(@t, ')', ',''complement'')'), IF(@n = 'NO', ' NOT NULL', ' NULL'), ' DEFAULT ''brouillon'''),
             'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

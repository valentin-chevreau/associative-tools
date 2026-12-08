-- Subventions : type d'organisme financeur (commune, ville, département, région…).
-- Ajoute subventions.type_organisme (clé courte, la liste des types est dans functions_subventions.php) et
-- pré-remplit les lignes existantes d'après le début du nom ; celles qui ne ressemblent à rien restent vides
-- (à compléter depuis la fiche). Idempotent : ne touche que les lignes sans type.
SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'subventions' AND COLUMN_NAME = 'type_organisme');
SET @s := IF(@c = 0, 'ALTER TABLE subventions ADD COLUMN type_organisme VARCHAR(30) NULL AFTER organisme', 'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

UPDATE subventions SET type_organisme = CASE
    WHEN organisme LIKE 'Commune %' OR organisme LIKE 'Mairie %' THEN 'commune'
    WHEN organisme LIKE 'Ville %' THEN 'ville'
    WHEN organisme LIKE 'Métropole%' OR organisme LIKE 'Metropole%' OR organisme LIKE '%Métropole%' OR organisme LIKE 'Communauté%' OR organisme LIKE 'Communaute%' THEN 'intercommunalite'
    WHEN organisme LIKE 'Conseil départemental%' OR organisme LIKE 'Conseil departemental%' OR organisme LIKE 'Département%' OR organisme LIKE 'Departement%' THEN 'departement'
    WHEN organisme LIKE 'Région%' OR organisme LIKE 'Region%' OR organisme LIKE 'Conseil régional%' OR organisme LIKE 'Conseil regional%' THEN 'region'
    WHEN organisme LIKE 'Préfecture%' OR organisme LIKE 'Prefecture%' OR organisme LIKE 'DDETS%' OR organisme LIKE 'État%' OR organisme LIKE 'Etat%' OR organisme LIKE 'Ministère%' OR organisme LIKE 'Ministere%' THEN 'etat'
    WHEN organisme LIKE 'Fondation%' THEN 'fondation'
    ELSE NULL END
WHERE type_organisme IS NULL;

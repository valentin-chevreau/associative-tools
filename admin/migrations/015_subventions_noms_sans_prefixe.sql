-- Subventions : retire le préfixe « Commune de / Ville de / Mairie de… » des noms dont le type est Commune ou Ville
-- (le type est déjà affiché sous le nom). « Commune d'ESVRES » -> « ESVRES », « Ville de Tours » -> « Tours ».
-- À lancer APRÈS la migration 014 (type d'organisme). Les autres financeurs ne bougent pas ; idempotent.
-- « de la Riche » -> « La Riche », « du Louroux » -> « Le Louroux » (l'article fait partie du nom).
-- L'ancien nom est conservé dans l'historique de chaque demande.
DROP TEMPORARY TABLE IF EXISTS tmp_noms;
CREATE TEMPORARY TABLE tmp_noms AS
SELECT id, organisme AS ancien,
       TRIM(REGEXP_REPLACE(
            REGEXP_REPLACE(REGEXP_REPLACE(organisme, '^(Commune|Ville|Mairie|Municipalité)[[:space:]]+du[[:space:]]+', 'Le '),
                           '^(Commune|Ville|Mairie|Municipalité)[[:space:]]+des[[:space:]]+', 'Les '),
            '^(Commune|Ville|Mairie|Municipalité)[[:space:]]+(de[[:space:]]+|d[^[:alnum:][:space:]])', '')) AS court
FROM subventions
WHERE type_organisme IN ('commune', 'ville')
  AND organisme REGEXP '^(Commune|Ville|Mairie|Municipalité)[[:space:]]+(de[[:space:]]+|du[[:space:]]+|des[[:space:]]+|d[^[:alnum:][:space:]])';

DELETE FROM tmp_noms WHERE court = '';
UPDATE tmp_noms SET court = CONCAT(UPPER(LEFT(court, 1)), SUBSTRING(court, 2));

INSERT INTO subventions_historique (subvention_id, action, auteur, commentaire, modifie_par)
SELECT id, 'modification', 'migration', CONCAT('Nom du financeur : « ', ancien, ' » → « ', court, ' »'), 'admin' FROM tmp_noms;

UPDATE subventions s JOIN tmp_noms t ON t.id = s.id SET s.organisme = t.court;

DROP TEMPORARY TABLE IF EXISTS tmp_noms;

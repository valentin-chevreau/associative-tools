-- Subventions : met le numéro en accord avec l'année demandée (SUB-<annee>-NNN).
-- Rattrape les anciennes saisies, par ex. une demande 2027 numérotée SUB-2026-021 -> SUB-2027-001.
-- Seules les lignes dont l'année du numéro diffère de l'année demandée sont touchées ; idempotent.
DROP TEMPORARY TABLE IF EXISTS tmp_renum;
CREATE TEMPORARY TABLE tmp_renum AS
SELECT s.id, s.annee, s.numero AS ancien,
       (SELECT COALESCE(MAX(CAST(SUBSTRING(x.numero, 10) AS UNSIGNED)), 0) FROM subventions x WHERE x.numero LIKE CONCAT('SUB-', s.annee, '-%')) AS base,
       (SELECT COUNT(*) FROM subventions y WHERE y.annee = s.annee AND y.numero REGEXP '^SUB-[0-9]{4}-[0-9]+$' AND SUBSTRING(y.numero, 5, 4) <> CAST(y.annee AS CHAR) AND y.id <= s.id) AS rang
FROM subventions s
WHERE s.numero REGEXP '^SUB-[0-9]{4}-[0-9]+$' AND SUBSTRING(s.numero, 5, 4) <> CAST(s.annee AS CHAR);

INSERT INTO subventions_historique (subvention_id, action, auteur, commentaire, modifie_par)
SELECT id, 'renumerotation', 'migration', CONCAT('Numéro ', ancien, ' → SUB-', annee, '-', LPAD(base + rang, 3, '0'), ' (année demandée ', annee, ')'), 'admin'
FROM tmp_renum;

UPDATE subventions s JOIN tmp_renum t ON t.id = s.id
SET s.numero = CONCAT('SUB-', t.annee, '-', LPAD(t.base + t.rang, 3, '0'));

DROP TEMPORARY TABLE IF EXISTS tmp_renum;

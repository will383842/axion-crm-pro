-- Liste "ne pas demarcher" : combien de SIREN ont une LEVEE pour derniere ligne ? LECTURE SEULE (un seul SELECT).
-- Aucun parametre. Ne rend que des nombres : aucun SIREN, aucune date, aucun nom.
-- A lancer comme indique dans ne-pas-demarcher-levees-MODE-D-EMPLOI.md (transaction en lecture seule, row_security = off, duree bornee).
--
-- Levee = `fin_le` deja passee LE JOUR DE LA RECEPTION (UTC). Une exclusion datee arrivee a son terme n'est pas une levee.
-- La derniere ligne se lit sur tout le SIREN : tous espaces, tous SIRET, toutes origines confondus.

WITH lignes AS (
    SELECT n.siren, n.siret, n.origine, n.fin_le,
           COALESCE(n.fin_le < (n.recu_le AT TIME ZONE 'UTC')::date, false) AS est_levee,
           row_number() OVER (PARTITION BY n.siren ORDER BY n.recu_le DESC, n.id DESC) AS rang_siren,
           row_number() OVER (PARTITION BY n.siren, n.siret, n.origine ORDER BY n.recu_le DESC, n.id DESC) AS rang_cle
      FROM entreprises_ne_pas_demarcher n
), par_siren AS (
    SELECT l.siren,
           bool_or(l.rang_siren = 1 AND l.est_levee) AS derniere_est_levee,
           -- Meme regle que ne_pas_demarcher_exclues : fermee si une seule cle (SIRET, origine) la ferme.
           bool_or(l.rang_cle = 1 AND (l.fin_le IS NULL OR l.fin_le >= (now() AT TIME ZONE 'UTC')::date)) AS fermee,
           -- Meme regle que ne_pas_demarcher_stop_en_vigueur : la derniere ligne `stop` du SIREN entier est sans fin.
           bool_or(l.rang_cle = 1 AND l.origine = 'stop' AND l.siret IS NULL AND l.fin_le IS NULL) AS stop_en_vigueur,
           bool_or(l.origine = 'stop' AND l.siret IS NULL AND l.fin_le IS NULL) AS a_eu_un_stop_sans_fin
      FROM lignes l
     GROUP BY l.siren
)
SELECT count(*) AS sirens_connus,
       count(*) FILTER (WHERE derniere_est_levee) AS derniere_ligne_levee,
       count(*) FILTER (WHERE derniere_est_levee AND fermee) AS dont_encore_fermees,
       count(*) FILTER (WHERE derniere_est_levee AND NOT fermee) AS dont_ouvertes,
       -- Compte a part : une exclusion `stop` sans fin a existe et ne vaut plus, que l'entreprise soit ouverte ou encore fermee aujourd'hui.
       count(*) FILTER (WHERE NOT stop_en_vigueur AND a_eu_un_stop_sans_fin) AS a_verifier
  FROM par_siren;

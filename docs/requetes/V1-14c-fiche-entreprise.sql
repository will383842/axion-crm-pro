-- V1-14c : fiche d'une entreprise, LECTURE SEULE (SELECT uniquement).
-- Parametres (aucun nom reel dans le depot) :
--   :siren         SIREN, 9 chiffres
--   :workspace_id  UUID de l'espace de travail
-- Lancer dans une transaction en lecture seule (voir V1-14c-MODE-D-EMPLOI.md).
-- Colonnes : ordre (rang du bloc), bloc, cle, detail, en_vigueur ('oui'/'non', bloc declaration
-- seulement), fin_le (date de fin, bloc declaration seulement), date_ref (date du constat).
-- Le resultat est trie explicitement : par `ordre`, puis par `rang` (plus recent d'abord).

SELECT r.ordre, r.bloc, r.cle, r.detail, r.en_vigueur, r.fin_le, r.date_ref
  FROM (
-- 1. Declaration "ne pas demarcher" (ajout seul : exclure, lever, re-exclure donne 3 lignes).
--    La plus RECENTE par SIRET et par ORIGINE (stop, site) fait foi ; exclue si l'une des deux l'exclut ; `en_vigueur` = sans fin ou fin non echue.
(SELECT 1 AS ordre, 'declaration' AS bloc, n.siren::text AS cle,
        COALESCE(n.siret::text, 'tout le SIREN') || ' | origine=' || n.origine AS detail,
        CASE WHEN n.fin_le IS NULL OR n.fin_le >= current_date THEN 'oui' ELSE 'non' END AS en_vigueur,
        n.fin_le::text AS fin_le, n.recu_le::text AS date_ref,
        row_number() OVER (ORDER BY n.siret NULLS FIRST, n.recu_le DESC) AS rang
   FROM entreprises_ne_pas_demarcher n
  WHERE n.workspace_id = :workspace_id::uuid AND n.siren = :siren
  ORDER BY n.siret NULLS FIRST, n.recu_le DESC)
UNION ALL
-- 2. Fiche entreprise / fiche client eventuelle (console_client_ref non nul = fiche client).
--    Une fiche SUPPRIMEE (deleted_at non nul) est rendue quand meme : `supprimee=true`.
SELECT 2, 'fiche', c.id::text,
       concat_ws(' | ', 'client_ref=' || COALESCE(c.console_client_ref, 'aucun'),
                 'dossier_version=' || COALESCE(c.console_dossier_version::text, 'aucune'),
                 'supprimee=' || (c.deleted_at IS NOT NULL)::text, 'priorite=' || COALESCE(c.priority, '')),
       NULL, NULL, c.updated_at::text, 1
  FROM companies c
 WHERE c.workspace_id = :workspace_id::uuid AND c.siren = :siren
UNION ALL
-- 3. Etiquettes de la fiche (dont etiquettes protegees src:*), chaque jointure cloisonnee par espace
SELECT 3, 'etiquette', t.slug, t.name, NULL, NULL, NULL,
       row_number() OVER (ORDER BY t.slug)
  FROM companies c
  JOIN company_tag ct ON ct.company_id = c.id AND ct.workspace_id = c.workspace_id
  JOIN tags t ON t.id = ct.tag_id AND t.workspace_id = c.workspace_id
 WHERE c.workspace_id = :workspace_id::uuid AND c.siren = :siren
UNION ALL
-- 4. Drapeaux d'envoi de l'espace (tout_arreter, mode_temoins, feu vert dans `detail`)
SELECT 4, 'drapeau', 'tout_arreter=' || d.tout_arreter::text,
       concat_ws(' | ', 'mode_temoins=' || d.mode_temoins::text, 'feu_vert_date=' || COALESCE(d.feu_vert_date::text, 'aucune')),
       NULL, NULL, d.mis_a_jour_le::text, 1
  FROM envoi_drapeaux d
 WHERE d.workspace_id = :workspace_id::uuid
UNION ALL
-- 5. Contacts de la fiche : seulement des compteurs, aucune donnee personnelle
SELECT 5, 'contacts', count(*)::text, NULL, NULL, NULL, max(k.updated_at)::text, 1
  FROM companies c
  JOIN contacts k ON k.company_id = c.id AND k.workspace_id = c.workspace_id
 WHERE c.workspace_id = :workspace_id::uuid AND c.siren = :siren
UNION ALL
-- 6. Trace au CRM : 50 derniers evenements de la fiche (titre/nature, pas de contenu)
(SELECT 6, 'trace', a.kind, a.title, NULL, NULL, COALESCE(a.occurred_at, a.created_at)::text,
        row_number() OVER (ORDER BY COALESCE(a.occurred_at, a.created_at) DESC)
   FROM companies c
   JOIN activities a ON a.workspace_id = c.workspace_id
                    AND a.subject_type = 'company' AND a.subject_id = c.id
  WHERE c.workspace_id = :workspace_id::uuid AND c.siren = :siren
  ORDER BY COALESCE(a.occurred_at, a.created_at) DESC
  LIMIT 50)
  ) r
 ORDER BY ordre, rang;

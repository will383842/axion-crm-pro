-- V1-14c : fiche d'une entreprise, LECTURE SEULE (SELECT uniquement).
-- Parametres (aucun nom reel dans le depot) :
--   :siren         SIREN, 9 chiffres
--   :workspace_id  UUID de l'espace de travail
-- Lancer dans une transaction en lecture seule (voir V1-14c-MODE-D-EMPLOI.md).
-- Chaque bloc rend UNE ligne par constat ; colonne `bloc` pour s'y retrouver.

-- 1. Declaration "ne pas demarcher" (ajout seul : la plus recente par SIREN+SIRET fait foi)
SELECT 'declaration' AS bloc, n.siren::text AS cle, n.siret::text AS detail,
       n.fin_le::text AS fin_le, n.recu_le::text AS date_ref
  FROM entreprises_ne_pas_demarcher n
 WHERE n.workspace_id = :workspace_id::uuid AND n.siren = :siren
UNION ALL
-- 2. Fiche entreprise / fiche client eventuelle (console_client_ref non nul = fiche client)
SELECT 'fiche', c.id::text,
       concat_ws(' | ', 'client_ref=' || COALESCE(c.console_client_ref, 'aucun'),
                 'dossier_version=' || COALESCE(c.console_dossier_version::text, 'aucune'),
                 'supprimee=' || (c.deleted_at IS NOT NULL)::text, 'priorite=' || COALESCE(c.priority, '')),
       NULL, c.updated_at::text
  FROM companies c
 WHERE c.workspace_id = :workspace_id::uuid AND c.siren = :siren
UNION ALL
-- 3. Etiquettes de la fiche (dont etiquettes protegees src:*)
SELECT 'etiquette', t.slug, t.name, NULL, NULL
  FROM companies c
  JOIN company_tag ct ON ct.company_id = c.id
  JOIN tags t ON t.id = ct.tag_id
 WHERE c.workspace_id = :workspace_id::uuid AND c.siren = :siren
UNION ALL
-- 4. Drapeaux d'envoi de l'espace (tout_arreter, mode_temoins, feu vert)
SELECT 'drapeau', 'tout_arreter=' || d.tout_arreter::text,
       'mode_temoins=' || d.mode_temoins::text, d.feu_vert_date::text, d.mis_a_jour_le::text
  FROM envoi_drapeaux d
 WHERE d.workspace_id = :workspace_id::uuid
UNION ALL
-- 5. Contacts de la fiche : seulement des compteurs, aucune donnee personnelle
SELECT 'contacts', count(*)::text, NULL, NULL, max(k.updated_at)::text
  FROM companies c
  JOIN contacts k ON k.company_id = c.id
 WHERE c.workspace_id = :workspace_id::uuid AND c.siren = :siren
UNION ALL
-- 6. Trace au CRM : 50 derniers evenements de la fiche (titre/nature, pas de contenu)
(SELECT 'trace', a.kind, a.title, NULL, COALESCE(a.occurred_at, a.created_at)::text
   FROM companies c
   JOIN activities a ON a.workspace_id = c.workspace_id
                    AND a.subject_type = 'company' AND a.subject_id = c.id
  WHERE c.workspace_id = :workspace_id::uuid AND c.siren = :siren
  ORDER BY COALESCE(a.occurred_at, a.created_at) DESC
  LIMIT 50);

# V3-19 : médias par région, partie gratuite, codée en avance et ÉTEINTE

Commande `crm:medias:enrichir-region --region=…`, interrupteur `CRM_MEDIAS_ENRICHIR_ACTIF` (faux). Éteint, seuls `--dry-run` et `--annuler` sont possibles. Aucune migration, rien au planificateur, aucun appel payant.

- `MediasRegion` : périmètre, curseur, choix de l'adresse de rédaction.
- `RechercheMediaRegion` : site prouvé (règle de `crm:presse:verifier-sites`, ou SIREN), pages lues.
- `OppositionsMedia` : ce qu'on n'a pas le droit d'écrire.
- `EcritureMediasRegion` : écriture des champs vides, propositions, trace, retour arrière d'un lot.

La partie Claude de `docs/plans/LOT-MEDIAS-REGION.md` (journalistes, classement) est hors de ce lot.

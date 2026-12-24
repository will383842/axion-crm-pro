# V3-19 : médias par région, partie gratuite, codée en avance et ÉTEINTE

Commande `crm:medias:enrichir-region --region=…`, interrupteur `CRM_MEDIAS_ENRICHIR_ACTIF` (faux). Éteint, seuls `--dry-run` et `--annuler` sont possibles. Aucune migration, rien au planificateur, aucun appel payant.

- `MediasRegion` : périmètre, curseur, choix de l'adresse de rédaction.
- `RechercheMediaRegion` : site prouvé (règle de `crm:presse:verifier-sites`, ou SIREN), pages lues.
- `OppositionsMedia` : ce qu'on n'a pas le droit d'écrire.
- `EcritureMediasRegion` : écriture des champs vides, propositions, trace, retour arrière d'un lot.

- `ExistenceDomaine` : « ce domaine n'existe pas » ou « le résolveur n'a pas répondu ».

**Panne ≠ aucun site.** Aucun site prouvé et un candidat sans réponse : média non marqué, noté « à reprendre » dans `business_events`, relu au passage suivant après les médias jamais lus. Dix médias de suite sans aucune réponse : lot arrêté, curseur avant eux.

La commande est dans le système « presse » (`RegistreCollectes`) ; un passage réel est journalisé dans `collecte_passages`. Avant `CRM_MEDIAS_ENRICHIR_ACTIF=true` : `crm:collecte:verifier-avant-allumage`.

La partie Claude de `docs/plans/LOT-MEDIAS-REGION.md` (journalistes, classement) est hors de ce lot.

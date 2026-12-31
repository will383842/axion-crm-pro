# ADR V2-61 : les apporteurs, étape par étape

**Statut** : décidé par le responsable du projet le 28/12/2026. La mise en ligne avec le prénom et le nom attend encore sa confirmation.
**Remplace** : les points 1 et 2 de l'ADR V2-18 (« seulement sous contrat », « aucun nom »). Le reste de l'ADR V2-18 vaut toujours.

## Décision

1. Le CRM montre **tous** les apporteurs, bien distingués : prospect, rendez-vous pris, contrat envoyé, contrat signé, actif, suspendu, terminé, sans suite.
2. **Il garde** : prénom, nom, étape, dates, références techniques, empreintes d'adresse (sha256, le même format que les oppositions).
3. **Il ne garde jamais** : adresse e-mail, téléphone, adresse postale, IBAN, pièce, montant. Le message est à clés fermées (422), et la base refuse
   elle-même une empreinte qui n'en est pas une.
4. `statut` ne change pas de sens : `en_attente` jusqu'à la contresignature. Seul `actif` ouvre les déclarations, les transmissions et les campagnes.
   L'écran montre l'étape, pas le statut : une personne « sans suite » qui n'a jamais signé n'est pas « terminée ».
5. **Une ligne par personne.** Quand sa référence change, `remplace_ref` garde la ligne. Au doute, rien n'est écrit ni fusionné, et l'écart est noté.
6. **Droits des personnes.** La copie montre le nom, l'étape et les dates, jamais l'empreinte. L'effacement vide le prénom et le nom et **garde
   l'empreinte**, seule façon de bloquer un envoi futur. Aucune ligne n'est supprimée. Un message suivant ne remet pas le nom. Un nom n'est gardé que si la
   fiche porte une empreinte. Adresse partagée : aucun nom n'est vidé ni montré tout seul, la prospection s'arrête et la demande attend un humain. Seuls
   l'espace principal et celui du réseau apprennent qu'une personne est apporteur. L'empreinte d'une adresse effacée est retenue à part
   (`reseau_effacements`) : les oppositions existantes ne sont ni modifiées ni doublées.
7. Aucun nouveau drapeau : la réception reste fermée par défaut.

## Si la réponse sur le nom est « non »

Tout passe par `NomApporteurReseau` (message, base, recherche) et par `nomApporteur.ts` (écran). Retirer ces deux fichiers, leurs appels et les deux entrées de
`ContratSynchro::CHAMPS` suffit. Les colonnes restent, vides.

## « Jamais de prospection »

`GardeApporteurs` refuse l'adresse de tout apporteur, quelle que soit son étape, au choix des destinataires, au départ (premier message et
relances) et dans les fichiers de campagne. Une fiche sans aucune adresse connue bloque la prospection. Les autres espaces ne voient qu'une
opposition. Restent à couvrir les exports CSV généraux.

**Entreprises ordinaires (segment « entreprises »).** On écarte aussi l'entreprise de l'apporteur, à la sélection et au départ : toute adresse de
la même fiche (une fiche par SIREN), et toute adresse à son domaine professionnel. Le CRM n'ayant que des empreintes, il reconnaît cette
entreprise par une adresse déjà connue du CRM, ou par une adresse générale courante du domaine (`contact@`, `info@`…). Les messageries grand
public ne relient personne. La liste reçue du site par SIREN (`ne-pas-demarcher`) s'applique en plus. Pour les autres segments, rien ne change.

Ce segment reste fermé. `envoi:segment-entreprises … ouvrir` ne réussit que si la liste est confirmée complète avec le site : phrase écrite en
toutes lettres, nom, date de 30 jours au plus, gardés au journal des commandes ; et si le CRM connaît au moins un apporteur et aucun sans
adresse. `fermer` reste possible à tout moment.

## Reste à décider

- La durée de conservation (l'ADR V2-18 propose « contrat + 5 ans », non validé), à fixer aussi pour les prospects qui n'ont jamais signé.
- L'information donnée aux candidats avant l'envoi de leur nom à un second outil.

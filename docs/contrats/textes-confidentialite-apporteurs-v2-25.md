# V2-25 — Textes : politique de confidentialité et message d'information aux apporteurs déjà signés

**BROUILLON À VALIDER par le responsable du projet, puis à faire relire par un professionnel du droit (tâche MC-JUR).**
Rien n'est envoyé, rien n'est publié. Ce fichier ne contient que du texte : aucun code, aucun gabarit installé,
aucun envoi (`ENVOI_REEL_ACTIF=false`).

## Cadre

- Le texte de la politique ira dans `src/content/legal.ts` du site (écrit par l'équipe du site, pas ici).
  Le gabarit d'e-mail et l'envoi au stock sont faits par l'équipe du site, **sur feu vert écrit** du responsable du projet.
- Dépôt public : toutes les valeurs entre crochets `[...]` sont lues dans la configuration au moment de la publication.
  Aucune adresse, aucun numéro d'entreprise, aucun nom de ville n'est écrit ici. La ville n'apparaît que dans les mentions légales.
- Règles de langue : « Axion-IA.com » partout ; zone d'activité : « partout en France » ; jamais de ville en dehors des
  mentions légales ; jamais « depuis 2023 » ni équivalent ; jamais « indépendant » ni « freelance » ; aucune mention
  d'une vérification de l'apporteur.
- Contrainte de V2-25 : la partie lue par les entreprises (**partie A**) ne contient ni « apporteur », ni « indépendant »,
  ni « freelance ». Les apporteurs ont leur propre partie (**partie B**), séparée.
- Base du contenu : brouillons §9.3 et §9.4 du plan 14 (carnet), ADR V2-18 (ce que le CRM garde d'un apporteur).

---

## 1. Politique de confidentialité

### Partie A — lue par les entreprises et les personnes contactées (BROUILLON)

> **Politique de confidentialité d'Axion-IA.com**
>
> **Qui est responsable de vos données ?** Axion-IA.com ([raison sociale], [adresse des mentions légales],
> [numéro d'immatriculation]) propose des formations et des services d'intelligence artificielle aux entreprises,
> partout en France. Contact : [adresse de contact protection des données].
>
> **Quelles données ?** Des coordonnées professionnelles : nom, fonction, adresse e-mail et téléphone professionnels,
> nom et site de l'entreprise. Nous ne cherchons pas de données privées et nous ne traitons pas de données sensibles.
>
> **D'où viennent-elles ?** De vos échanges avec nous, de sources publiques professionnelles (site de votre entreprise,
> annuaires d'entreprises), ou d'une personne qui nous a communiqué votre contact professionnel. Dans ce dernier cas,
> nous vous informons au plus tard un mois après l'avoir reçu (art. 14 du RGPD), et avant tout message de notre part.
>
> **Pourquoi ?** Pour vous présenter nos formations et nos services et pour gérer la relation avec votre entreprise
> (intérêt légitime, art. 6.1.f du RGPD, dans le cadre d'une prospection entre professionnels).
>
> **Combien de temps ?** Tant que la relation dure, puis [durée à valider]. Vos données sont effacées dès que vous le
> demandez ou dès que nous apprenons qu'elles ne sont plus exactes.
>
> **Qui y accède ?** L'équipe d'Axion-IA.com et nos prestataires techniques d'hébergement et d'envoi, liés par contrat.
> Nous ne vendons pas vos données.
>
> **Vos droits.** Vous pouvez à tout moment vous opposer à nos messages, demander l'accès, la rectification,
> l'effacement ou la limitation du traitement : [lien en un clic] ou [adresse de contact]. Chaque message de prospection
> contient un lien de désinscription. Vous pouvez aussi saisir la CNIL (cnil.fr).
>
> Version : politique-confidentialite/v[N] — mise à jour le [date de publication].

### Partie B — réservée aux personnes qui travaillent avec Axion-IA.com par contrat (BROUILLON)

> **Vos données, côté partenaires.** Pour gérer votre contrat, Axion-IA.com et sa plateforme de gestion des partenaires
> conservent les données nécessaires : identité, coordonnées, pièces et coordonnées bancaires, suivi du contrat et des
> sommes dues. Ces données sensibles restent dans la plateforme de gestion des partenaires.
>
> **Ce que le CRM d'Axion-IA.com garde.** Une fiche minimale : une référence interne, votre type (particulier ou
> société), le statut de votre contrat et ses dates. Le CRM ne contient ni coordonnées bancaires, ni pièce d'identité,
> ni adresse, ni montant, et ne calcule aucune rémunération. Il sert à rattacher correctement les contacts que vous
> choisissez de nous transmettre.
>
> **Base légale.** L'exécution de votre contrat (art. 6.1.b) et notre intérêt légitime à tenir une liste fiable des
> partenaires sous contrat (art. 6.1.f).
>
> **Durée.** Pendant le contrat, puis [durée à valider ; proposition de départ : durée du contrat + 5 ans], puis la
> fiche est rendue anonyme (le lien avec vous est coupé, la ligne n'est pas effacée).
>
> **Carnet de contacts (facultatif).** Si vous utilisez le carnet de votre espace, Axion-IA.com l'héberge pour votre
> compte (sous-traitant, art. 28 du RGPD) et ne le consulte pas. Lorsque vous choisissez de nous transmettre un
> contact, nous devenons responsable de ce traitement : nous informons la personne dans le mois, nous contrôlons
> qu'elle ne s'est pas opposée à nos messages, et rien n'est enregistré avant qu'un membre de l'équipe l'ait validé.
> Toute opposition ou demande d'effacement reçue par nous est répercutée dans votre carnet sous 72 heures, et
> inversement. *(sous réserve de l'avenant du contrat, brouillon §9.1 du plan 14)*
>
> **Vos droits.** Accès, rectification, effacement, limitation, opposition, portabilité : [adresse de contact].
> Réclamation possible auprès de la CNIL (cnil.fr).

---

## 2. Message d'information aux apporteurs déjà signés (BROUILLON)

Envoi **unique**, jamais répété, à chaque apporteur dont le contrat est déjà signé, avant l'ouverture de la synchro vers
le CRM. Message strictement informatif : il ne parle ni d'activité, ni d'objectif, ni de rémunération, ne demande aucune
action et ne contient aucun lien de suivi. Version : `information-apporteur-stock/v1`.

**Objet :** Information sur vos données personnelles — Axion-IA.com

> Bonjour [Prénom],
>
> Vous avez signé un contrat avec Axion-IA.com. Nous vous écrivons une seule fois pour vous informer de l'usage de vos
> données personnelles, comme la loi l'exige.
>
> **Ce qui change.** Une fiche minimale vous concernant est désormais tenue dans le CRM d'Axion-IA.com : une référence
> interne, votre type (particulier ou société), le statut de votre contrat et ses dates. Elle sert à rattacher
> correctement les contacts que vous nous transmettez. Vos pièces, vos coordonnées bancaires, votre adresse et tout
> montant restent dans la plateforme de gestion des partenaires et ne sont pas copiés dans le CRM.
>
> **Pourquoi et combien de temps.** Pour l'exécution de votre contrat et pour tenir une liste fiable des partenaires
> (art. 6.1.b et 6.1.f du RGPD). La fiche est conservée [durée à valider] puis rendue anonyme.
>
> **Vos droits.** Vous pouvez demander l'accès, la rectification, l'effacement, la limitation ou vous opposer au
> traitement en écrivant à [adresse de contact]. Vous pouvez aussi saisir la CNIL (cnil.fr).
>
> La politique de confidentialité complète est disponible ici : [lien vers la politique].
>
> Cordialement,
> L'équipe Axion-IA.com
> [mentions légales : raison sociale, adresse, numéro d'immatriculation]

---

## 3. À trancher par le responsable du projet

1. **Durée de conservation** de la fiche apporteur (proposition : contrat + 5 ans, puis anonymisation) et de la fiche
   entreprise prospectée (valeur à fixer pour la partie A).
2. **Ce message est-il le bon véhicule** pour l'information aux signés, ou fusionné avec l'avenant du carnet
   (§9.1 du plan 14, question Q-W2) afin de n'écrire qu'une fois ?
3. **Base légale** : contrat + intérêt légitime pour la fiche minimale, validée par le conseil ?
4. **Qui envoie** et quand : feu vert écrit du responsable, après la relecture juridique, avant l'ouverture des drapeaux (V2-40).
5. **Parties A et B** : deux pages distinctes, ou une seule page avec ancre ? (contrainte : la partie A ne doit pas
   contenir le mot « apporteur »).
6. **Contact** : adresse de contact et lien d'opposition en un clic à fournir (configuration, pas le dépôt).
7. **Relecture par un professionnel** (MC-JUR) avant toute publication.

## 4. Contrôles lexicaux faits sur ce fichier

- Partie A : aucun « apporteur », « indépendant », « freelance », « vérif* ».
- Aucune ville, aucune adresse, aucun numéro d'entreprise, aucune adresse e-mail réelle.

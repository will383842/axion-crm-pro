# V4-26 — Relecture des règles de contact contre les textes officiels

Date de la relecture : 2026-12-16. Statut : **INCOMPLÈTE — textes officiels non consultables**.

## Résultat principal

Les trois sites officiels visés (`www.legifrance.gouv.fr`, `www.cnil.fr`, `www.economie.gouv.fr`)
sont **hors du réseau autorisé** de la session (échec de résolution DNS le 2026-12-16). Aucun point
de la note n'a donc pu être confirmé ou infirmé par un texte officiel. Rien ci-dessous n'est
présenté comme vérifié. Aucun contact automatique ne doit être activé sur cette base.

## Points à relire (liste des affirmations, sans reprise du plan privé)

| # | Affirmation à contrôler | Source officielle à ouvrir | Statut |
|---|---|---|---|
| 1 | E-mail/SMS vers un particulier : consentement préalable (L34-5 CPCE) | Légifrance, art. L34-5 CPCE ; CNIL, fiche prospection par courrier électronique | Non vérifié (la note cite un blog) |
| 2 | E-mail vers un professionnel : opposition suffisante si lien avec la fonction | CNIL, même fiche ; L34-5 CPCE | Non vérifié (blog) |
| 3 | SMS vers un professionnel : consentement par prudence | CNIL (le SMS y est rangé avec le courrier électronique) | **Écart interne** : voir ci-dessous |
| 4 | Mentions obligatoires : moyen simple d'opposition, émetteur identifié, « STOP » en SMS | L34-5 CPCE ; CNIL | Non vérifié |
| 5 | Démarchage téléphonique interdit sans consentement, loi n° 2025-594 du 30/06/2025, en vigueur le 11/08/2026 (L223-1 C. conso.) | Légifrance, loi et version consolidée de L223-1 | Non vérifié |
| 6 | Fin du dispositif Bloctel au 11/08/2026 | DGCCRF, Légifrance | Non vérifié |
| 7 | Consentement valable un an max., sans reconduction tacite ; nullité du contrat ; exceptions | Légifrance, L223-1 et suivants | Non vérifié |
| 8 | Appels B2B : hors consentement consommateur, intérêt légitime avec information et opposition | CNIL ; L223-1 (champ « consommateur ») | Non vérifié (blog) |
| 9 | Jours/heures d'appel et plafond mensuel ; décret n° 2026-662 du 23/07/2026 | Légifrance (décret), DGCCRF | **Numéro et contenu non confirmés ; ne pas s'y fier** |
| 10 | Automates d'appel : consentement préalable pour une personne physique (L34-5) | Légifrance, L34-5 | Non vérifié |
| 11 | Information art. 14 RGPD au plus tard un mois après la collecte | RGPD art. 14 §3 a) (EUR-Lex) / CNIL | Non vérifié ici |

## Écarts relevés

1. **Contradiction interne sur le SMS B2B (point 3)** : la note dit que les sources se contredisent
   et retient « consentement » ; la critique de revue indique que la CNIL applique au SMS le régime
   du courrier électronique, donc le régime B2B (lien avec la profession, opposition). Seule la
   page CNIL tranche. À ce stade la règle prudente (consentement) reste la seule sûre.
2. **Sources non officielles** : les points 1, 2, 8 et 10 reposent sur des blogs ; le point 5 sur
   une citation de recherche dont la page n'a jamais été ouverte.
3. **Décret et plages horaires (point 9)** : référence incertaine ; aucun usage en code ou en
   configuration avant lecture du texte.
4. **Absence de relecture juridique** : décision déjà prise de ne pas passer par un avocat ; la
   relecture contre les textes officiels est donc la seule garde.

## À trancher par le responsable du projet

1. **Autoriser les domaines** `legifrance.gouv.fr`, `cnil.fr`, `economie.gouv.fr` dans le réseau
   de la session pour terminer V4-26, ou faire la relecture à la main avec la liste ci-dessus.
2. **SMS vers un professionnel** : garder « consentement » (prudent) ou adopter le régime B2B
   si la page CNIL le confirme.
3. **Contact automatique** : rester sur « non » (aucun contact, `ENVOI_REEL_ACTIF=false`) tant que
   les points 5 à 10 ne sont pas confirmés.
4. **Champ Bloctel** : ne pas en créer avant confirmation du point 6.

## Limites

Aucun texte officiel lu. Aucun avis juridique. Document de travail : à compléter après accès aux sources.

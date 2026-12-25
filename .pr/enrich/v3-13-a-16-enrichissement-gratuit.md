# V3-13 à V3-16 : enrichissement gratuit, codé en avance et ÉTEINT

Reprend `enrich/pr4-site-sans-site` (cf9f8b76) et `enrich/pr5a-propositions-site-tel` (d0c99e30), et remplace leurs notes, qui disaient les tests non joués.

- V3-13/14 : `crm:entreprises:chercher-site-sans-site` et `PreuveSiren`. Le site est écrit seulement après preuve du SIREN sur l'accueil ou les mentions légales du même domaine.
- V3-15 : un automatisme peut proposer `website` et `phone`. Un site accepté n'est pas vérifié pour autant.
- V3-16 : `crm:entreprises:telephone-site-verifie` et `TelephoneSiteVerifie`, sur le modèle de `email-site-verifie`.

Interrupteur unique : `CRM_RECHERCHE_SITE_ACTIVE` (faux). Éteint, seul `--dry-run` est possible. Aucune migration, rien au planificateur, aucun appel payant.

## Corrigé par rapport aux branches d'origine

- Un site vidé à la main (origine `manual` ou `declared`) était réécrit : écarté.
- Une fiche fermée ou devenue non diffusible pendant la lecture était écrite : écartée.
- Une colonne `metadata` valant `[]` perdait le marqueur, et la fiche était recherchée à chaque lancement.
- Un site proposé puis accepté héritait de la confiance de l'ancien site (méthode non devinée, ou marqueur `verifie`) : il prend la méthode `guess-propose`, et l'ancienne preuve est rangée dans `ancien`.
- Le même numéro écrit autrement (`+33…`) ouvrait une proposition inutile.

## Corrigé après la première relecture

- Téléphone : l'éditeur doit être annoncé (« éditeur : », « site édité par »…). « Service client », « nous contacter » et « éditeur de solutions web » ne comptent plus. Sont aussi écartés le délégué à la protection des données, le directeur de la publication et les numéros étrangers écrits « (+32) » ou « 00 32 ». Tableau : `tests/Unit/Crm/TelephoneMentionsLegalesTest.php`.
- Site : une page pas lue (DNS, délai, 5xx, robots.txt illisible) ne marque plus la fiche ; dix fiches de suite en panne arrêtent le lot. Une fiche sans SIREN n'est ni lue ni marquée.
- Oppositions : le refus donné à la presse compte, et l'opposition est relue à l'acceptation d'un téléphone ou d'une adresse (`ValeurOpposee`). Sans clé d'empreinte des téléphones, un téléphone proposé ne peut plus être accepté.
- `field_origins_at.phone` est daté ; la sélection ne grandit plus à chaque paquet.

## Suites de la deuxième relecture

- Téléphone : un titre d'agence web seul sur sa ligne (« Conception et réalisation », « Webdesign »…) ouvre une zone de tiers. « Le propriétaire du site s'engage… » n'annonce plus l'éditeur : il faut un titre seul ou un libellé suivi de « : ». Un saut de ligne du code de la page ne vaut plus un saut de ligne à l'écran.
- Pannes : chaque jour de panne est compté dans `companies.metadata.recherche_site_pannes` ({n, le}). À partir de trois jours différents, la fiche passe après toutes les autres, puis à tour de rôle. Elle n'est jamais marquée « aucun site ».
- Oppositions : l'opposition d'une organisation (SIREN) empêche aussi d'accepter une adresse proposée.

## Suites de la troisième relecture

- Téléphone : le tableau titre × mot × suite × page est dans `tests/Unit/Crm/TelephoneTitresTiersTest.php`. Un titre d'agence compte seul, avec deux-points ou suivi d'un nom sur la même ligne. « Conception de cuisines » reste un métier. Hors mentions légales, un mot dans un menu n'annonce personne.
- Oppositions : une organisation opposée par son seul SIREN n'a plus ni téléphone, ni adresse, ni site relevé, proposé ou accepté.
- Une fiche au site vidé à la main ne prend plus de place de `--limite`.

## Suites de la quatrième relecture

- Téléphone : le mot d'un menu n'est ignoré que si son lien est seul dans son élément. « Webdesign » en lien, suivi d'un nom, désigne l'agence. Un menu qui porte lui-même un numéro est lu en entier : au doute, ce numéro est rejeté. Deux liens qui se suivent sont deux libellés.
- Téléphone : « Site : ZZ », « Site par », « Site développé sous… par » et « Propulsé par » désignent un tiers. « Site : www… » reste le site de l'entreprise.
- Oppositions : celle de l'organisation est relue juste avant d'écrire un téléphone ou une adresse dans un champ vide.

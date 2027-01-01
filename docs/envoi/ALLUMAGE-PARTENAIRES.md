# Ordre d'allumage : canal partenaires, compléments, type « entreprises »

Rien ici n'envoie de message. Chaque étape se lance à la main, depuis `main`, et se contrôle avant de passer à la suivante.
Un atelier qui pose ou ouvre demande `confirmation=OUI`. Toute sortie inattendue : s'arrêter.

**Préalables**

- Secret GitHub `HETZNER_HOST_KEY` : la clé publique ed25519 du serveur (`/etc/ssh/ssh_host_ed25519_key.pub`, lue depuis une console de confiance).
  Sans lui, `liaison-pose.yml` refuse : les étapes 2, 4 et la route de l'étape 5 sont impossibles. `segment-entreprises.yml` refuse aussi
  `ouvrir` (étape 6) ; `etat` et `fermer` marchent sans lui.
- Secret GitHub `CRM_PARTNERS_SITE_SECRETS` posé, et présent sur le serveur (la mise en ligne le pose).
- Le site est prêt à émettre.

**Avant l'étape 2, à savoir.** Pour une clé du site, `essai` et `actif` font la même chose : dès `essai`, chaque route ouverte au site dont
l'interrupteur est allumé écrit de vraies données. Ce qui retient : la liste `CRM_PARTNERS_SITE_ROUTES` et les interrupteurs, éteints par défaut.
`essai` ne change quelque chose que pour une clé entrante désignée par `CRM_PARTNERS_KID_ESSAI` (qu'aucun atelier ne pose).

## 1. Lire l'état

```bash
gh workflow run liaison-reglages.yml --ref main -f action=etat
```

À lire, dans les trois services : `CRM_PARTNERS_MODE : off`, interrupteurs `éteint`, `CRM_PARTNERS_SITE_SECRETS : présent`.

## 2. Mode `essai`

```bash
gh workflow run liaison-pose.yml --ref main -f action=a-blanc -f reglage=CRM_PARTNERS_MODE -f valeur=essai
gh workflow run liaison-pose.yml --ref main -f action=poser -f reglage=CRM_PARTNERS_MODE -f valeur=essai -f confirmation=OUI
```

À lire d'abord : `ouvert au site dès ce réglage : aucune`. Si une route est nommée, le site y écrirait aussitôt : éteindre son interrupteur avant de
poser, sauf si c'est voulu.
Puis : à blanc, `clé du canal : à fabriquer sur le serveur` (si aucune clé entrante) puis `off -> essai` ; à la pose,
`réglage : CRM_PARTNERS_MODE : posé`. La clé fabriquée n'est jamais affichée : elle reste sur le serveur.
Retour : la même commande avec `-f valeur=off` (possible même si les services ne démarrent plus). La clé reste au fichier, sans effet.

## 3. Recevoir les apporteurs

```bash
gh workflow run liaison-reglages.yml --ref main -f action=allumer -f interrupteur=CRM_PARTNERS_RESEAU_APPORTEUR_SYNCHRO -f confirmation=OUI
```

La route `reseau-apporteur-synchro` est ouverte au site par défaut. Le site envoie alors sa liste entière.
À lire : `réglage : CRM_PARTNERS_RESEAU_APPORTEUR_SYNCHRO : ALLUMÉ`, aucune ligne `SANS EFFET`, puis, étape 6 en lecture, `apporteurs connus : oui`.
Retour : la même commande avec `action=eteindre`.

## 4. Mode `actif`

```bash
gh workflow run liaison-pose.yml --ref main -f action=poser -f reglage=CRM_PARTNERS_MODE -f valeur=actif -f confirmation=OUI
```

Une seule clé entrante suffit (il n'en faut deux que si l'une est la clé d'essai). Retour : `valeur=essai`, ou `valeur=off`.

## 5. Compléments d'entreprise

```bash
gh workflow run liaison-pose.yml --ref main -f action=poser -f reglage=CRM_PARTNERS_SITE_ROUTES -f valeur=reseau-complement-entreprise -f confirmation=OUI
gh workflow run liaison-reglages.yml --ref main -f action=allumer -f interrupteur=CRM_PARTNERS_RESEAU_COMPLEMENT_ENTREPRISE -f confirmation=OUI
```

La première commande doit dire `ouvert au site dès ce réglage : reseau-apporteur-synchro` seulement (allumée à l'étape 3) ; les compléments
n'ouvrent qu'à la seconde.

Plafond : 100 compléments par apporteur et par 24 heures (`CRM_PARTNERS_RESEAU_COMPLEMENT_PLAFOND`), puis 429 et une alerte à la cloche.
Retour : `action=eteindre` sur l'interrupteur. Aucun atelier ne retire une route : éteindre l'interrupteur suffit à fermer.

## 6. Ouvrir le type « entreprises »

```bash
gh workflow run segment-entreprises.yml --ref main -f action=etat
```

À lire : `type entreprises : fermé`, `campagnes dans cet espace : oui` (sinon l'atelier vise un autre espace que celui des campagnes), `apporteurs connus : oui`, `apporteurs sans adresse connue : aucun`. Sinon, ne pas ouvrir.

Liste complète :

```bash
gh workflow run segment-entreprises.yml --ref main -f action=ouvrir -f phrase=complete -f confirmee_par=proprietaire -f confirmee_le=<AAAA-MM-JJ> -f confirmation=OUI
```

Liste reçue en entier, des apporteurs sans SIREN étant acceptés :

```bash
gh workflow run segment-entreprises.yml --ref main -f action=ouvrir -f phrase=exceptions -f confirmee_par=proprietaire -f exceptions_par=proprietaire -f confirmee_le=<AAAA-MM-JJ> -f confirmation=OUI
```

À lire : `commande : ouvert (journalisé)`. La date est celle de la confirmation par le site, 30 jours au plus.
Retour, à tout moment : `gh workflow run segment-entreprises.yml --ref main -f action=fermer` (`type entreprises : fermé`).

**Limite, pour tout apporteur, avec ou sans SIREN.** Le CRM ne garde de lui que l'empreinte de ses adresses ; la liste des apporteurs ne porte aucun
SIREN. Son adresse est toujours écartée. Son entreprise
et son domaine professionnel ne le sont que si le CRM connaît une adresse qui le désigne (la sienne sur une fiche, ou une adresse générale de
son domaine). Une messagerie grand public ne désigne aucune entreprise.
Sinon, ses collègues peuvent recevoir un message. Pour écarter toute l'entreprise, le site l'envoie, par son SIREN, dans la liste « à ne pas
démarcher » : elle est relue avant chaque envoi, type ouvert compris.

## Tout arrêter

1. `segment-entreprises.yml`, `action=fermer`.
2. `liaison-pose.yml`, `reglage=CRM_PARTNERS_MODE`, `valeur=off`.
   Si cet atelier refuse (clé du serveur absente ou changée) : `liaison-reglages.yml`, `action=eteindre`, pour chaque interrupteur `CRM_PARTNERS_*` allumé.

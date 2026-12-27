# Essais de la recette finale V1-V2 (27/12/2026)

Scripts Playwright joués à la main contre la vraie application, sur une base JETABLE et des données inventées. Ils écrivent en base : jamais ailleurs qu'en local
(`session.mjs` et `semer.php` refusent une autre adresse). La CI ne les joue pas.

**Montage** (détail des réglages : `RECETTE-FINALE-V1-V2-2026-12-27.md`, § 1)

1. Copier ce dossier hors du dépôt, dans `essai/scripts/` : captures et sessions s'écrivent dans `essai/`. Créer `essai/captures/`.
2. Tout lancer dans un espace réseau fermé (`unshare -n`, boucle locale seule, plus `192.0.2.10`) : PostgreSQL 16, Redis, API, file d'attente, console.
3. Migrer, jouer les semis de référence (sans `DemoCompaniesSeeder`), puis, depuis `backend/` : `E2E_PASSWORD=… php …/semer.php`,
   `php artisan crm:remplir-cle-personne`, `crm:joignabilite:calculer --workspace=axion-ia`, `coverage:refresh-matrix`.
4. `node serveur.mjs <dossier de la console construite>` sert la console et l'API sur `http://127.0.0.1:5180`.
5. Écrire `ids.json` : identifiants `cie` (Société Fictive A07), `evt`, `fed`, `pro`, `med`, `jou`, `site`, et `pers` (clé d'une personne de A08).

**Scripts** (argument : largeur, 1440 ou 390, sauf mention)

| Script | Ce qu'il joue |
|---|---|
| `balayage.mjs <compte>` | 49 écrans aux deux largeurs : débordement, erreurs, requêtes extérieures, axe (propriétaire). `DEPOT` = racine du dépôt |
| `conflits.mjs` | deux personnes modifient la même chose, sept écrans |
| `pertes.mjs` | partir avec une saisie non enregistrée, quatorze cas |
| `journaliste.mjs` | opposition d'un journaliste : annulation, panne, hors réseau, session expirée, deux à la fois, rôles |
| `joign.mjs <A09>`, `suite.mjs` | joignabilité avant et après opposition ; import ; rattachement ; fiche vue par un collaborateur |
| `listes.mjs <compte> <largeur>`, `cies.mjs`, `noms.mjs "<Prénom Nom>" "<Prénom>\|<Nom>"` | recherche, filtres, pages, comparés à la base |
| `gestes.mjs <largeur> [choix] [compte]`, `fin.mjs`, `divers.mjs` | notes, rappels, doublons, demandes de droits, listes, segments, secteurs, échanges, tâches |
| `roles.mjs` | invitation, rôles, déconnexion, écritures refusées, autre espace |
| `sites.mjs`, `faux-site.py`, `faux-dns.py` | site de collecte sur un faux annuaire local : ajout, analyse, recette, essai. Aucun passage réel |
| `volume.sql`, `vol.mjs` | 200 000 entreprises inventées, durées des listes |

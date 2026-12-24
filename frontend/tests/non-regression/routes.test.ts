/**
 * NR-20 (côté frontend) — chaque appel d'API de l'écran vise une route qui existe.
 *
 * La photo des routes du serveur est rangée par le filet Pest :
 * `backend/tests/Feature/NonRegression/instantanes/nr20-routes.json`. Ce test
 * relève, dans `src/`, tous les appels `api.get|post|put|patch|delete(...)` à
 * chemin lisible et exige qu'ils tombent sur une route de la photo (méthode et
 * chemin, paramètres `{x}` et `${...}` compris).
 *
 * Les écarts déjà présents sont FIGÉS dans `ECARTS_CONNUS` : le filet constate,
 * il ne corrige pas. Ajouter un NOUVEL appel sans route fait rougir ; corriger
 * un écart connu oblige à le retirer de la liste.
 */
import { readFileSync, readdirSync, statSync } from 'node:fs';
import { join, resolve } from 'node:path';
import { describe, expect, it, vi } from 'vitest';
import { sectionsDeNavigation, fileLinkedinDisponible } from '@/components/layout/Sidebar';
import { api } from '@/lib/api';

const RACINE = resolve(__dirname, '../..');
const PHOTO = resolve(RACINE, '../backend/tests/Feature/NonRegression/instantanes/nr20-routes.json');

/** Appels sans route dans la photo à la date du filet (R0). À ne faire que BAISSER. */
// POST propositions/{id}/{action} : le dernier segment est choisi à l'exécution (accepter ou refuser) ;
// le relevé statique ne peut pas le résoudre, ce n'est pas une route manquante.
// Filet modifié : pourquoi. DM2-CNF : écrans de conformité et de réglages d'Envoi. Les appels `/envoi/…` ne partent
// que si Envoi est actif (absent en production : routes gardées). Tous sont
// servis par le faux serveur de la démo ; les routes serveur viendront au lot serveur d'Envoi, qui retirera ces lignes.
// Filet modifié : pourquoi. DM0-COQ (#392) : feu et compteurs de l'espace Envoi. Ces appels ne partent que si
// Envoi est actif (absent en production) et sont servis par le faux serveur de la démo ; la route serveur est
// prévue au lot S/Envoi, qui retirera ces deux lignes.
// Filet modifié : pourquoi. DM2-ASS (#404) : création de campagne et messages types d'Envoi. Ces appels ne
// partent que sur les pages d'Envoi (gardées : introuvables tant qu'Envoi est absent, donc en production) et sont
// servis par le faux serveur de la démo (`demo/handlers/envoi/creation.handlers.ts`), selon le contrat
// `backend/openapi/envoi/creation.yaml`. Les routes serveur viennent avec les lots serveur d'Envoi, qui retireront
// ces lignes. La liste reste exacte : tout AUTRE appel sans route fait toujours rougir.
// Filet modifié : pourquoi. DM1-CON (#396) : ajout rapide, import, modifier, retirer, restaurer, export, appel et
// rappel des contacts. Ces appels ne partent que si le serveur annonce les gestes (`gestes_fiches` dans les
// compteurs du hub, `fiche` dans l'historique d'une personne), ce que le vrai serveur ne fait pas : en production
// la page reste celle d'avant ; la démo les sert. Les routes serveur sont prévues au lot serveur du CRM, qui
// retirera ces lignes. Le filet reste strict : tout AUTRE appel sans route fait toujours rougir.
// Filet modifié : pourquoi. DM2-REP (#394) : boîte des réponses d'Envoi (liste, raccourcis, lecture, classer,
// rattacher, créer une fiche, répondre). Ces appels ne partent que si Envoi est actif (absent en production :
// la route répond « Page introuvable », garde `routes-envoi-gardees`) et sont servis par le faux serveur de la
// démo (`src/demo/handlers/envoi/reponses.handlers.ts`, contrat `backend/openapi/envoi/reponses.yaml`) ; la route
// serveur est prévue au lot S/Envoi, qui retirera ces sept lignes. La liste reste FERMÉE : tout autre appel
// sans route fait toujours rougir.
// Filet modifié : pourquoi. DM2-CAM (#401) : liste, calendrier et suivi des campagnes d'Envoi. Ces appels ne
// partent que si Envoi est actif (absent en production) et sont servis par le faux serveur de la démo ; le lot
// serveur d'Envoi retirera ces quatre lignes. La liste reste figée et exacte.
// Filet modifié : pourquoi. DM1-ACC (#399) : Mes tâches et Affaires. Ces appels ne partent qu'en démo
// (`VITE_DEMO`, figé au build) : hors démo, donc en production, /taches et /affaires gardent leur page
// « en attente » et le tableau de bord n'a pas d'onglets. La démo les sert ; le lot serveur du CRM reprendra
// le contrat et retirera ces lignes (G2-A et G2-D en ont déjà retiré : « Mes tâches » et « Affaires » sont servis par le serveur). La liste reste fermée : tout autre appel sans route fait toujours rougir.
// Filet modifié : pourquoi. DM2-PIL : résultats, santé, chercher un envoi et feu vert d'Envoi. Mêmes raisons que
// ci-dessus (Envoi absent en production, servi par la démo) ; la route serveur arrive avec le lot serveur d'Envoi.
// Filet modifié : pourquoi. R18 : page Réputation d'Envoi, deux appels (lecture, saisie) vers les routes R17 ; la photo NR-20 ne liste aucune route Envoi (module absent en production), mêmes raisons que DM2-PIL. Liste toujours fermée.
// Filet modifié : pourquoi. DM1-COM : code reçu par e-mail, appareils de confiance, codes de secours et export du
// registre des oppositions. Servis par le faux serveur de la démo ; les routes serveur sont prévues aux lots S3 et
// S12 (authentification par code e-mail) et au lot RGPD, qui retireront ces lignes.
// Filet modifié : pourquoi. DM1-ATR (#393) : « Annuler la fusion » des doublons. Cet appel ne part que si la
// liste des doublons annonce `meta.fusions_recentes`, ce que le vrai serveur n'envoie pas (il annule par la
// commande `crm:doublons:fusionner --annuler`) : en production, aucun bouton ne l'appelle ; la démo le sert
// (`src/demo/handlers/crm/a-traiter.handlers.ts`). La route serveur est prévue au lot serveur du CRM, qui
// retirera cette ligne. La liste reste FERMÉE : tout autre appel sans route fait toujours rougir.
// Filet modifié : pourquoi. F-SEQ : liste, fiche, pause et reprise des séquences d'Envoi. Ces appels ne partent que
// si Envoi est actif (absent en production) et sont servis par le faux serveur de la démo ; les routes serveur
// existent (T-SEQ) mais la photo NR-20 n'est pas régénérée (elle ne liste aucune route Envoi). Les quatre lignes
// restent. La liste reste FERMÉE : tout autre appel sans route fait toujours rougir.
// Filet modifié : pourquoi. ENV-ECARTEES et ENV-REPUTATION-N : écran Adresses écartées (lecture) et saisie groupée de réputation (lot). Les routes serveur existent (conformite.php, reputation.php) mais la photo NR-20 ne liste aucune route Envoi (module absent en production), mêmes raisons que R18. Liste toujours fermée, aucune ligne retirée.
// Filet modifié : pourquoi. Lot 4 (Accueil) : « Réponses sur 30 jours » lit `GET /envoi/resultats/courbe`. La route serveur existe (`backend/routes/envoi/resultats.php`, `users.manage`) mais la photo NR-20 ne liste aucune route Envoi (module absent en production), mêmes raisons que `GET /envoi/resultats`. Une ligne ajoutée, aucune retirée ; la liste reste FERMÉE.
// Filet modifié : pourquoi. Opposer un numéro : l'écran demande d'abord combien de fiches le portent (`POST /envoi/opposition/apercu-numero`, `backend/routes/envoi/conformite.php`). La photo NR-20 ne liste aucune route Envoi (module absent en production). Une ligne ajoutée, aucune retirée ; la liste reste FERMÉE.
const ECARTS_CONNUS: string[] = [
  'POST /api/v1/doublons/fusions/{p}/annuler',
  // DM2-CAM — liste, calendrier et suivi des campagnes.
  'GET /api/v1/envoi/campagnes',
  'GET /api/v1/envoi/campagnes/calendrier',
  'GET /api/v1/envoi/campagnes/{p}',
  'GET /api/v1/envoi/campagnes/{p}/destinataires',
  // DM2-CNF — conformité, réglages, page publique de désinscription.
  'GET /api/v1/envoi/alertes',
  'GET /api/v1/envoi/carnet',
  'GET /api/v1/envoi/opposition',
  'GET /api/v1/envoi/opposition/export',
  'GET /api/v1/envoi/reglages/alertes',
  'GET /api/v1/envoi/reglages/apercu',
  'GET /api/v1/envoi/reglages/connexion-crm',
  'GET /api/v1/envoi/reglages/identite',
  'GET /api/v1/envoi/reglages/regles',
  'POST /api/v1/envoi/alertes/{p}/regler',
  'POST /api/v1/envoi/carnet',
  'POST /api/v1/envoi/opposition',
  'POST /api/v1/envoi/puis-je-ecrire',
  'POST /api/v1/envoi/reglages/alertes/test',
  'POST /api/v1/envoi/reglages/connexion-crm/tester',
  'PUT /api/v1/envoi/reglages/absence',
  'PUT /api/v1/envoi/reglages/alertes',
  'PUT /api/v1/envoi/reglages/identite',
  'PUT /api/v1/envoi/reglages/regles',
  // DM2-PIL — résultats, santé, chercher un envoi, feu vert.
  'GET /api/v1/envoi/envois/chercher',
  'GET /api/v1/envoi/feu-vert',
  'GET /api/v1/envoi/resultats',
  'GET /api/v1/envoi/resultats/courbe',
  'GET /api/v1/envoi/sante',
  'POST /api/v1/envoi/feu-vert/{p}/fait',
  'POST /api/v1/envoi/sante/test',
  // R18 — page Réputation (routes serveur R17, `reputation.yaml`) : la photo NR-20 ne contient aucune route Envoi (module absent en production), comme pour DM2-PIL ci-dessus.
  'GET /api/v1/envoi/reputation',
  'GET /api/v1/envoi/adresses-ecartees',
  'POST /api/v1/envoi/reputation/constats/lot',
  'POST /api/v1/envoi/reputation/constats',
  'GET /api/v1/envoi/compteurs',
  'GET /api/v1/envoi/etat',
  'GET /api/v1/envoi/reponses',
  'GET /api/v1/envoi/reponses/raccourcis',
  'GET /api/v1/envoi/reponses/{p}',
  // Filet modifié : pourquoi — RR-6D : appel littéral de « Annuler le classement » (écran Traitées), route serveur RR-6B ; même cas que « classer » ci-dessous (module Envoi absent de la photo NR-20), servi par la démo.
  'POST /api/v1/envoi/reponses/{p}/annuler',
  'POST /api/v1/envoi/reponses/{p}/classer',
  'POST /api/v1/envoi/reponses/{p}/creer-fiche',
  'POST /api/v1/envoi/reponses/{p}/rattacher',
  'POST /api/v1/envoi/reponses/{p}/repondre',
  'GET /api/v1/rgpd/oppositions/export',
  'POST /api/v1/crm/propositions/{p}/{p}',
  // V2-15b — pilotage d'un passage (pause / reprise / arrêt) : l'action est une variable côté écran ; les 3 routes existent côté serveur (nr20-routes.json).
  'POST /api/v1/collecte/passages/{p}/{p}',
  // DM2-ASS — création de campagne.
  'GET /api/v1/envoi/creation/boites',
  'GET /api/v1/envoi/creation/cibles',
  'GET /api/v1/envoi/creation/contexte',
  'GET /api/v1/envoi/creation/destinataires-exemples',
  'POST /api/v1/envoi/creation/champs',
  'POST /api/v1/envoi/brouillons',
  'PUT /api/v1/envoi/brouillons/{p}/etapes/{p}',
  'POST /api/v1/envoi/brouillons/{p}/test',
  'POST /api/v1/envoi/brouillons/{p}/validation/code',
  'POST /api/v1/envoi/brouillons/{p}/valider',
  'POST /api/v1/envoi/campagnes/{p}/annuler-validation',
  // DM2-ASS — messages types.
  'GET /api/v1/envoi/messages',
  'POST /api/v1/envoi/messages',
  'PUT /api/v1/envoi/messages/{p}',
  'POST /api/v1/envoi/messages/apercu',
  'POST /api/v1/envoi/messages/controler',
  'POST /api/v1/envoi/messages/suggestion',
  'POST /api/v1/envoi/messages/test',
  'POST /api/v1/envoi/messages/{p}/archivage',
  'POST /api/v1/envoi/messages/{p}/versions/{p}/restaurer',
  'POST /api/v1/envoi/messages/{p}/versions/{p}/valider',
  // S2-SOCLE (D1) — arrêt général : appel littéral dans ToutArreter.tsx ; la route serveur n'existe qu'en vague 3.
  'POST /api/v1/envoi/arret-general',
  // F-SEQ — séquences (liste, fiche, pause, reprise).
  'GET /api/v1/envoi/sequences',
  'GET /api/v1/envoi/sequences/{p}',
  'POST /api/v1/envoi/sequences/{p}/pause',
  'POST /api/v1/envoi/sequences/{p}/reprise',
  // F-FV — décision finale du feu vert : appel littéral dans DecisionFeuVert.tsx ; la route serveur
  // (K17-FV) est en vague 3 et le filet ne lit pas le contrat d'Envoi.
  // Filet modifié : pourquoi — un nouvel appel littéral à une route absente du filet d'origine, figé comme les autres.
  'POST /api/v1/envoi/feu-vert/decision',
  // F-LN — import des listes de refus : appel littéral dans ImportListeRefus.tsx ; la route serveur est la PR #573 (P1-LN-B).
  // Filet modifié : pourquoi — un nouvel appel littéral à une route absente du filet d'origine, servi par le faux serveur de la démo.
  'POST /api/v1/envoi/opposition/apercu-numero',
  'POST /api/v1/envoi/opposition/import',
  // F3-B2 — ajout d'une boîte (code puis mot de passe) : appels littéraux dans AjoutBoite.tsx ; routes servies par F3-B1 (#705).
  // Filet modifié : pourquoi — écart décidé par le pilotage (escalade de #680, tranchée par le fondateur), deux entrées seulement.
  'POST /api/v1/envoi/boites',
  'POST /api/v1/envoi/boites/ajout/code',
  // V1-43 — analyse d'un site et création avec Claude : routes écrites par la PR #872 (branche claude/v1-41-43-essai),
  // pas encore intégrée ; les boutons restent grisés (MOTIF_ASSISTANCE) tant qu'elle ne l'est pas.
  // Filet modifié : pourquoi — deux appels littéraux vers des routes d'une PR sœur ; ces deux lignes partent à son intégration.
  'POST /api/v1/collecte/sites/{p}/analyse',
  'POST /api/v1/collecte/sites/{p}/recette-assistee',
];

function fichiers(dossier: string): string[] {
  return readdirSync(dossier).flatMap((nom) => {
    const chemin = join(dossier, nom);
    if (statSync(chemin).isDirectory()) return fichiers(chemin);
    return /\.(ts|tsx)$/.test(nom) ? [chemin] : [];
  });
}

function enMotif(chemin: string): RegExp {
  const sansParametres = chemin
    .split('/')
    .map((segment) => (/^\{.+\}$/.test(segment) ? '[^/]+' : segment.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')))
    .join('/');
  return new RegExp(`^${sansParametres}$`);
}

function appels(): { cle: string; methode: string; chemin: string }[] {
  const trouves = new Map<string, { cle: string; methode: string; chemin: string }>();
  for (const fichier of fichiers(join(RACINE, 'src'))) {
    const source = readFileSync(fichier, 'utf8');
    const motif = /\bapi\.(get|post|put|patch|delete)\s*(?:<[^>(]*(?:<[^>]*>[^>(]*)*>)?\(\s*([`'"])([^`'"]*)\2/g;
    for (const m of source.matchAll(motif)) {
      const methode = (m[1] ?? '').toUpperCase();
      let chemin = (m[3] ?? '').replace(/\$\{[^}]*\}/g, '{p}').split('?')[0] ?? '';
      if (!chemin.startsWith('/')) continue;
      chemin = `/api/v1${chemin}`.replace(/\/+$/, '');
      const cle = `${methode} ${chemin}`;
      trouves.set(cle, { cle, methode, chemin });
    }
  }
  return [...trouves.values()];
}

describe('NR-20 : les appels du frontend visent des routes du serveur', () => {
  const photo = JSON.parse(readFileSync(PHOTO, 'utf8')) as string[];
  const routes = photo.map((ligne) => {
    const [methode, reste] = ligne.split(' | ')[0]!.split(' ');
    return { methode: methode!, motif: enMotif(reste!) };
  });

  it('la photo des routes du serveur est lisible et non vide', () => {
    expect(routes.length).toBeGreaterThan(150);
  });

  it('le relevé voit les appels du frontend (témoin de couverture)', () => {
    expect(appels().length).toBeGreaterThan(80);
  });

  it('chaque appel a sa route (hors écarts connus figés)', () => {
    const sansRoute = appels()
      .filter((a) => !routes.some((r) => r.methode === a.methode && r.motif.test(a.chemin)))
      .map((a) => a.cle)
      .sort();
    expect(sansRoute).toEqual([...ECARTS_CONNUS].sort());
  });
});

describe('LI-D2 : route et entrée de menu de la file LinkedIn', () => {
  const FEATURES = { console_v2: true, universes: { business: true, vivier: true } };
  const chemins = (linkedin: boolean) => sectionsDeNavigation(FEATURES, true, linkedin).flatMap((s) => s.items.map((i) => i.to));

  it('la garde des routes connaît /prospection-linkedin', () => {
    const arbre = readFileSync(resolve(RACINE, 'src/app/routeTree.tsx'), 'utf8');
    expect(arbre).toMatch(/path: '\/prospection-linkedin'/);
    expect(arbre).toMatch(/FileLinkedinPage/);
  });

  it('menu absent par défaut et quand la file répond 404', async () => {
    expect(chemins(false)).not.toContain('/prospection-linkedin');
    vi.spyOn(api, 'get').mockRejectedValueOnce({ isAxiosError: true, response: { status: 404 } });
    expect(await fileLinkedinDisponible()).toBe(false);
  });

  it('menu absent sur toute autre erreur (échec fermé)', async () => {
    vi.spyOn(api, 'get').mockRejectedValueOnce({ isAxiosError: true, response: { status: 500 } });
    expect(await fileLinkedinDisponible()).toBe(false);
  });

  it('menu présent quand la file répond', async () => {
    vi.spyOn(api, 'get').mockResolvedValueOnce({ data: {} });
    expect(await fileLinkedinDisponible()).toBe(true);
    expect(chemins(true)).toContain('/prospection-linkedin');
  });
});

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
// Filet modifié : pourquoi. #1141 a régénéré la photo NR-20, qui liste maintenant les routes `envoi` et celles des sites de collecte : 77 écarts
// n'en sont plus et sortent d'ici, comme la règle le demande (« corriger un écart connu oblige à le retirer »). La garde est donc plus stricte.
const ECARTS_CONNUS: string[] = [
  'POST /api/v1/doublons/fusions/{p}/annuler',
  'GET /api/v1/rgpd/oppositions/export',
  'POST /api/v1/crm/propositions/{p}/{p}',
  // V2-15b — pilotage d'un passage (pause / reprise / arrêt) : l'action est une variable côté écran ; les 3 routes existent côté serveur (nr20-routes.json).
  'POST /api/v1/collecte/passages/{p}/{p}',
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

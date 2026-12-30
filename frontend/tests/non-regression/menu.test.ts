/**
 * NR-21 bis — le menu latéral d'aujourd'hui : chaque entrée (cible et libellé)
 * existe toujours. C'est la photo « menu identique à aujourd'hui » du plan 30
 * (risque n° 1) : l'écran de Will en production ne change pas sans que ce test
 * le dise. Lecture STATIQUE du registre du menu (`navigationRegistre.ts`).
 *
 * Filet modifié : pourquoi — le lot DM0-COL (#389) a renommé l'entrée « /campaigns » en « /collectes »
 * (libellé « Collectes » inchangé ; l'ancienne adresse redirige). Voulu.
 *
 * Filet modifié : pourquoi — V1-28 : menu lu d'un registre (lecture des deux fichiers) ; l'entrée « Entreprises en
 * Roumanie » est retirée VOULUE (l'adresse redirige vers /companies?pays=RO, décision du responsable du projet, maquette M-A).
 *
 * Filet modifié : pourquoi — V1-28, menu intermédiaire (équipe du 16/12, 13-DECISIONS § 3.2) : libellés en français simple
 * (Accueil, Segments, Passages, Collectes d’entreprises, Envois et retombées, État des serveurs du CRM) ; adresses inchangées.
 *
 * Filet modifié : pourquoi — V1-34 : « /scraper-runs » (Passages) devient « /collecte/passages », et V1-32 ajoute « /collecte »
 * (Vue d’ensemble). L’ancienne adresse redirige (testée). Voulu.
 *
 * Filet modifié : pourquoi — un seul écran Médias (décision du responsable du projet, 28/12/2026) : l’entrée « /media » devient
 * « /medias », qui contient tout ; l’ancienne adresse redirige avec ses filtres (testée). Voulu.
 *
 * Filet modifié : pourquoi — l'ancienne barre latérale (`Sidebar.tsx`), qui n'était plus affichée nulle part, est retirée
 * (demandé le 30/12/2026) ; les entrées attendues sont inchangées, toutes lues du registre.
 *
 * Retirer ou renommer une entrée fait rougir ; en AJOUTER est permis (le lot
 * DM0-COQ ajoutera le sélecteur de produit sans toucher aux entrées du CRM).
 */
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { describe, expect, it } from 'vitest';

// V1-28 : le menu est lu d'un registre.
const SOURCE = readFileSync(resolve(__dirname, '../../src/components/layout/navigationRegistre.ts'), 'utf8').replace(/\/\/.*$/gm, '');

const ENTREES_ATTENDUES: [string, string][] = [
  ['/', 'Accueil'], ['/admin/observability', 'État des serveurs du CRM'], ['/audiences', 'Segments'],
  ['/audit-logs', 'Journal des actions'], ['/collectes', 'Collectes d’entreprises'], ['/collecte/sites', 'Sites de commerciaux'], ['/companies', 'Entreprises'],
  ['/a-traiter', 'À traiter'], ['/console/contacts', 'Contacts'],
  ['/console/lettre-et-guide', 'Newsletter et guide'],
  ['/console/vivier', 'Candidats'], ['/contacts', 'Contacts'], ['/coverage', 'Carte de France'],
  ['/evenements', 'Événements'], ['/federations', 'Fédérations et ordres'],
  ['/journalists', 'Journalistes'], ['/listes', 'Listes'],
  ['/llm/proxy-providers', 'Serveurs relais'], ['/llm/rotations', 'Rotation des accès'],
  ['/llm/router', 'Moteurs d’IA'], ['/medias', 'Médias'], ['/presse/envois', 'Envois et retombées'],
  ['/rgpd/ai-act', 'Registre de l’IA'], ['/rgpd/requests', 'Demandes RGPD'],
  ['/collecte', 'Vue d’ensemble'], ['/collecte/passages', 'Passages'], ['/settings', 'Paramètres'], ['/tags', 'Étiquettes'],
  ['/users', 'Utilisateurs'],
];

function presentes(): Set<string> {
  return new Set([...SOURCE.matchAll(/to:\s*'([^']+)',\s*label:\s*'([^']+)'/g)].map((m) => `${m[1]}|${m[2]}`));
}

describe('NR-21 bis : le menu latéral', () => {
  it('la lecture voit bien les entrées (témoin de couverture)', () => {
    expect(presentes().size).toBeGreaterThanOrEqual(30);
  });

  it('chaque entrée d’aujourd’hui (cible et libellé) existe toujours', () => {
    const vues = presentes();
    const disparues = ENTREES_ATTENDUES.filter(([to, label]) => !vues.has(`${to}|${label}`)).map(([to, label]) => `${to} « ${label} »`);
    expect(disparues).toEqual([]);
  });
});

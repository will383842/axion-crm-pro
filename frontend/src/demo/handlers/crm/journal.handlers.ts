/** Démo du journal du CRM (L8-08) : lignes fictives, même contrat que `backend/openapi/crm/journal.yaml`. */
import { http, HttpResponse, type HttpHandler } from 'msw';
import { demoDb } from '../../base';
import { ilYa } from '../../horloge';
import { api, delai, repondreEtatForce } from '../../outils';

const MODELES: Array<[string, string, Record<string, unknown>]> = [
  ['connexion', 'user', { methode: 'mot_de_passe', appareil: 'Firefox sur Windows' }],
  ['role.change', 'user', { avant: 'viewer', apres: 'operator' }],
  ['contact.modifie', 'contact', { champs: 'fonction' }],
  ['sessions.fermees', 'user', { portee: 'soi' }],
  ['liste_manuelle.creee', 'liste_manuelle', {}],
];

function lignes() {
  const equipe = demoDb.utilisateurs.tous();
  return Array.from({ length: 70 }, (_, i) => {
    const [action, type, details] = MODELES[i % MODELES.length]!;
    const u = equipe[i % equipe.length]!;
    return { id: 70 - i, le: ilYa(i, 9, 15), acteur: { id: u.id, nom: u.name }, action, ressource: { type, id: type === 'user' ? u.id : String(100 + i) }, details };
  });
}

export const handlers: HttpHandler[] = [
  http.get(api('/crm/journal'), async ({ request }) => {
    await delai();
    const force = await repondreEtatForce(request, { data: [], suivant: null });
    if (force) return force;
    const p = new URL(request.url).searchParams;
    const [acteur, action, du, au, avant] = ['acteur', 'action', 'du', 'au', 'avant'].map((c) => p.get(c));
    const suite = lignes().filter((l) =>
      (!acteur || l.acteur.id === acteur) && (!action || l.action === action) &&
      (!du || l.le.slice(0, 10) >= du) && (!au || l.le.slice(0, 10) <= au) && (!avant || l.id < Number(avant)));
    const page = suite.slice(0, 50);
    return HttpResponse.json({ data: page, suivant: suite.length > 50 ? String(page.at(-1)!.id) : null });
  }),
];

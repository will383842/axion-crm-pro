/**
 * Faux serveur de « Mes relations LinkedIn » : contrôle à blanc, import, liste, gestes, téléchargement. Personnes inventées, profils sur un
 * domaine réservé `.test`. La règle de doublon est SIMPLIFIÉE (le vrai classement est fait par le serveur).
 */
import { http, HttpResponse, type HttpHandler } from 'msw';
import type { Comptes, Etat, Fiche, LigneRelation, Notice, Relation } from '@/features/relations-linkedin/api';
import { api, delai, erreur, normaliser, repondreEtatForce } from '../../outils';

const profil = (nom: string): string => `https://profil.example.test/in/${normaliser(nom).replace(/[^a-z]+/g, '-')}`;
const relation = (id: number, etat: Etat, prenom: string, nom: string, relation_le: string): Relation => ({
  id, etat, prenom, nom, relation_le, lien: profil(`${prenom} ${nom}`), contact_id: etat === 'rattachee' ? id : null,
  company_id: etat === 'rattachee' ? 1 : null, organisation: etat === 'rattachee' ? 'Atelier Démonstration' : null,
});

const notice: Notice = {
  pret: true, manques: [], responsable: 'Société de démonstration', contact: 'contact@example.test', page: 'https://crm.example.test/notice-collecte',
  paragraphe: [
    'Texte de démonstration : le dirigeant garde votre prénom, votre nom, le lien de votre profil et la date de mise en relation.',
    'Vous pouvez vous y opposer en écrivant à l’adresse de contact.',
  ],
};

const fiche = (r: Relation): Fiche => ({ id: 900 + r.id, prenom: r.prenom, nom: r.nom, fonction: 'Responsable des achats', organisation: 'Atelier Démonstration', profil: 'aucun' });

/** Applique un geste à une relation de la démo ; `null` la retire de la liste. */
const changer = (id: number, plus: Partial<Relation> | null) => {
  relations = plus === null ? relations.filter((r) => r.id !== id) : relations.map((r) => (r.id === id ? { ...r, ...plus } : r));
  return HttpResponse.json({ etat: plus === null ? 'retiree' : (plus.etat ?? 'rattachee') });
};
const rattachee = (id: number, organisation: string): Partial<Relation> => ({ etat: 'rattachee', contact_id: 900 + id, company_id: 1, organisation });

let relations: Relation[] = [
  relation(1, 'a_rattacher', 'Camille', 'Vidal', '2026-11-18'),
  relation(2, 'a_rattacher', 'Hugo', 'Marchand', '2026-10-02'),
  relation(3, 'a_rattacher', 'Noémie', 'Delorme', '2025-06-24'),
  relation(4, 'a_trancher', 'Julie', 'Perrin', '2026-09-09'),
  relation(5, 'rattachee', 'Paul', 'Morin', '2024-03-15'),
];

const vide: Comptes = { total: 0, nouvelles: 0, a_verifier: 0, deja_crm: 0, deja_presse: 0, deja_la: 0, repetees: 0, refusees: 0, illisibles: 0, homonymes: 0, plusieurs_fiches: 0 };

function classer(lignes: LigneRelation[]) {
  const comptes: Comptes = { ...vide, total: lignes.length };
  const listes = { refusees: [] as number[], illisibles: [] as number[], repetees: [] as number[], a_verifier: [] as number[], dates_illisibles: [] as number[] };
  const nouvelles: LigneRelation[] = [];
  const vus = new Set<string>();
  for (const l of lignes) {
    const nom = normaliser(`${l.prenom} ${l.nom}`);
    const cle = l.url || nom;
    if (cle === '') { comptes.illisibles += 1; listes.illisibles.push(l.ligne); }
    else if (vus.has(cle)) { comptes.repetees += 1; listes.repetees.push(l.ligne); }
    else if (relations.some((r) => normaliser(`${r.prenom} ${r.nom}`) === nom)) comptes.deja_la += 1;
    else { comptes.nouvelles += 1; nouvelles.push(l); }
    vus.add(cle);
  }
  return { nouvelles, reponse: { empreinte: 'd'.repeat(64), comptes, ...listes } };
}

export const handlers: HttpHandler[] = [
  http.get(api('/crm/relations-linkedin'), async ({ request }) => {
    await delai();
    const compteurs = { a_rattacher: 0, a_trancher: 0, rattachee: 0 };
    const force = await repondreEtatForce(request, { data: [], total: 0, page: 1, per_page: 50, compteurs, notice });
    if (force) return force;
    for (const r of relations) compteurs[r.etat] += 1;
    const url = new URL(request.url);
    const q = normaliser(url.searchParams.get('q') ?? '');
    const sens = url.searchParams.get('tri') === 'ancien' ? 1 : -1;
    const trouvees = relations
      .filter((r) => r.etat === (url.searchParams.get('etat') ?? 'a_rattacher') && normaliser(`${r.prenom} ${r.nom}`).includes(q))
      .sort((a, b) => sens * (a.relation_le ?? '').localeCompare(b.relation_le ?? ''));
    const page = Number(url.searchParams.get('page') ?? 1);
    return HttpResponse.json({ data: trouvees.slice((page - 1) * 50, page * 50), total: trouvees.length, page, per_page: 50, compteurs, import_ouvert: true, notice });
  }),

  http.post(api('/crm/relations-linkedin/controle'), async ({ request }) => {
    await delai();
    const { lignes } = (await request.json()) as { lignes: LigneRelation[] };
    return HttpResponse.json(classer(lignes).reponse);
  }),

  http.post(api('/crm/relations-linkedin/importer'), async ({ request }) => {
    await delai();
    const { lignes } = (await request.json()) as { lignes: LigneRelation[] };
    const { nouvelles } = classer(lignes);
    if (nouvelles.length === 0) return erreur(409, 'deja_importe', 'Cet import est déjà fait : regardez la liste.');
    relations = [...relations, ...nouvelles.map((l, i): Relation => ({
      id: relations.length + i + 1, etat: 'a_rattacher', prenom: l.prenom, nom: l.nom, lien: l.url || null,
      relation_le: /^\d{4}-\d{2}-\d{2}$/.test(l.date) ? l.date : null, contact_id: null, company_id: null, organisation: null,
    }))];
    return HttpResponse.json({ lot: 'demo', ajoutees: nouvelles.length, reliees: 0 });
  }),

  http.get(api('/crm/relations-linkedin/export'), async () => {
    await delai();
    const lignes = relations.map((r) => `${r.prenom};${r.nom};${r.lien ?? ''}`);
    return new HttpResponse(`Prénom;Nom;Lien du profil\n${lignes.join('\n')}\n`, { headers: { 'Content-Type': 'text/csv; charset=UTF-8' } });
  }),

  http.get(api('/crm/relations-linkedin/:id/fiches'), async ({ params }) => {
    await delai();
    const r = relations.find((x) => x.id === Number(params.id));
    return r ? HttpResponse.json({ fiches: [fiche(r)], presse: false }) : erreur(404, 'introuvable', 'Cette relation n’est plus dans votre liste.');
  }),

  http.post(api('/crm/relations-linkedin/:id/rattacher'), async ({ params }) => {
    await delai();
    return changer(Number(params.id), rattachee(Number(params.id), 'Atelier Démonstration'));
  }),

  http.post(api('/crm/relations-linkedin/:id/meme-personne'), async ({ params }) => {
    await delai();
    return changer(Number(params.id), rattachee(Number(params.id), 'Atelier Démonstration'));
  }),

  http.post(api('/crm/relations-linkedin/:id/autre-personne'), async ({ params }) => {
    await delai();
    return changer(Number(params.id), { etat: 'a_rattacher' });
  }),

  http.post(api('/crm/relations-linkedin/:id/retirer'), async ({ params }) => {
    await delai();
    return changer(Number(params.id), null);
  }),
];

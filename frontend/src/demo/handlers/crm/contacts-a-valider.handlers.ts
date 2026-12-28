/**
 * Démo — « Contacts à valider » (MC-07) : contacts transmis par des apporteurs, tous INVENTÉS. Les règles sont imitées ; en vrai, le serveur fait foi.
 * Les gestes changent un statut dans `demoDb` (zone `a-valider`) : rien ne se supprime, et ils survivent à un rechargement.
 */
import { http, HttpResponse, type HttpHandler } from 'msw';
import type { ActionProposee, Candidate, ChampCompare, DecisionJournal, GesteJournal, TransmissionDetail } from '@/features/contacts-a-valider/types';
import { demoDb } from '../../base';
import { sirenInvalide, telephoneFictif } from '../../donnees/outils-donnees';
import type { Alea } from '../../graine';
import { ilYa, maintenant } from '../../horloge';
import { api, delai, paginer, repondreEtatForce } from '../../outils';

const ZONE = 'a-valider';
const LOT = '00000000-0000-4000-8000-0000000009';
const EFFACEMENT = 'effacement_dans_le_carnet';

type Champ = [champ: string, avant: string | null, transmis: string | null, effet: ChampCompare['effet']];
const champs = (liste: Champ[]): ChampCompare[] => liste.map(([champ, avant, transmis, effet]) => ({ champ, avant, origine_avant: null, transmis, apres: effet === 'rempli' ? transmis : avant, effet }));
const fiche = (id: number, entreprise: number, motif: string, liste: Champ[], plus: Partial<Candidate> = {}): Candidate => ({ id, entreprise_id: entreprise, motif, a_la_corbeille: false, protegee: false, champs: champs(liste), coordonnees_fermees: [], ...plus });

function generer(alea: Alea): { lignes: TransmissionDetail[]; decisions: DecisionJournal[] } {
  const ligne = (n: number, societe: string, qui: [string, string] | null, action: ActionProposee, plus: Partial<TransmissionDetail> = {}): TransmissionDetail => ({
    id: 5200 + n, type: qui === null ? 'entreprise' : 'entreprise_interlocuteur', statut: action === 'a_arbitrer' ? 'a_arbitrer' : 'a_valider', action_proposee: action,
    recu_le: ilYa(12 - n, 9, 12), decidee_le: null, lot_id: null, empreinte: String(5200 + n).padStart(64, '0'), alerte: null, coordonnees_fermees: [], transmis_par: 'Apporteur inconnu', apporteur: { id: 'ap-1', statut: 'actif' },
    transmis: {
      entreprise: { siren: sirenInvalide(alea), siret: null, denomination: societe, code_postal: '69002', ville: 'Lyon', site_web: `https://societe-${n}.example` },
      personne: qui === null ? null : { prenom: qui[0], nom: qui[1], fonction: 'Direction', email: `contact-${n}@example.test`, telephone: telephoneFictif(alea) },
    },
    entreprises_candidates: [], personnes_candidates: [], ...plus,
  });
  const geste = (g: string, entite: GesteJournal['entite'], entiteId: number, nom: string | null, champ: string | null = null, apres: string | null = null): GesteJournal => ({ geste: g, entite, entite_id: entiteId, nom, champ, valeur_avant: null, valeur_apres: apres, origine_avant: null, le: ilYa(1, 10, 5), par: 'Propriétaire (exemple)' });
  const decision = (id: number, plus: Partial<DecisionJournal>): DecisionJournal => ({ id, type: 'entreprise_interlocuteur', statut: 'validee', lot_id: `${LOT}01`, decidee_le: ilYa(1, 10, 5), decidee_par: 'Propriétaire (exemple)', intitule: null, entreprise_id: null, entreprise_nom: null, contact_id: null, contact_nom: null, annulable: true, gestes: [], ...plus });

  return {
    lignes: [
      ligne(1, 'Atelier Fictif', ['Camille', 'Exemple'], 'creer'),
      ligne(2, 'Menuiserie Inventée', ['Dominique', 'Fictif'], 'mettre_a_jour', {
        entreprises_candidates: [fiche(4102, 4102, 'meme_siren', [['entreprise.denomination', 'Menuiserie Inventée SARL', 'Menuiserie Inventée', 'conflit'], ['entreprise.code_postal', '69002', '69002', 'identique'], ['entreprise.ville', null, 'Lyon', 'rempli']])],
        personnes_candidates: [fiche(812, 4102, 'meme_nom_personne', [['personne.prenom', 'Dominique', 'Dominique', 'identique'], ['personne.nom', 'Fictif', 'Fictif', 'identique'], ['personne.fonction', null, 'Direction', 'rempli'], ['personne.email', null, 'contact-2@example.test', 'rempli']])],
      }),
      ligne(3, 'Garage Imaginaire', ['Alix', 'Modèle'], 'a_arbitrer', {
        entreprises_candidates: [
          fiche(4110, 4110, 'nom_ville_fort', [['entreprise.denomination', 'Garage Imaginaire', 'Garage Imaginaire', 'identique'], ['entreprise.ville', 'Lyon', 'Lyon', 'identique']], { coordonnees_fermees: ['telephone'] }),
          fiche(4111, 4111, 'nom_ville_proche', [['entreprise.denomination', 'Garage Imaginaire Nord', 'Garage Imaginaire', 'conflit'], ['entreprise.ville', 'Lyon', 'Lyon', 'identique']]),
        ],
      }),
      ligne(4, 'Fleurs de Papier', ['Sacha', 'Essai'], 'creer', { coordonnees_fermees: ['email'], apporteur: { id: 'ap-4', statut: 'suspendu' } }),
      ligne(5, 'Boulangerie Témoin', ['Morgan', 'Démo'], 'creer', { statut: 'a_arbitrer', alerte: EFFACEMENT, apporteur: null }),
      ligne(6, 'Radio Pour Rire', null, 'a_arbitrer', { type: 'media' }),
      ligne(7, 'Imprimerie Factice', ['Lou', 'Specimen'], 'creer'),
      ligne(8, 'Librairie Rêvée', ['Andrea', 'Test'], 'creer'),
      ligne(9, 'Cabinet Exemple', ['Charlie', 'Essai'], 'creer', { statut: 'opposee', transmis: null }),
    ],
    decisions: [
      decision(5188, { intitule: 'Lou Exemple', entreprise_id: 4090, entreprise_nom: 'Traiteur Factice', contact_id: 801, contact_nom: 'Lou Exemple', gestes: [geste('champ_rempli', 'entreprise', 4090, 'Traiteur Factice', 'city', 'Lyon'), geste('fiche_creee', 'personne', 801, 'Lou Exemple')] }),
      // Personne effacée : le geste reste, son nom et ses valeurs non.
      decision(5187, { entreprise_id: 4091, entreprise_nom: 'Verrerie Inventée', contact_id: 802, gestes: [geste('champ_rempli', 'personne', 802, null, 'email')] }),
      decision(5180, { statut: 'refusee', lot_id: null, decidee_le: ilYa(2, 16, 20), intitule: 'Maxime Fictif', annulable: false }),
      decision(4102, { lot_id: `${LOT}02`, decidee_le: ilYa(104, 9, 0), type: 'entreprise', intitule: 'Papeterie Fictive', entreprise_id: 3950, entreprise_nom: 'Papeterie Fictive', annulable: false, gestes: [geste('champ_rempli', 'entreprise', 3950, 'Papeterie Fictive', 'postcode', '69002')] }),
    ],
  };
}

function zone() {
  demoDb.etendre(ZONE, generer);
  return { lignes: demoDb.zone<TransmissionDetail>(ZONE, 'lignes'), decisions: demoDb.zone<DecisionJournal>(ZONE, 'decisions') };
}

const refus = (status: number, erreur: string, message: string): Response => HttpResponse.json({ erreur, message }, { status });
const introuvable = (): Response => refus(404, 'introuvable', 'Introuvable dans cet espace.');
const pageDe = <T,>(liste: T[], request: Request) => { const p = paginer(liste, request, 50); return { data: p.data, meta: { total: p.meta.total, per_page: p.meta.per_page, page: p.meta.page } }; };
const VIDE = { data: [], meta: { total: 0, per_page: 50, page: 1 } };
const nomDe = (l: TransmissionDetail): string | null => (l.transmis?.personne ? `${l.transmis.personne['prenom']} ${l.transmis.personne['nom']}` : null);

export const handlers: HttpHandler[] = [
  http.get(api('/crm/reseau/a-valider'), async ({ request }) => {
    await delai();
    const force = await repondreEtatForce(request, VIDE);
    if (force) return force;
    const q = new URL(request.url).searchParams;
    const lignes = zone().lignes.filtrer((l) => (q.get('statut') !== null ? l.statut === q.get('statut') : l.statut === 'a_valider' || l.statut === 'a_arbitrer') && (q.get('type') === null || l.type === q.get('type')));
    return HttpResponse.json(pageDe(lignes.map((l) => ({
      id: l.id, type: l.type, statut: l.statut, action_proposee: l.action_proposee, recu_le: l.recu_le, entreprise: l.transmis?.entreprise['denomination'] ?? null, personne: nomDe(l),
      candidats: l.entreprises_candidates.length + l.personnes_candidates.length, alerte: l.alerte,
    })), request));
  }),

  // AVANT `/:id`, comme sur le serveur.
  http.get(api('/crm/reseau/a-valider/journal'), async ({ request }) => {
    await delai();
    const force = await repondreEtatForce(request, VIDE);
    return force ?? HttpResponse.json(pageDe([...zone().decisions.tous()].sort((a, b) => b.decidee_le.localeCompare(a.decidee_le)), request));
  }),

  http.get(api('/crm/reseau/a-valider/:id'), async ({ params }) => {
    await delai();
    const l = zone().lignes.trouver(Number(params['id']));
    return l ? HttpResponse.json({ data: l }) : introuvable();
  }),

  http.post(api('/crm/reseau/a-valider/:id/coordonnees'), async ({ params }) => {
    await delai();
    const l = zone().lignes.trouver(Number(params['id']));
    return l ? HttpResponse.json({ data: { fermees: [] } }) : introuvable();
  }),

  http.post(api('/crm/reseau/a-valider/:id/valider'), async ({ params, request }) => {
    await delai();
    const z = zone();
    const l = z.lignes.trouver(Number(params['id']));
    if (!l) return introuvable();
    const corps = (await request.json()) as { action: string; lot_id?: string; confirme_autre_personne?: boolean };
    if (l.statut !== 'a_valider' && l.statut !== 'a_arbitrer') return refus(409, 'situation_changee', 'La situation a changé depuis l’affichage : rechargez avant de décider.');
    if (l.alerte === EFFACEMENT && corps.confirme_autre_personne !== true) return refus(409, EFFACEMENT, 'Une personne de ce carnet a demandé l’effacement de ses données. Vérifiez que celle-ci est une autre personne, puis confirmez-le ; sinon refusez la transmission. Rien n’a été écrit.');
    const lot = corps.lot_id ?? `${LOT}${l.id}`.slice(0, 36);
    const le = maintenant().toISOString();
    const [entreprise, contact] = [4500 + l.id, 6500 + l.id];
    z.lignes.modifier(l.id, { statut: 'validee', lot_id: lot, decidee_le: le });
    const commun = { valeur_avant: null, valeur_apres: null, origine_avant: null, champ: null, le, par: 'Propriétaire (exemple)' };
    const societe = l.transmis?.entreprise['denomination'] ?? null;
    z.decisions.ajouter({
      id: l.id, type: l.type, statut: 'validee', lot_id: lot, decidee_le: le, decidee_par: 'Propriétaire (exemple)', intitule: nomDe(l) ?? societe, entreprise_id: entreprise, entreprise_nom: societe, contact_id: contact, contact_nom: nomDe(l), annulable: true,
      gestes: [{ ...commun, geste: 'fiche_creee', entite: 'entreprise', entite_id: entreprise, nom: societe }, { ...commun, geste: 'fiche_creee', entite: 'personne', entite_id: contact, nom: nomDe(l) }],
    });
    return HttpResponse.json({ id: l.id, statut: 'validee', lot_id: lot });
  }),

  http.post(api('/crm/reseau/a-valider/:id/refuser'), async ({ params }) => {
    await delai();
    const z = zone();
    const l = z.lignes.trouver(Number(params['id']));
    if (!l) return introuvable();
    const le = maintenant().toISOString();
    z.lignes.modifier(l.id, { statut: 'refusee', decidee_le: le });
    z.decisions.ajouter({ id: l.id, type: l.type, statut: 'refusee', lot_id: null, decidee_le: le, decidee_par: 'Propriétaire (exemple)', intitule: nomDe(l) ?? l.transmis?.entreprise['denomination'] ?? null, entreprise_id: null, entreprise_nom: null, contact_id: null, contact_nom: null, annulable: false, gestes: [] });
    return HttpResponse.json({ id: l.id, statut: 'refusee' });
  }),

  http.post(api('/crm/reseau/a-valider/lots/:lot/annuler'), async ({ params, request }) => {
    await delai();
    const z = zone();
    const { apercu } = (await request.json()) as { apercu: boolean };
    const duLot = z.decisions.filtrer((d) => d.lot_id === params['lot']);
    if (duLot.length === 0) return introuvable();
    if (duLot.every((d) => d.statut === 'annulee')) return refus(409, 'lot_deja_annule', 'Ce lot est déjà annulé.');
    const gestes = duLot.flatMap((d) => d.gestes);
    const bilan = {
      lot: params['lot'], apercu, propositions_refermees: 0,
      remises: gestes.filter((g) => g.geste === 'champ_rempli' && g.valeur_apres !== null).map((g) => ({ entite: g.entite, entite_id: g.entite_id, nom: g.nom, champ: g.champ, valeur_actuelle: g.valeur_apres, valeur_remise: g.valeur_avant })),
      laissees: gestes.filter((g) => g.geste === 'champ_rempli' && g.valeur_apres === null).map((g) => ({ entite: g.entite, entite_id: g.entite_id, nom: g.nom, champ: g.champ, raison: 'a_la_corbeille', message: 'fiche déjà à la corbeille, laissée telle quelle' })),
      corbeille: gestes.filter((g) => g.geste === 'fiche_creee').map((g) => ({ entite: g.entite, entite_id: g.entite_id, nom: g.nom })),
    };
    if (!apercu) duLot.forEach((d) => { z.decisions.modifier(d.id, { statut: 'annulee', annulable: false }); z.lignes.modifier(d.id, { statut: 'annulee' }); });
    return HttpResponse.json(bilan);
  }),
];

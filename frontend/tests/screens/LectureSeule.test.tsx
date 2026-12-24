/**
 * R6 — un compte en LECTURE SEULE ne voit pas les gestes que le serveur lui refuserait (403) ; le propriétaire les
 * voit tous ; droits illisibles (`/auth/me` en panne) : les gestes restent, le serveur tranche.
 */
import type { ReactNode } from 'react';
import { describe, expect, it } from 'vitest';
import { screen, waitFor } from '@testing-library/react';
import type { HttpHandler } from 'msw';
import { Button } from '@/components/ui';
import { AffairesPage } from '@/features/crm/affaires/AffairesPage';
import { MesTachesPage } from '@/features/crm/taches/MesTachesPage';
import { AudienceBuilderPage } from '@/features/audiences/AudienceBuilderPage';
import { AudiencesListPage } from '@/features/audiences/AudiencesListPage';
import { EtiquettesCard } from '@/features/companies/components/EtiquettesCard';
import { TachesCrmCard } from '@/features/companies/components/TachesCrmCard';
import { ListesManuellesPage } from '@/features/listes/ListesManuellesPage';
import { ConsignerEchange } from '@/features/media/JournalPresse';
import { EnvoisPressePage } from '@/features/media/EnvoisPressePage';
import { JournalistesARattacherPage } from '@/features/media/JournalistesARattacherPage';
import { TagsManagerPage } from '@/features/tags/TagsManagerPage';
import { DoublonsPage } from '@/features/doublons/DoublonsPage';
import { PropositionsProspectsPage } from '@/features/prospects-apporteurs/PropositionsProspectsPage';
import { handlers as handlersCiblage } from '@/demo/handlers/crm/ciblage.handlers';
import { FEATURES_LES_DEUX_PRODUITS, getJson, getStatus } from '../msw/handlers';
import { renderScreen } from '../helpers/renderScreen';

const VOIR = ['companies.view', 'llm.view_usage', 'rgpd.view'];
const moi = (permissions: string[]) => getJson('/auth/me', { user: { id: 'u' }, roles: [], permissions });
const LECTEUR = moi(VOIR);
const PROPRIETAIRE = getJson('/auth/me', { user: { id: 'u' }, roles: ['owner'] });
const FICHE = { id: 1, siren: '000000000', denomination: 'Atelier Exemple', city: null, postcode: null };
const AFFAIRE = { id: 1, entreprise_id: null, entreprise: 'Atelier Exemple', titre: null, montant: 100, chance: 50, etape: 'devis', signature_prevue: null, raison_perte: null, rendez_vous: null };
const TACHE = { id: 1, titre: 'Rappeler', contexte: null, echeance: '2027-01-12', heure: null, faite: false, origine: null };

const VUE = { valeur: '38000', origine: 'collecte', site: 'site.exemple.test', url: 'https://site.exemple.test/a', passage_id: null, passage_le: null, vu_le: '2026-11-03T09:00:00Z', revu_le: '2026-11-03T09:00:00Z' };
const PROSPECT = { id: 'f-1', site: 'site.exemple.test', url: 'https://site.exemple.test/a', premiere_vue_le: '2026-11-03T09:00:00Z', champs: { nom: null, telephone: null, code_postal: VUE }, oppositions: [] };
const QUESTION = { recue_le: '2026-12-20T09:00:00Z', reporte_le: null, empreinte: 'e', decidable: true };
const propositions = (p: object) => getJson('/prospects-apporteurs/propositions', { data: [{ ...QUESTION, ...p }], totaux: { a_decider: 1, plus_tard: 0 }, page: 1, pages: 1 });

interface Cas { nom: string; ecran: ReactNode; handlers: HttpHandler[]; repere: RegExp; gestes: Array<[role: string, nom: RegExp]> }
const CAS: Cas[] = [
  { nom: 'Listes', ecran: <ListesManuellesPage />, handlers: [getJson('/listes-manuelles', { data: [] })], repere: /Aucune liste/, gestes: [['button', /Créer la liste/], ['textbox', /Nom de la liste/]] },
  { nom: 'Segments', ecran: <AudiencesListPage />, handlers: [getJson('/audiences', { data: [] })], repere: /Aucune audience/, gestes: [['button', /Nouvelle audience/], ['button', /Créer une audience/]] },
  { nom: 'Étiquettes', ecran: <TagsManagerPage />, handlers: [getJson('/tags', { data: [] })], repere: /Aucune étiquette pour/, gestes: [['button', /Nouvelle étiquette/], ['button', /Créer une étiquette/]] },
  { nom: 'Affaires', ecran: <AffairesPage />, handlers: [getJson('/crm/affaires', { aujourdhui: '2027-01-12', data: [AFFAIRE] })], repere: /Signature prévue : à définir/, gestes: [['combobox', /Déplacer Atelier/]] },
  { nom: 'Mes tâches', ecran: <MesTachesPage />, handlers: [getJson('/crm/taches', { aujourdhui: '2027-01-12', data: [TACHE], rappel_matin: false })], repere: /^Rappeler$/, gestes: [['button', /Ajouter une tâche/], ['switch', /Recevoir mes tâches/]] },
  { nom: 'Fiche média : échange', ecran: <><p>Repère</p><ConsignerEchange endpoint="/x" queryKey={['x']} /></>, handlers: [], repere: /Repère/, gestes: [['button', /Consigner/]] },
  { nom: 'Fiche entreprise : tâches', ecran: <TachesCrmCard companyId={1} />, handlers: [getJson('/companies/1/taches', { data: [{ id: 2, title: 'Relire', done: false, due_at: null }] })], repere: /^Relire$/, gestes: [['button', /Ajouter une tâche CRM/], ['button', /Marquer comme faite/]] },
  { nom: 'Fiche entreprise : étiquettes', ecran: <EtiquettesCard companyId={1} etiquettes={[{ id: 1, slug: 'vip', name: 'VIP', is_locked: false }] as never} />, handlers: [getJson('/tags', { data: [] })], repere: /VIP/, gestes: [['button', /Ajouter/], ['button', /Retirer l'étiquette/]] },
  { nom: 'Prospects à vérifier : désaccord', ecran: <PropositionsProspectsPage />, handlers: [propositions({ id: 7, type: 'conflit', champ: 'code_postal', motif: null, fiches: [PROSPECT], proposee: { ...VUE, valeur: '69001' } })], repere: /^69001$/, gestes: [['button', /^Garder/], ['button', /^Remplacer/], ['button', /^Plus tard/]] },
  { nom: 'Prospects à vérifier : fusion', ecran: <PropositionsProspectsPage />, handlers: [propositions({ id: 8, type: 'fusion', champ: null, motif: 'meme_telephone', fiches: [PROSPECT, { ...PROSPECT, id: 'f-2' }] })], repere: /Est-ce la même personne/, gestes: [['button', /garder la fiche A/], ['button', /garder la fiche B/], ['button', /Deux personnes différentes/], ['button', /^Plus tard/]] },
  { nom: 'Doublons', ecran: <DoublonsPage />, handlers: [getJson('/doublons', { data: [{ id: 1, motif: 'nom', motif_libelle: 'Même nom', fusion_auto: false, garde: FICHE, absorbee: { ...FICHE, id: 2 } }], meta: { total: 1, motifs: {}, par_motif: {}, adresses_partagees: {} } })], repere: /Même nom/, gestes: [['button', /^Fusionner$/], ['button', /pas des doublons/]] },
];

describe('R6 — gestes selon les droits', () => {
  it.each(CAS)('$nom : absents en lecture seule', async ({ ecran, handlers, repere, gestes }) => {
    await renderScreen(ecran, { handlers: [...handlers, LECTEUR] });
    expect(await screen.findByText(repere)).toBeVisible();
    for (const [role, name] of gestes) await waitFor(() => expect(screen.queryByRole(role, { name })).toBeNull());
  });

  it.each(CAS)('$nom : présents pour le propriétaire', async ({ ecran, handlers, repere, gestes }) => {
    const vue = await renderScreen(ecran, { handlers: [...handlers, PROPRIETAIRE] });
    expect(await screen.findByText(repere)).toBeVisible();
    await waitFor(() => expect(vue.queryClient.isFetching()).toBe(0));
    for (const [role, name] of gestes) expect(screen.getByRole(role, { name })).toBeInTheDocument();
  });

  it('Mes tâches : la case ne se coche pas en lecture seule', async () => {
    await renderScreen(<MesTachesPage />, { handlers: [CAS[4]!.handlers[0]!, LECTEUR] });
    await waitFor(() => expect(screen.getByRole('checkbox', { name: /Rappeler/ })).toBeDisabled());
  });

  it('Nouveau segment : un seul message, aucun formulaire ni aperçu demandé', async () => {
    await renderScreen(<AudienceBuilderPage />, { handlers: [LECTEUR, getJson('/listes-manuelles', { data: [] })] });
    expect(await screen.findByText(/lecture seule/)).toBeVisible();
    expect(screen.queryByRole('textbox')).toBeNull();
  });

  // Créer une campagne exige `workspaces.manage` (`POST /envoi/brouillons`).
  const ENVOI = getJson('/config/features', FEATURES_LES_DEUX_PRODUITS);
  const PRESSE = getJson('/presse/envois', { data: [], meta: { total: 0, per_page: 50, current_page: 1, last_page: 1 } });
  const RATTACHER = getJson('/journalists/rattachement', { data: [{ media_raw: 'Gazette Inventée', nb_contacts: 1, pile: 'b', contacts: [], candidats: [{ id: 1, name: 'Média Fictif', city: null }] }], meta: { total: 1 } });
  const CAMPAGNES: Array<[string, ReactNode, HttpHandler[], RegExp, 'link' | 'button', RegExp]> = [
    ['Communiqués', <EnvoisPressePage key="p" />, [ENVOI, PRESSE], /Tout/, 'link', /Envoyer un communiqué/],
    ['Étiquettes', <TagsManagerPage key="t" />, [ENVOI, ...handlersCiblage], /Nombre d’entreprises|Étiquette choisie|Joignables/, 'link', /Campagne vers/],
    ['Journalistes à rattacher', <JournalistesARattacherPage key="j" />, [RATTACHER], /^Média Fictif$/, 'button', /Rattacher à ce média/],
  ];
  it.each(CAMPAGNES)('%s : geste absent en lecture seule, gardé si les droits sont illisibles', async (_nom, ecran, handlers, repere, role, name) => {
    const vue = await renderScreen(ecran, { handlers: [...handlers, LECTEUR] });
    expect((await screen.findAllByText(repere))[0]).toBeVisible();
    await waitFor(() => expect(vue.queryClient.isFetching()).toBe(0));
    expect(screen.queryAllByRole(role, { name })).toEqual([]);
    vue.unmount();
    await renderScreen(ecran, { handlers: [...handlers, getStatus('/auth/me', 500)] });
    expect((await screen.findAllByRole(role, { name })).length).toBeGreaterThan(0);
  });

  it('droits illisibles : le geste reste proposé', async () => {
    const vue = await renderScreen(<Button droit="modifier">Agir</Button>, { handlers: [getStatus('/auth/me', 500)] });
    await waitFor(() => expect(vue.queryClient.isFetching()).toBe(0));
    expect(screen.getByRole('button', { name: 'Agir' })).toBeVisible();
  });
});

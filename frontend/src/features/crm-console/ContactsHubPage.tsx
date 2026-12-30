/**
 * 👥 CONTACTS — le moteur de liste UNIQUE de l'univers business.
 *
 * Parti-pris n°2 de la conception : les « types » (Clients, Presse,
 * Investisseurs…) ne sont pas huit pages, ce sont des VUES PRÉRÉGLÉES du même
 * écran. Huit pages auraient signifié huit fois les mêmes filtres à maintenir,
 * donc sept occasions de diverger.
 *
 * Le périmètre de température est AFFICHÉ, jamais implicite (conception §3a) :
 * la base froide (4,29 M de fiches collectées) ne se mélange pas au quotidien —
 * on change de vue, on ne coche pas une case.
 */
import { useEffect, useId, useState } from 'react';
import { useRouterState } from '@tanstack/react-router';
import { useInfiniteQuery, useQuery } from '@tanstack/react-query';
import {
  Button,
  Card,
  Champ,
  EmptyState,
  KpiCard,
  PageHeader,
  QueryErrorState,
  SearchInput,
  Tabs,
  Toolbar,
  cn,
} from '@/components/ui';
import type { TabItem } from '@/components/ui';
import { api } from '@/lib/api';
import { useMesPermissions } from '@/lib/permissions';
import { usePaysOptions } from '@/features/companies/pays';
import { FERMEES_INCLURE } from '@/features/companies/fermees';
import { AfficherLaSuite } from '@/components/listes/AfficherLaSuite';
import { useAntiRebond } from '@/hooks/useAntiRebond';
import { useEtatListe } from '@/hooks/useEtatListe';
import { PROSPECTION_STATUS_OPTIONS } from '@/lib/prospection-referentiels';
import { ConsoleGate, ConsoleListSkeleton } from './ConsoleGate';
import { AjouterAUneListe } from '@/features/listes/AjouterAUneListe';
import { AjoutRapideContact } from '@/features/contacts/ajout-rapide/AjoutRapideContact';
import { CorbeilleContacts } from '@/features/contacts/corbeille/CorbeilleContacts';
import { ImportContacts } from '@/features/contacts/import/ImportContacts';
import { TableContacts } from '@/features/contacts/TableContacts';
import { PANNE_DERNIER_MESSAGE } from '@/features/sollicitations/DernierMessage';
import { useProduits } from '@/features/socle/produits/useProduits';
import { FILTRES_ENVOI_VIDES, FiltresEnvoi, TITRE_FILTRE_REFUSE } from '@/features/sollicitations/FiltresEnvoi';
import { exporterSelection } from '@/features/contacts/ajout-rapide/exporter';
import {
  RELATION_TYPES,
  RELATION_TYPE_LABELS,
  type CountsResponse,
  type CursorResponse,
  type HubCompany,
  type RelationType,
} from './types';
import { misAJour } from '@/lib/fraicheur';
import { useAttente } from '@/hooks/useAttente';
import { relireSiBesoin, totalARelire } from '@/lib/lecture';

const SELECT_CLS =
  'h-9 rounded-lg bg-white px-3 text-xs max-md:text-base text-slate-900 ring-1 ring-slate-200 transition focus:outline-none focus:ring-2 focus:ring-slate-300 dark:bg-slate-900 dark:text-white dark:ring-slate-700';

type TabId = 'tous' | RelationType;
type Temperature = 'actifs' | 'froids' | 'tous';

const TEMPERATURES: Array<{ id: Temperature; label: string }> = [
  { id: 'actifs', label: 'Contacts actifs' },
  { id: 'froids', label: 'Prospection (base froide)' },
  { id: 'tous', label: 'Tout' },
];

export function ContactsHubPage() {
  return (
    <ConsoleGate>
      <ContactsHubContent />
    </ConsoleGate>
  );
}

/** Une vue vide dit pourquoi elle l'est et comment en sortir (« Contacts actifs » est la vue par défaut). */
function VueVide({ filtree, base, onEffacer, onToutVoir }: { filtree: boolean; base: Temperature; onEffacer: () => void; onToutVoir: () => void }) {
  const actifs = base === 'actifs';
  const description = filtree
    ? base === 'tous' ? 'Aucune fiche ne correspond à ces filtres.' : 'Aucune fiche de cette vue ne correspond à ces filtres. Cette vue n’est pas toute la base.'
    : actifs
      ? 'Cette vue montre les fiches qui vous ont contacté ou dont l’étape a avancé. Les fiches collectées et encore « nouvelles » n’apparaissent pas ici.'
      : 'Les fiches arrivent du site (formulaires, rendez-vous, avis), de la collecte et des imports.';
  const action = filtree ? (
    <div className="flex flex-wrap justify-center gap-2">
      {base === 'tous' ? null : <Button variant="primary" onClick={onToutVoir}>Montrer toute la base</Button>}
      <Button variant="secondary" onClick={onEffacer}>Effacer les filtres</Button>
    </div>
  ) : actifs ? (
    <Button variant="secondary" onClick={onToutVoir}>Voir toute la base</Button>
  ) : null;
  return <EmptyState title="Aucun contact dans cette vue" description={description} action={action} />;
}

/** Ce que la vue ne montre pas : la vue de départ n'est pas toute la base, et une recherche peut avoir des réponses ailleurs. */
function HorsVue({ base, recherche, horsVue, onToutVoir }: { base: Temperature; recherche: string; horsVue: { nombre: number | null } | undefined; onToutVoir: () => void }) {
  if (base === 'tous') return null;
  const vue = TEMPERATURES.find((t) => t.id === base)?.label ?? '';
  const n = horsVue?.nombre;
  if (recherche !== '' && (horsVue === undefined || n === 0)) return null;
  const texte =
    recherche === ''
      ? base === 'actifs'
        ? 'Cette vue n’est pas toute la base : elle montre les fiches qui vous ont contacté ou dont l’étape a avancé. Les nombres des onglets comptent toute la base.'
        : 'Cette vue n’est pas toute la base : elle montre les fiches collectées, encore « nouvelles ».'
      : typeof n === 'number'
        ? `${n.toLocaleString('fr-FR')} autre${n > 1 ? 's' : ''} fiche${n > 1 ? 's' : ''} répond${n > 1 ? 'ent' : ''} à cette recherche hors de la vue « ${vue} ».`
        : `D’autres fiches peuvent répondre à cette recherche hors de la vue « ${vue} » : impossible de les compter ici.`;
  return (
    <div role="status" className="mt-3 flex flex-wrap items-center gap-x-3 gap-y-2 rounded-lg bg-amber-50 px-4 py-2 text-sm text-amber-900 ring-1 ring-amber-200 dark:bg-amber-950/40 dark:text-amber-100 dark:ring-amber-900">
      <span className="min-w-0 flex-1">{texte}</span>
      <Button variant="secondary" size="sm" className="h-11 md:h-8" onClick={onToutVoir}>{recherche === '' ? 'Montrer toute la base' : 'Montrer ces résultats'}</Button>
    </div>
  );
}

function ContactsHubContent() {
  const { refuse } = useMesPermissions();
  const cochable = !(refuse('modifier') && refuse('exporter'));
  const { etat, page, filtrer, allerPage } = useEtatListe(
    { type: 'tous', base: 'actifs', recherche: '', pays: '', prospection: '', fermees: '', ...FILTRES_ENVOI_VIDES },
    { permis: { type: ['tous', ...RELATION_TYPES], base: TEMPERATURES.map((t) => t.id), prospection: PROSPECTION_STATUS_OPTIONS.map((o) => o.value), fermees: ['', FERMEES_INCLURE] }, prives: ['recherche'] },
  );
  const tab = etat.type as TabId;
  const temperature = etat.base as Temperature;
  const { recherche: search, pays: country, prospection, fermees } = etat;
  // G42-010 — anti-rebond de 300 ms AVANT la requete.
  //
  // Mesure du 2026-08-20 sur `/companies`, meme cablage (voir
  // `tests/perf/recherche-anti-rebond.test.tsx`) : taper « boulangerie »
  // (11 caracteres) lancait 11 requetes serveur. Apres : 1.
  //
  // ⚠️ Le champ garde `search` (valeur IMMEDIATE) pour son `value` : la
  // lettre s'affiche sans attendre. Seule la requete patiente.
  const rechercheDifferee = useAntiRebond(search);
  // Pays et statut de prospection : l'API les acceptait DÉJÀ
  // (`CompanyQueryFilters`), seul l'écran ne les proposait pas — donc les
  // fiches étrangères restaient introuvables depuis la console.
  const optionsPaysListe = usePaysOptions(country);
  const idf = useId();
  // 2026-09-30 — cocher des organisations ou des PERSONNES pour les mettre dans
  // une liste manuelle (« seulement certains contacts »). Des identifiants
  // VISIBLES seulement : jamais « tout ce qui correspond au filtre ».
  // DM1-CON — trois fenêtres : ajout rapide, import, corbeille. Ctrl K les
  // ouvre par `?ajouter=1`, `?importer=1`, `?corbeille=1`.
  const [fenetre, setFenetre] = useState<'ajouter' | 'importer' | 'corbeille' | null>(null);
  const [exportEnCours, setExportEnCours] = useState(false);
  // Relu à chaque changement d’adresse : « Créer > Nouveau contact » depuis cette page ne la remonte pas.
  const recherche = useRouterState({ select: (s) => s.location.searchStr });
  useEffect(() => {
    const demande = new URLSearchParams(window.location.search);
    if (demande.has('ajouter')) setFenetre('ajouter');
    else if (demande.has('importer')) setFenetre('importer');
    else if (demande.has('corbeille')) setFenetre('corbeille');
  }, [recherche]);
  const fermerFenetre = () => {
    setFenetre(null);
    const adresse = new URL(window.location.href);
    for (const cle of ['ajouter', 'importer', 'corbeille']) adresse.searchParams.delete(cle);
    if (adresse.search !== window.location.search) window.history.replaceState(window.history.state, '', adresse.pathname + adresse.search);
  };
  const [orgsCochees, setOrgsCochees] = useState<Set<number>>(new Set());
  const [personnesCochees, setPersonnesCochees] = useState<Set<number>>(new Set());
  const basculer = (ensemble: Set<number>, id: number): Set<number> => {
    const suivant = new Set(ensemble);
    if (suivant.has(id)) suivant.delete(id);
    else suivant.add(id);
    return suivant;
  };

  // 2026-10-02 — « la page Contacts ne charge jamais ». Deux règles :
  //
  //  1. `signal` transmis à axios : quitter la page (ou changer de filtre)
  //     ANNULE la requête en vol. React Query n'annule que si le `queryFn`
  //     consomme le signal ; sans lui, chaque visite laissait une requête de
  //     plus de 100 s tourner côté serveur, et elles s'empilaient.
  //  2. Liste et compteurs se chargent et ÉCHOUENT indépendamment : des
  //     compteurs lents ou en panne ne doivent ni retarder ni masquer les
  //     lignes (cf. le rendu plus bas).
  const envoiActif = useProduits().envoi === 'actif';
  const counts = useQuery<CountsResponse>({
    queryKey: ['crm', 'contacts-hub', 'counts'],
    queryFn: async ({ signal }) =>
      (await api.get<CountsResponse>('/crm/contacts-hub/counts', { signal })).data,
    // Très grande base, cache serveur vide : les compteurs arrivent un peu après la page.
    refetchInterval: (q) => relireSiBesoin(q, totalARelire(q.state.data)),
  });

  // Le serveur rend 50 fiches et un curseur : sans la suite, la 51e fiche était inatteignable.
  const list = useInfiniteQuery({
    queryKey: ['crm', 'contacts-hub', tab, temperature, rechercheDifferee, country, prospection, fermees, etat.jamais_contactee, etat.contactee_depuis, etat.campagne],
    initialPageParam: '',
    getNextPageParam: (page: CursorResponse<HubCompany>) => page.meta.next_cursor ?? undefined,
    queryFn: async ({ signal, pageParam }) => {
      const params = new URLSearchParams({ temperature, per_page: '50' });
      if (tab !== 'tous') params.set('relation_type', tab);
      if (rechercheDifferee.trim().length > 0) params.set('q', rechercheDifferee.trim());
      if (country) params.set('filter[country_code]', country);
      if (prospection) params.set('filter[prospection_status]', prospection);
      if (fermees !== '') params.set('fermees', fermees);
      if (etat.jamais_contactee) params.set('filter[jamais_contactee]', etat.jamais_contactee);
      if (etat.contactee_depuis) params.set('filter[contactee_depuis]', etat.contactee_depuis);
      if (etat.campagne) params.set('filter[campagne]', etat.campagne);
      if (pageParam !== '') params.set('cursor', pageParam);
      return (
        await api.get<CursorResponse<HubCompany>>(`/crm/contacts-hub?${params.toString()}`, { signal })
      ).data;
    },
    placeholderData: (previous) => previous,
  });

  const byType = counts.data?.by_relation_type ?? {};
  const byStage = counts.data?.by_lifecycle_stage ?? {};
  // Tant que les compteurs ne sont pas là, on n'affiche PAS « 0 » : ce serait
  // affirmer une base vide. Pastille absente, vignette « … ».
  const compteursLus = counts.data !== undefined && counts.data.total !== null;
  const attendus = useAttente(['crm', 'contacts-hub', 'counts']);
  const compteursDates = compteursLus ? misAJour(counts.data.computed_at) : null;
  const valeurKpi = (n: number | undefined): number | string => (compteursLus ? (n ?? 0) : attendus ? '…' : '—');

  const tabs: Array<TabItem<TabId>> = [
    { id: 'tous', label: 'Tous', ...(compteursLus ? { count: counts.data?.total ?? 0 } : {}) },
    ...RELATION_TYPES.map((type) => ({
      id: type,
      label: RELATION_TYPE_LABELS[type],
      ...(compteursLus ? { count: byType[type] ?? 0 } : {}),
    })),
  ];

  const rows = list.data?.pages.flatMap((page) => page.data) ?? [];
  const envoisIllisibles = list.data?.pages.some((page) => page.meta.sollicitations_illisibles === true) === true;
  const refus = list.data?.pages.find((page) => page.indice === 'filtre_refuse')?.message;
  const envoiFiltre = Boolean(etat.jamais_contactee || etat.contactee_depuis || etat.campagne);
  const temperatureLabel = TEMPERATURES.find((t) => t.id === temperature)?.label ?? '';

  /**
   * 🔴 D25-001 — l'échec de chargement n'est pas « il n'y a personne ».
   *
   * Sur une base de 4,29 M de fiches, cet écran affichait « Aucun contact dans
   * cette vue » et quatre compteurs à zéro dès que l'API répondait 403 ou 500 —
   * le MÊME texte que sur une vue légitimement vide. Le commentaire ci-dessous
   * (`isPlaceholderData`) avait déjà réparé le mensonge de l'état TRANSITOIRE ;
   * il restait le mensonge de l'état d'ÉCHEC, plus grave car durable.
   *
   * Compteurs et onglets partent avec le reste : leurs effectifs viennent de
   * `counts`, et des filtres qui ne peuvent rien filtrer n'informent personne.
   *
   * ⚠️ `data === undefined` : React Query v5 conserve la dernière réponse
   * réussie quand un rafraîchissement échoue — on n'efface jamais des lignes
   * que l'opérateur avait déjà sous les yeux.
   */
  //
  // 2026-10-02 — chaque requête porte SON échec. Avant, un échec des compteurs
  // remplaçait TOUT l'écran, lignes comprises : des compteurs lents (≈ 20 s à
  // froid sur 4,3 M de fiches) ou en panne rendaient la liste inaccessible.
  // Désormais : compteurs en échec → vignettes retirées (jamais de « 0 »
  // mensonger), une ligne le dit ; liste en échec → l'erreur à la place des
  // lignes seulement.
  const echecListe = list.error !== null && list.data === undefined;
  const echecCompteurs = counts.error !== null && counts.data === undefined;
  // DM1-CON — les gestes (ajouter, importer, corbeille, export) ne se montrent
  // que si le serveur les annonce (`gestes_fiches` dans les compteurs). Le vrai
  // serveur ne l'envoie pas encore : en production, la page reste celle d'avant
  // (aucun bouton vers une route absente) ; la démo l'annonce.
  const gestes = (counts.data as (CountsResponse & { gestes_fiches?: boolean }) | undefined)?.gestes_fiches === true;

  return (
    <div>
      <PageHeader
        surTitre="CRM Pro"
        title="Contacts"
        subtitle={`${tab === 'tous' ? 'Tous les types' : RELATION_TYPE_LABELS[tab]} — ${temperatureLabel}`}
        actions={
          gestes ? (
          <>
            <Button variant="secondary" onClick={() => setFenetre('corbeille')}>
              Corbeille
            </Button>
            <Button droit="creer" variant="secondary" onClick={() => setFenetre('importer')}>
              Importer
            </Button>
            <Button droit="creer" variant="primary" onClick={() => setFenetre('ajouter')}>
              Ajouter un contact
            </Button>
          </>
          ) : undefined
        }
      />
      {gestes ? (
        <>
          <AjoutRapideContact open={fenetre === 'ajouter' && !refuse('creer')} onClose={fermerFenetre} />
          <ImportContacts open={fenetre === 'importer' && !refuse('creer')} onClose={fermerFenetre} />
          <CorbeilleContacts open={fenetre === 'corbeille'} onClose={fermerFenetre} />
        </>
      ) : null}

      {echecCompteurs ? (
        <p className="mb-6 text-sm text-slate-500 dark:text-slate-400" role="status">
          Compteurs indisponibles pour le moment — la liste reste consultable.{' '}
          <button type="button" className="underline" onClick={() => void counts.refetch()}>
            Recharger les compteurs
          </button>
        </p>
      ) : (
        <>
        <div className="mb-2 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
          <KpiCard label="Clients" value={valeurKpi(byType['client'])} tone="emerald" />
          <KpiCard label="Prospects" value={valeurKpi(byType['prospect'])} tone="sky" />
          <KpiCard label="Opportunités" value={valeurKpi(byStage['opportunite'])} tone="violet" />
          {/* La base froide est un STOCK, pas une file : ton neutre, jamais de
              pastille rouge (conception §2.3). */}
          <KpiCard label="Dormants" value={valeurKpi(byStage['dormant'])} tone="slate" />
        </div>
        <p className="mb-6 min-h-4 text-xs text-slate-600">{compteursDates === null ? '' : `Compteurs ${compteursDates}`}</p>
        </>
      )}

      <Tabs items={tabs} value={tab} onChange={(type) => filtrer({ type })} className="mb-4" />

      <Toolbar
        left={
          <>
            <Champ label="Recherche" htmlFor={null}>
              <SearchInput
                label="Rechercher une entreprise, un SIREN ou une personne"
                value={search}
                onChange={(recherche) => filtrer({ recherche })}
                placeholder="Nom d'entreprise, SIREN, personne…"
                className="w-72"
              />
            </Champ>
            <Champ label="Pays" htmlFor={`${idf}-pays`}>
              <select
                value={country}
                onChange={(e) => filtrer({ pays: e.target.value })}
                id={`${idf}-pays`}
                className={SELECT_CLS}
              >
                {optionsPaysListe.map((o) => (
                  <option key={o.value} value={o.value}>
                    {o.label}
                  </option>
                ))}
              </select>
            </Champ>
            <Champ label="Statut de prospection" htmlFor={`${idf}-prospection`}>
              <select
                value={prospection}
                onChange={(e) => filtrer({ prospection: e.target.value })}
                id={`${idf}-prospection`}
                className={SELECT_CLS}
              >
                {PROSPECTION_STATUS_OPTIONS.map((o) => (
                  <option key={o.value} value={o.value}>
                    {o.label}
                  </option>
                ))}
              </select>
            </Champ>
            {envoiActif || envoiFiltre ? <FiltresEnvoi valeurs={etat} onChange={filtrer} /> : null}
            <label className="flex min-h-11 items-center gap-2 self-end text-sm md:min-h-9 md:text-xs text-slate-700 dark:text-slate-300">
              <input
                type="checkbox"
                checked={fermees === FERMEES_INCLURE}
                onChange={(e) => filtrer({ fermees: e.target.checked ? FERMEES_INCLURE : '' })}
                className="h-4 w-4 rounded border-slate-300 text-brand-600 focus:ring-brand-500"
              />
              Afficher les entreprises fermées
            </label>
          </>
        }
        right={
          <div className="flex flex-wrap items-center gap-1">
            {TEMPERATURES.map((option) => (
              <button
                key={option.id}
                type="button"
                onClick={() => filtrer({ base: option.id })}
                className={cn(
                  'whitespace-nowrap rounded-lg px-3 py-1.5 text-xs font-medium transition',
                  temperature === option.id
                    ? 'bg-slate-100 text-slate-900 ring-1 ring-slate-200 dark:bg-slate-800 dark:text-white dark:ring-slate-700'
                    : 'text-slate-500 hover:text-slate-900 dark:text-slate-400 dark:hover:text-white',
                )}
                aria-pressed={temperature === option.id}
              >
                {option.label}
              </button>
            ))}
          </div>
        }
      />

      {/* Vue vide sans recherche : `VueVide` dit déjà pourquoi. Page d'une autre recherche encore affichée : son nombre ne vaut pas ici. */}
      {echecListe || list.isLoading || list.isPlaceholderData || (rechercheDifferee.trim() === '' && rows.length === 0) ? null : (
        <HorsVue
          base={temperature}
          recherche={rechercheDifferee.trim()}
          horsVue={list.data?.pages[0]?.meta.hors_vue}
          onToutVoir={() => filtrer({ base: 'tous' })}
        />
      )}

      <div className="mt-4">
        {echecListe ? (
          <QueryErrorState
            error={list.error}
            contexte="la liste des fiches"
            onRetry={() => void list.refetch()}
          />
        ) : null}
        {/* `isLoading` NE SUFFIT PAS ici : `placeholderData` garde les lignes de
            la vue précédente pendant le chargement de la suivante, donc React
            Query considère qu'il y a déjà des données et `isLoading` reste faux.
            Quand la vue précédente était LÉGITIMEMENT vide (« Contacts actifs »
            l'est tant qu'aucune fiche n'a de provenance hors collecte), on
            affichait « Aucun contact dans cette vue » pendant toute la requête
            suivante — soit un mensonge de plusieurs secondes sur une base de
            4,29 M de fiches. `isPlaceholderData` est vrai exactement pendant ce
            créneau : c'est lui qui doit déclencher le squelette. */}
        {echecListe ? null : list.isLoading || list.isPlaceholderData ? (
          <ConsoleListSkeleton />
        ) : refus !== undefined ? (
          <EmptyState title={TITRE_FILTRE_REFUSE} description={refus} />
        ) : rows.length === 0 ? (
          <VueVide
            filtree={search !== '' || country !== '' || prospection !== '' || tab !== 'tous' || envoiFiltre}
            base={temperature}
            onEffacer={() => filtrer({ type: 'tous', recherche: '', pays: '', prospection: '', ...FILTRES_ENVOI_VIDES })}
            onToutVoir={() => filtrer({ base: 'tous' })}
          />
        ) : (
          <Card padding="none" className="overflow-hidden">
            {orgsCochees.size + personnesCochees.size > 0 ? (
              <div className="flex flex-wrap items-center gap-2 border-b border-slate-200 bg-brand-50/60 px-4 py-2 text-sm dark:border-slate-800 dark:bg-slate-800/60">
                <span className="font-medium text-slate-700 dark:text-slate-200">
                  {orgsCochees.size} organisation(s), {personnesCochees.size} personne(s) cochée(s)
                </span>
                <AjouterAUneListe
                  companyIds={[...orgsCochees]}
                  contactIds={[...personnesCochees]}
                  onAjoute={() => {
                    setOrgsCochees(new Set());
                    setPersonnesCochees(new Set());
                  }}
                />
                {gestes ? (
                  <Button
                    droit="exporter"
                    variant="secondary"
                    size="sm"
                    className="h-11 md:h-8"
                    loading={exportEnCours}
                    onClick={() => {
                      setExportEnCours(true);
                      void exporterSelection([...orgsCochees], [...personnesCochees]).finally(() => setExportEnCours(false));
                    }}
                  >
                    Exporter (CSV)
                  </Button>
                ) : null}
              </div>
            ) : null}
            {envoiActif && envoisIllisibles ? (
              <p role="alert" className="border-b border-amber-200 bg-amber-50 px-4 py-2 text-sm text-amber-900">{PANNE_DERNIER_MESSAGE}</p>
            ) : null}
            <TableContacts
              avecDernierMessage={envoiActif}
              dernierMessageIllisible={envoisIllisibles}
              lignes={rows}
              cochable={cochable}
              orgsCochees={orgsCochees}
              personnesCochees={personnesCochees}
              onBasculerOrg={(id) => setOrgsCochees((e) => basculer(e, id))}
              onBasculerPersonne={(id) => setPersonnesCochees((e) => basculer(e, id))}
            />
            <AfficherLaSuite liste={list} page={page} allerPage={allerPage} affichees={rows.length} />
          </Card>
        )}
      </div>
    </div>
  );
}

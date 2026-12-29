/**
 * 🎓 VIVIER CANDIDATS — l'univers étanche.
 *
 * Écran délibérément SÉPARÉ du hub de contacts : la conception (§2.2) fait de
 * l'univers une ambiance, pas un menu déroulant. Un candidat n'est pas un
 * prospect « d'un autre type » — c'est une autre base légale, une autre horloge
 * de conservation, un autre écran.
 *
 * Aucune suppression automatique (L3c-0) : `purge_prevue_le` vaut toujours
 * `null` et n'est plus affiché.
 */
import { useInfiniteQuery, useQuery } from '@tanstack/react-query';
import { Link } from '@tanstack/react-router';
import {
  Card,
  Chiffre,
  EmptyState,
  KpiCard,
  PageHeader,
  QueryErrorState,
  SearchInput,
  Tabs,
  Toolbar,
} from '@/components/ui';
import type { TabItem } from '@/components/ui';
import { api } from '@/lib/api';
import { AfficherLaSuite } from '@/components/listes/AfficherLaSuite';
import { useAntiRebond } from '@/hooks/useAntiRebond';
import { useEtatListe } from '@/hooks/useEtatListe';
import { ConsoleGate, ConsoleListSkeleton } from './ConsoleGate';
import {
  CANDIDATE_FAMILIES,
  CANDIDATE_FAMILY_LABELS,
  CANDIDATE_STAGE_LABELS,
  tagLabel,
  type CandidateFamily,
  type CandidateRow,
  type CountsResponse,
  type CursorResponse,
} from './types';

type TabId = 'tous' | CandidateFamily;

function formatDate(value: string | null): string {
  if (value === null) return '—';
  const date = new Date(value);
  return Number.isNaN(date.getTime()) ? '—' : date.toLocaleDateString('fr-FR');
}

export function CandidatesPage() {
  // Démo : le compte de démonstration a accès à la base des candidats (le droit « vivier »
  // est un réglage serveur que le faux serveur ne porte pas). `VITE_DEMO` est figé à vide
  // hors démo : en production, la garde reste entière.
  return (
    <ConsoleGate requiresVivier={import.meta.env.VITE_DEMO !== '1'}>
      <CandidatesContent />
    </ConsoleGate>
  );
}

function CandidatesContent() {
  const { etat, page, filtrer, allerPage } = useEtatListe({ type: 'tous', recherche: '', etape: '' }, { permis: { type: ['tous', ...CANDIDATE_FAMILIES], etape: ['', ...Object.keys(CANDIDATE_STAGE_LABELS)] }, prives: ['recherche'] });
  const tab = etat.type as TabId;
  const search = etat.recherche;
  const etapeChoisie = etat.etape;
  // G42-010 — anti-rebond de 300 ms AVANT la requete.
  //
  // Mesure du 2026-08-20 sur `/companies`, meme cablage (voir
  // `tests/perf/recherche-anti-rebond.test.tsx`) : taper « boulangerie »
  // (11 caracteres) lancait 11 requetes serveur. Apres : 1.
  //
  // ⚠️ Le champ garde `search` (valeur IMMEDIATE) pour son `value` : la
  // lettre s'affiche sans attendre. Seule la requete patiente.
  const rechercheDifferee = useAntiRebond(search);

  const counts = useQuery<CountsResponse>({
    queryKey: ['crm', 'candidates', 'counts'],
    queryFn: async () => (await api.get<CountsResponse>('/crm/candidates/counts')).data,
  });

  // Le serveur rend 50 candidats et un curseur : sans la suite, le 51e était inatteignable.
  const list = useInfiniteQuery({
    queryKey: ['crm', 'candidates', tab, rechercheDifferee, etapeChoisie],
    initialPageParam: '',
    getNextPageParam: (derniere: CursorResponse<CandidateRow>) => derniere.meta.next_cursor ?? undefined,
    queryFn: async ({ pageParam }) => {
      const params = new URLSearchParams({ per_page: '50' });
      if (tab !== 'tous') params.set('relation_type', tab);
      if (etapeChoisie !== '') params.set('lifecycle_stage', etapeChoisie);
      if (rechercheDifferee.trim().length > 0) params.set('q', rechercheDifferee.trim());
      if (pageParam !== '') params.set('cursor', pageParam);
      return (await api.get<CursorResponse<CandidateRow>>(`/crm/candidates?${params.toString()}`)).data;
    },
    placeholderData: (previous) => previous,
  });

  const byFamily = counts.data?.by_relation_type ?? {};
  const byStage = counts.data?.by_lifecycle_stage ?? {};

  // Tant que les compteurs ne sont pas lus, aucun « 0 » : ce serait affirmer un vivier traité.
  const compteursLus = counts.data !== undefined;
  const etape = (n: number | undefined) => <Chiffre valeur={compteursLus ? (n ?? 0) : null} enAttente />;

  const tabs: Array<TabItem<TabId>> = [
    { id: 'tous', label: 'Tous les candidats', ...(compteursLus ? { count: counts.data.total ?? 0 } : {}) },
    ...CANDIDATE_FAMILIES.map((family) => ({
      id: family,
      label: CANDIDATE_FAMILY_LABELS[family],
      ...(compteursLus ? { count: byFamily[family] ?? 0 } : {}),
    })),
  ];

  const rows = list.data?.pages.flatMap((p) => p.data) ?? [];

  /**
   * 🔴 D25-001 — « À qualifier : 0 » est un mensonge quand rien n'a été lu.
   *
   * Cet écran est l'anti-« 71 candidatures jamais triées » (cf. l'en-tête du
   * fichier). Sous 403 — le cas NOMINAL pour qui n'est pas membre de l'univers
   * vivier — il affichait exactement l'écran d'un vivier traité : quatre
   * compteurs à zéro et « Aucun candidat dans cette vue ». La candidature reste
   * alors sans réponse, et personne ne signale de panne puisque rien n'en
   * signale une.
   *
   * On remplace TOUT le corps, compteurs et onglets compris : les onglets
   * portent eux aussi des effectifs issus de `counts`, et un filtre qui ne peut
   * rien filtrer n'est pas une information. Le titre reste, pour que
   * l'utilisateur sache où il se trouve.
   *
   * ⚠️ `data === undefined` : React Query v5 garde la dernière réponse réussie
   * quand un rafraîchissement échoue. On n'efface donc que ce qu'on n'a jamais
   * réussi à charger.
   */
  const echecListe = list.error !== null && list.data === undefined;
  const echecCompteurs = counts.error !== null && counts.data === undefined;
  const echec = echecListe || echecCompteurs;

  return (
    <div>
      <PageHeader
        title="Candidats"
        subtitle="Les candidats sont séparés des clients et prospects."
      />

      {echec ? (
        <QueryErrorState
          // L'échec de la liste prime : c'est lui qui explique le mieux ce que
          // l'utilisateur ne voit pas.
          error={echecListe ? list.error : counts.error}
          contexte="la liste des candidats"
          onRetry={() => {
            void list.refetch();
            void counts.refetch();
          }}
        />
      ) : (
        <>
      <div className="mb-6 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
        {/* « À qualifier » est le SEUL compteur qui appelle une action : c'est
            l'écran anti-« 71 candidatures jamais triées ». */}
        <KpiCard label="À qualifier" value={etape(byStage['nouveau'])} tone="amber" />
        <KpiCard label="Présélection" value={etape(byStage['preselection'])} tone="sky" />
        <KpiCard label="Entretien" value={etape(byStage['entretien'])} tone="violet" />
        <KpiCard label="Conservés en vivier" value={etape(byStage['vivier'])} tone="slate" />
      </div>

      <Tabs items={tabs} value={tab} onChange={(type) => filtrer({ type })} className="mb-4" />

      <Toolbar
        left={
          <div className="flex flex-wrap items-center gap-2">
            <SearchInput label="Rechercher un candidat" value={search} onChange={(recherche) => filtrer({ recherche })} placeholder="Nom, prénom, e-mail…" className="w-72" />
            <select
              value={etapeChoisie}
              onChange={(e) => filtrer({ etape: e.target.value })}
              aria-label="Étape"
              className="h-9 max-w-full rounded-lg bg-white px-2 pr-7 text-base md:text-sm text-slate-900 ring-1 ring-slate-200 dark:bg-slate-900 dark:text-white dark:ring-slate-700"
            >
              <option value="">Toutes les étapes</option>
              {Object.entries(CANDIDATE_STAGE_LABELS).map(([code, mot]) => <option key={code} value={code}>{mot}</option>)}
            </select>
          </div>
        }
      />

      <div className="mt-4">
        {/* Même raison qu'au hub de contacts : sous `placeholderData`,
            `isLoading` reste faux au changement de vue et l'état vide de la vue
            PRÉCÉDENTE s'affiche pendant le chargement de la suivante. */}
        {list.isLoading || list.isPlaceholderData ? (
          <ConsoleListSkeleton />
        ) : rows.length === 0 ? (
          <EmptyState
            title="Aucun candidat dans cette vue"
            description="Les candidatures arrivent depuis le site, avec leur consentement v2 — rien à créer ici."
          />
        ) : (
          <Card padding="none" className="overflow-hidden">
            <ul className="divide-y divide-slate-100 dark:divide-slate-800">
              {rows.map((candidate) => (
                <li key={candidate.id} className="px-4 py-3">
                  <div className="flex flex-wrap items-baseline gap-x-3 gap-y-1">
                    <span className="text-sm font-semibold text-slate-900 dark:text-white">
                      {candidate.person_key !== null ? (
                        <Link
                          to="/console/personnes/$personKey"
                          params={{ personKey: candidate.person_key }}
                          className="underline decoration-dotted underline-offset-2 hover:text-brand-600"
                        >
                          {candidate.first_name} {candidate.last_name}
                        </Link>
                      ) : (
                        <>
                          {candidate.first_name} {candidate.last_name}
                        </>
                      )}
                    </span>
                    <span className="text-xs text-slate-500 dark:text-slate-400">
                      {CANDIDATE_FAMILY_LABELS[candidate.relation_type]} ·{' '}
                      {CANDIDATE_STAGE_LABELS[candidate.lifecycle_stage]}
                    </span>
                    {candidate.opt_out && (
                      <span className="rounded-full bg-rose-100 px-2 py-0.5 text-xs text-rose-700 dark:bg-rose-950 dark:text-rose-300">
                        Opposition
                      </span>
                    )}
                  </div>

                  <div className="mt-1 text-xs text-slate-500 dark:text-slate-400">
                    Dernière interaction : {formatDate(candidate.derniere_interaction_at)}
                    {candidate.consent_vivier_at !== null && <> · Conservé : aucune suppression automatique</>}
                    {candidate.cv_ref !== null && <> · CV stocké sur le site</>}
                  </div>

                  {/* D25-011 — `tags` est declare obligatoire dans `types.ts`,
                      mais c'est une promesse de COMPILATION sur une reponse
                      d'API non validee a l'execution : une clef absente jette et
                      emporte l'ecran entier. Mesure du 2026-08-22. */}
                  {(candidate.tags?.length ?? 0) > 0 && (
                    <div className="mt-1 flex flex-wrap gap-1">
                      {candidate.tags.slice(0, 4).map((slug) => (
                        <span
                          key={slug}
                          className="rounded-full bg-slate-100 px-2 py-0.5 text-xs text-slate-600 dark:bg-slate-800 dark:text-slate-300"
                        >
                          {tagLabel(slug)}
                        </span>
                      ))}
                    </div>
                  )}
                </li>
              ))}
            </ul>
            <AfficherLaSuite liste={list} page={page} allerPage={allerPage} affichees={rows.length} />
          </Card>
        )}
      </div>
        </>
      )}
    </div>
  );
}

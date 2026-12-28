/**
 * ✉️ PERSONNES (LETTRE ET GUIDE) — lot L4-C.
 *
 * Les personnes arrivées par la lettre ou par le guide, SANS entreprise.
 * Écran délibérément distinct des audiences (`AudienceDetailPage`, qui liste
 * des entreprises) : une personne n'entre dans le hub de contacts et dans les
 * audiences qu'APRÈS avoir été rattachée à une entreprise.
 *
 * Segments : statut de la lettre, source, nature de l'adresse, rattachée ou
 * non. L'export suit le filtre ; les coordonnées n'en sortent en clair qu'avec
 * le droit « voir les coordonnées complètes », et une personne opposée ou dont
 * l'adresse est morte n'en sort jamais.
 */
import { useId, useState, type ChangeEvent } from 'react';
import { isAxiosError } from 'axios';
import { useInfiniteQuery, useQuery } from '@tanstack/react-query';
import { Link } from '@tanstack/react-router';
import { toast } from 'sonner';
import {
  Button,
  Card,
  Champ,
  EmptyState,
  Chiffre,
  KpiCard,
  PageHeader,
  QueryErrorState,
  SearchInput,
  Toolbar,
} from '@/components/ui';
import { api, messageExport } from '@/lib/api';
import { AfficherLaSuite } from '@/components/listes/AfficherLaSuite';
import { useAntiRebond } from '@/hooks/useAntiRebond';
import { useEtatListe } from '@/hooks/useEtatListe';
import { FERMEES_INCLURE } from '@/features/companies/fermees';
import { useReseauxOrigine } from '@/features/envoi/creation/api';
import { libelleReseau } from '@/features/origines/libelles';
import { BadgeOpposee } from './BadgeOpposee';
import { ConsoleGate, ConsoleListSkeleton } from './ConsoleGate';
import {
  NATURE_EMAIL_LABELS,
  SOURCE_PERSONNE_LABELS,
  STATUT_LETTRE_LABELS,
  type CursorResponse,
  type PersonneRow,
  type PersonnesCounts,
} from './types';

/** PO-L : `reseaux` n'est rendu que porte ouverte (clé absente sinon). */
type LignePersonne = PersonneRow & { reseaux?: string[] };

const SELECT_CLS =
  'h-11 rounded-lg bg-white px-3 text-xs max-md:text-base text-slate-900 ring-1 ring-slate-200 transition focus:outline-none focus:ring-2 focus:ring-slate-300 dark:bg-slate-900 dark:text-white dark:ring-slate-700';

// Un `type` et non une `interface` : `useEtatListe` attend des textes indexés par leur nom.
type Filtres = {
  statut_lettre: string;
  source: string;
  nature: string;
  rattachee: string;
  /** PO-LE : jeton de réseau ; envoyé SEULEMENT si la lecture des origines est active. */
  origine_reseau: string;
  /** '' = fiches fermées masquées (serveur) ; 'inclure' les remet — liste, pastilles et export. */
  fermees: string;
};

const FILTRES_VIDES: Filtres = { statut_lettre: '', source: '', nature: '', rattachee: '', origine_reseau: '', fermees: '' };

/** Les listes fermées ; la source et le réseau viennent du serveur, qui les juge lui-même. */
const PERMIS = {
  statut_lettre: ['', 'abonne', 'desabonne', 'aucun'],
  nature: ['', 'pro', 'perso', 'inconnue'],
  rattachee: ['', 'oui', 'non'],
  fermees: ['', FERMEES_INCLURE],
};

function formatDate(value: string | null): string {
  if (value === null) return '—';
  const date = new Date(value);
  return Number.isNaN(date.getTime()) ? '—' : date.toLocaleDateString('fr-FR');
}

function parametres(filtres: Filtres, recherche: string): URLSearchParams {
  const params = new URLSearchParams();
  for (const cle of Object.keys(filtres) as Array<keyof Filtres>) {
    const valeur = filtres[cle];
    if (valeur !== '') params.set(cle, valeur);
  }
  if (recherche.trim().length > 0) params.set('q', recherche.trim());
  return params;
}

export function PersonnesPage() {
  return (
    <ConsoleGate>
      <PersonnesContent />
    </ConsoleGate>
  );
}

function PersonnesContent() {
  // Dans l'adresse : recharger, ou revenir d'une fiche, retrouve les filtres. Le nom cherché n'y est jamais écrit.
  const { etat, page, filtrer, allerPage } = useEtatListe({ ...FILTRES_VIDES, recherche: '' }, { permis: PERMIS, prives: ['recherche'] });
  const { statut_lettre, source, nature, rattachee, origine_reseau, fermees, recherche: search } = etat;
  const filtres: Filtres = { statut_lettre, source, nature, rattachee, origine_reseau, fermees };
  const rechercheDifferee = useAntiRebond(search);
  const [exporting, setExporting] = useState(false);
  const idf = useId();
  // PO-LE : 404 / inactif / indisponible ⇒ ni colonne ni filtre, et jamais de paramètre.
  const reseauxOrigine = useReseauxOrigine();
  const reseauActif = reseauxOrigine.data?.etat === 'actif';
  const reseauxChoix = reseauxOrigine.data?.etat === 'actif' ? reseauxOrigine.data.reseaux : [];

  const counts = useQuery<PersonnesCounts>({
    queryKey: ['crm', 'personnes', 'counts', filtres.fermees],
    queryFn: async () => {
      const params = new URLSearchParams();
      if (filtres.fermees !== '') params.set('fermees', filtres.fermees);
      return (await api.get<PersonnesCounts>(`/crm/personnes/counts?${params.toString()}`)).data;
    },
  });

  // Le serveur rend 50 personnes et un curseur : sans la suite, la 51e était inatteignable.
  const list = useInfiniteQuery({
    queryKey: ['crm', 'personnes', filtres, rechercheDifferee, reseauActif],
    initialPageParam: '',
    getNextPageParam: (derniere: CursorResponse<LignePersonne>) => derniere.meta.next_cursor ?? undefined,
    queryFn: async ({ pageParam }) => {
      const params = parametres(reseauActif ? filtres : { ...filtres, origine_reseau: '' }, rechercheDifferee);
      params.set('per_page', '50');
      if (pageParam !== '') params.set('cursor', pageParam);
      return (await api.get<CursorResponse<LignePersonne>>(`/crm/personnes?${params.toString()}`)).data;
    },
    placeholderData: (previous) => previous,
  });

  async function exporter() {
    setExporting(true);
    try {
      const params = parametres(reseauActif ? filtres : { ...filtres, origine_reseau: '' }, rechercheDifferee);
      const r = await api.get<Blob>(`/crm/personnes/export?${params.toString()}`, { responseType: 'blob' });
      const url = URL.createObjectURL(r.data);
      const a = document.createElement('a');
      a.href = url;
      a.download = `personnes-lettre-guide-${new Date().toISOString().slice(0, 10)}.csv`;
      document.body.appendChild(a);
      a.click();
      a.remove();
      URL.revokeObjectURL(url);
      // Absent : export coupé au plafond ou très long ; le nombre n'est alors pas connu, on n'en invente pas.
      const ecartees = Number(r.headers['x-personnes-ecartees'] ?? 0);
      toast.success(
        ecartees > 0
          ? `Export CSV téléchargé : personnes prospectables seulement. ${ecartees} ${ecartees > 1 ? 'personnes écartées' : 'personne écartée'} (opposition, ou adresse qu’on ne peut pas prospecter).`
          : 'Export CSV téléchargé : personnes prospectables seulement.',
      );
    } catch (e) {
      toast.error(messageExport(e, 'Export impossible : droit d’export requis.'));
    } finally {
      setExporting(false);
    }
  }

  const rows = list.data?.pages.flatMap((p) => p.data) ?? [];
  const c = counts.data;
  const chiffre = (n: number | undefined) => <Chiffre valeur={c === undefined ? null : (n ?? 0)} enAttente />;
  const sources = Object.keys(c?.by_source ?? {});
  // Un 422 (filtre refusé) est affiché tel quel, même quand la liste précédente reste à l'écran.
  const refus =
    list.error !== null && isAxiosError(list.error) && list.error.response?.status === 422
      ? ((list.error.response.data as { message?: string } | undefined)?.message ?? 'Filtre refusé.')
      : null;
  const echec =
    (list.error !== null && list.data === undefined && refus === null) || (counts.error !== null && counts.data === undefined);

  const changer = (cle: keyof Filtres) => (e: ChangeEvent<HTMLSelectElement>) =>
    filtrer({ [cle]: e.target.value });

  return (
    <div>
      <PageHeader
        title="Newsletter et guide"
        subtitle="Abonnés à la newsletter et demandeurs du guide, sans entreprise. Ils rejoignent le hub de contacts une fois rattachés."
      />

      {echec ? (
        <QueryErrorState
          error={list.error ?? counts.error}
          contexte="la liste des personnes"
          onRetry={() => {
            void list.refetch();
            void counts.refetch();
          }}
        />
      ) : (
        <>
          <div className="mb-6 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
            <KpiCard label="Abonnés à la newsletter" value={chiffre(c?.by_statut_lettre.abonne)} tone="sky" />
            <KpiCard label="Demandeurs du guide sans abonnement" value={chiffre(c?.by_statut_lettre.aucun)} tone="violet" />
            <KpiCard label="Sans entreprise" value={chiffre(c?.non_rattachees)} tone="amber" />
            <KpiCard label="Désabonnés" value={chiffre(c?.by_statut_lettre.desabonne)} tone="slate" />
          </div>

          <Toolbar
            left={
              <>
                <Champ label="Recherche" htmlFor={null}>
                  <SearchInput
                    label="Rechercher une personne"
                    value={search}
                    onChange={(recherche) => filtrer({ recherche })}
                    placeholder="Adresse, nom…"
                    className="w-64"
                  />
                </Champ>
                <Champ label="Newsletter" htmlFor={`${idf}-lettre`}>
                  <select value={filtres.statut_lettre} onChange={changer('statut_lettre')} id={`${idf}-lettre`} className={SELECT_CLS}>
                    <option value="">Tous les statuts</option>
                    <option value="abonne">{STATUT_LETTRE_LABELS.abonne}</option>
                    <option value="desabonne">{STATUT_LETTRE_LABELS.desabonne}</option>
                    <option value="aucun">{STATUT_LETTRE_LABELS.aucun}</option>
                  </select>
                </Champ>
                <Champ label="Source" htmlFor={`${idf}-source`}>
                  <select value={filtres.source} onChange={changer('source')} id={`${idf}-source`} className={SELECT_CLS}>
                    <option value="">Toutes les sources</option>
                    {sources.map((s) => (
                      <option key={s} value={s}>
                        {SOURCE_PERSONNE_LABELS[s] ?? s}
                      </option>
                    ))}
                  </select>
                </Champ>
                <Champ label="Type d’adresse" htmlFor={`${idf}-nature`}>
                  <select value={filtres.nature} onChange={changer('nature')} id={`${idf}-nature`} className={SELECT_CLS}>
                    <option value="">Toutes les adresses</option>
                    <option value="pro">{NATURE_EMAIL_LABELS.pro}</option>
                    <option value="perso">{NATURE_EMAIL_LABELS.perso}</option>
                    <option value="inconnue">{NATURE_EMAIL_LABELS.inconnue}</option>
                  </select>
                </Champ>
                <Champ label="Rattachement" htmlFor={`${idf}-rattachement`}>
                  <select value={filtres.rattachee} onChange={changer('rattachee')} id={`${idf}-rattachement`} className={SELECT_CLS}>
                    <option value="">Rattachées ou non</option>
                    <option value="non">Sans entreprise</option>
                    <option value="oui">Rattachées à une entreprise</option>
                  </select>
                </Champ>
                {reseauActif && (
                  <Champ label="Réseau" htmlFor={`${idf}-reseau`}>
                    <select value={filtres.origine_reseau} onChange={changer('origine_reseau')} id={`${idf}-reseau`} className={SELECT_CLS}>
                      <option value="">Tous les réseaux</option>
                      {reseauxChoix.map((r) => (
                        <option key={r.reseau} value={r.reseau}>
                          {libelleReseau(r.reseau) ?? r.reseau}
                        </option>
                      ))}
                    </select>
                  </Champ>
                )}
                <label className="flex items-center gap-2 self-end pb-3 text-xs text-slate-700 dark:text-slate-300">
                  <input
                    type="checkbox"
                    checked={filtres.fermees === FERMEES_INCLURE}
                    onChange={(e) => filtrer({ fermees: e.target.checked ? FERMEES_INCLURE : '' })}
                    className="h-4 w-4 rounded border-slate-300 text-brand-600 focus:ring-brand-500"
                  />
                  Inclure les fermées
                </label>
              </>
            }
            right={
              <Button droit="exporter" variant="secondary" size="sm" disabled={exporting} onClick={() => void exporter()}>
                {exporting ? 'Export…' : 'Exporter le segment (CSV)'}
              </Button>
            }
          />

          <p className="mt-2 text-xs text-slate-600 dark:text-slate-300">L’export contient les personnes prospectables seulement.</p>

          {refus !== null && (
            <p role="alert" className="mt-3 rounded-lg bg-amber-50 px-3 py-2 text-xs text-amber-800 dark:bg-amber-950 dark:text-amber-200">
              {refus}
            </p>
          )}

          <div className="mt-4">
            {list.isLoading || list.isPlaceholderData ? (
              <ConsoleListSkeleton />
            ) : rows.length === 0 ? (
              <EmptyState
                title="Aucune personne dans ce segment"
                description="Les personnes arrivent depuis le site (newsletter confirmée, guide téléchargé) une fois le flux ouvert : rien à créer ici."
              />
            ) : (
              <Card padding="none" className="overflow-hidden">
                <ul className="divide-y divide-slate-100 dark:divide-slate-800">
                  {rows.map((p) => (
                    <li key={p.id} className="px-4 py-3">
                      <div className="flex flex-wrap items-baseline gap-x-3 gap-y-1">
                        <Link
                          to="/console/lettre-et-guide/$personneId"
                          params={{ personneId: String(p.id) }}
                          className="text-sm font-semibold text-slate-900 underline decoration-dotted underline-offset-2 hover:text-brand-600 dark:text-white"
                        >
                          {[p.first_name, p.last_name].filter(Boolean).join(' ') || p.email || `Personne ${p.id}`}
                        </Link>
                        <span className="text-xs text-slate-500 dark:text-slate-400">
                          {STATUT_LETTRE_LABELS[p.statut_lettre ?? 'aucun']} ·{' '}
                          {SOURCE_PERSONNE_LABELS[p.premiere_source] ?? p.premiere_source} ·{' '}
                          {NATURE_EMAIL_LABELS[p.email_nature]}
                        </span>
                        <BadgeOpposee opposition={p.opposition} />
                        {p.rattachee ? (
                          <span className="rounded-full bg-emerald-100 px-2 py-0.5 text-xs text-emerald-700 dark:bg-emerald-950 dark:text-emerald-300">
                            Rattachée · {p.entreprise ?? 'entreprise'}
                          </span>
                        ) : (
                          <span className="rounded-full bg-amber-100 px-2 py-0.5 text-xs text-amber-700 dark:bg-amber-950 dark:text-amber-300">
                            {/* Même règle que la fiche : sans prospection autorisée, le rattachement y est fermé. */}
                            {p.prospection_autorisee ? 'À rattacher' : 'Sans entreprise'}
                          </span>
                        )}
                      </div>
                      {reseauActif && (
                        <div className="mt-1 text-xs text-slate-500 dark:text-slate-400">
                          Réseau : <span data-testid="cellule-reseau">{(p.reseaux ?? []).map((r) => libelleReseau(r) ?? r).join(', ') || '—'}</span>
                        </div>
                      )}
                      <div className="mt-1 text-xs text-slate-500 dark:text-slate-400">
                        {p.email ?? '—'} · Dernière interaction : {formatDate(p.derniere_interaction_at)} · Conservée : aucune suppression automatique
                      </div>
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

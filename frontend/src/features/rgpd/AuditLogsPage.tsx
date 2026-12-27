import { useId, useMemo, useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { Link } from '@tanstack/react-router';
import { ScrollText, ShieldCheck } from 'lucide-react';
import {
  Button,
  Card,
  Champ,
  CompaniesTableSkeleton,
  Drawer,
  EmptyState,
  PageHeader,
  QueryErrorState,
  SearchInput,
  StatusPill,
  type StatusTone,
  Toolbar,
  cn,
  TableScroll,
} from '@/components/ui';
import { api } from '@/lib/api';
import { refuserDegrade } from '@/lib/lecture';
import { useConsoleFeatures } from '@/features/crm-console/useConsoleFeatures';
import { ResultatControle, type Controle } from './ResultatControle';

type Severity = 'info' | 'warning' | 'error' | 'critical';

interface AuditLog {
  id: number;
  event_type: string;
  path?: string | null;
  status_code?: number | null;
  ip?: string | null;
  user_agent?: string | null;
  created_at: string;
  current_hash: string;
  /** Produit concerné par l'action (DM1-COM). */
  produit?: 'crm' | 'envoi' | 'commun' | null;
  actor?: string | null;
  target?: string | null;
  severity?: Severity | null;
  payload?: unknown;
  previous_hash?: string | null;
  prev_hash?: string | null;
}

const SEVERITY_TONE: Record<Severity, StatusTone> = {
  info: 'info',
  warning: 'warning',
  error: 'danger',
  critical: 'danger',
};

/** Les mêmes mots que le filtre « Gravité ». */
const NOM_GRAVITE: Record<Severity, string> = { info: 'Info', warning: 'Attention', error: 'Erreur', critical: 'Critique' };

/** La ligne brute du serveur (`PUT` + `api/v1/users/…`) dite en français. L'adresse exacte reste dans le détail. */
const METHODES: Record<string, string> = { GET: 'Consultation ou export', POST: 'Ajout ou action', PUT: 'Modification', PATCH: 'Modification', DELETE: 'Suppression' };
const RUBRIQUES: Record<string, string> = {
  auth: 'Connexion', users: 'Utilisateurs', companies: 'Entreprises', contacts: 'Contacts', journalists: 'Journalistes', media: 'Médias',
  presse: 'Presse', 'rgpd-requests': 'Demandes RGPD', rgpd: 'Demandes RGPD', envoi: 'Envoi', collecte: 'Collecte', collectes: 'Collecte',
  coverage: 'Carte de France', settings: 'Réglages', workspaces: 'Espaces', audiences: 'Audiences', 'listes-manuelles': 'Listes',
  evenements: 'Événements', federations: 'Fédérations', tags: 'Étiquettes', 'prospects-segments': 'Segments', crm: 'CRM',
};

const libelleEvenement = (e: string): string => METHODES[e] ?? e;

function libelleChemin(chemin: string | null | undefined): string {
  if (!chemin) return '—';
  if (!chemin.startsWith('api/')) return chemin;
  const rubrique = chemin.replace(/^api\/(v1\/)?/, '').split('/')[0] ?? '';
  return RUBRIQUES[rubrique] ?? 'Autre action';
}

const GRID = '160px 180px minmax(160px,1.2fr) minmax(160px,1fr) 100px 130px 110px';
/** Avec la colonne « Produit » : seulement quand le serveur envoie le champ `produit`. */
const GRID_PRODUIT = '160px 180px 100px minmax(160px,1.2fr) minmax(160px,1fr) 100px 130px 110px';

const NOM_PRODUIT = { crm: 'CRM Pro', envoi: 'Envoi', commun: 'Commun' } as const;

function severityFromStatus(l: AuditLog): Severity {
  if (l.severity) return l.severity;
  const s = l.status_code ?? 200;
  if (s >= 500) return 'critical';
  if (s >= 400) return 'error';
  return 'info';
}

export function AuditLogsPage() {
  const [severityFilter, setSeverityFilter] = useState<Severity | ''>('');
  const [search, setSearch] = useState('');
  const [selected, setSelected] = useState<AuditLog | null>(null);
  const idGravite = useId();
  const { console_v2: consoleOuverte } = useConsoleFeatures();

  const list = useQuery({
    queryKey: ['audit-logs'],
    queryFn: async () => refuserDegrade((await api.get<{ data: AuditLog[] }>('/audit-logs')).data),
  });

  // Lancé par le bouton seulement ; gardé en mémoire pour rester affiché, même en revenant sur l'écran.
  const controle = useQuery({
    queryKey: ['audit-logs', 'controle'],
    queryFn: async () => (await api.get<Controle>('/audit-logs/verify-chain')).data,
    enabled: false,
    retry: false,
    staleTime: Infinity,
    gcTime: Infinity,
  });

  // DM1-COM : la colonne « Produit » n'apparaît que si le serveur envoie `produit`
  // sur au moins une ligne (la démo le fait, le vrai serveur pas encore) : en
  // production, le tableau reste celui d'avant.
  const avecProduit = (list.data?.data ?? []).some((l) => l.produit != null);
  const grille = avecProduit ? GRID_PRODUIT : GRID;

  const rows = useMemo(() => {
    const all = list.data?.data ?? [];
    return all.filter((l) => {
      if (severityFilter && severityFromStatus(l) !== severityFilter) return false;
      if (search) {
        const hay = `${libelleEvenement(l.event_type)} ${libelleChemin(l.path)} ${l.event_type} ${l.path ?? ''} ${l.actor ?? ''} ${l.ip ?? ''}`.toLowerCase();
        if (!hay.includes(search.toLowerCase())) return false;
      }
      return true;
    });
  }, [list.data, severityFilter, search]);

  return (
    <div>
      <PageHeader
        surTitre="Commun"
        title="Journal des actions"
        subtitle="Qui a fait quoi, et quand. Rien ne peut y être effacé."
        actions={
          <>
            {consoleOuverte ? <Link to="/console/journal" className="text-sm font-medium text-produit underline">Journal du CRM</Link> : null}
            <Button
              variant="primary"
              iconLeft={<ShieldCheck className="h-3.5 w-3.5" />}
              loading={controle.isFetching}
              onClick={() => void controle.refetch()}
            >
              Vérifier que rien n’a été modifié
            </Button>
          </>
        }
      />

      <ResultatControle controle={controle.data} echec={controle.isError} enCours={controle.isFetching} />

      <Toolbar
        left={
          <>
            <Champ label="Recherche" htmlFor={null}>
              <SearchInput
                label="Rechercher dans le journal d'audit"
                value={search}
                onChange={setSearch}
                placeholder="Événement, écran, adresse IP, auteur…"
                className="w-72"
              />
            </Champ>
            <Champ label="Gravité" htmlFor={idGravite}>
            <select
              id={idGravite}
              value={severityFilter}
              onChange={(e) => setSeverityFilter(e.target.value as Severity | '')}
              className="h-9 rounded-lg bg-white px-3 text-sm text-slate-900 ring-1 ring-slate-200 transition focus:outline-none focus:ring-2 focus:ring-slate-300 dark:bg-slate-900 dark:text-white dark:ring-slate-700"
            >
              <option value="">Toutes</option>
              <option value="info">Info</option>
              <option value="warning">Attention</option>
              <option value="error">Erreur</option>
              <option value="critical">Critique</option>
            </select>
            </Champ>
          </>
        }
      />

      {/* 🔴 D25-001. Le journal d'audit est une PREUVE de conformité : « Aucun
          journal d'audit » sous 403 ou sous 500 se lit « rien de sensible n'a
          été tracé ». C'est l'inverse exact de ce que le fichier promet
          (append-only, chaîne SHA-256) et le pire endroit où confondre un
          silence avec un vide. Ici encore le texte rendu était le même sous
          403, sous 500 et sur un journal réellement vide.
          `list.data === undefined` : on n'efface pas des lignes déjà obtenues
          si c'est un rafraîchissement qui a échoué (React Query v5 les garde). */}
      {list.error !== null && list.data === undefined ? (
        <QueryErrorState
          error={list.error}
          contexte="les journaux d’audit"
          onRetry={() => void list.refetch()}
        />
      ) : list.isLoading ? (
        <CompaniesTableSkeleton rows={10} />
      ) : rows.length === 0 ? (
        <EmptyState
          icon={<ScrollText className="h-10 w-10" />}
          title="Aucun journal d'audit"
          description={
            search || severityFilter
              ? 'Aucune action ne correspond à ces filtres.'
              : 'Les actions sensibles (connexions, RGPD, administration) seront inscrites ici, sans possibilité d’effacement.'
          }
        />
      ) : (
        <Card padding="none" className="overflow-hidden">
          {/* D30-002 — conteneur a defilement horizontal. Sans lui, les 1104 px
              de largeur minimale de ce tableau etaient coupes net par le
              `overflow-hidden` de la Card, sans aucun moyen de les atteindre. */}
          <TableScroll aria-label="Journal des actions" tableau template={grille}>
          <div
            role="row"
            className={cn(
              'sticky top-0 z-10 grid items-center gap-3 border-b border-slate-200 bg-slate-50/80 px-4 py-3 text-xs font-semibold uppercase tracking-wider text-slate-600 backdrop-blur',
              'dark:border-slate-800 dark:bg-slate-900/80 dark:text-slate-400',
            )}
            style={{ gridTemplateColumns: grille }}
          >
            <div role="columnheader">Quand</div>
            <div role="columnheader">Événement</div>
            {avecProduit ? <div role="columnheader">Produit</div> : null}
            <div role="columnheader">Écran ou action</div>
            <div role="columnheader">Acteur</div>
            <div role="columnheader">Gravité</div>
            <div role="columnheader">Adresse IP</div>
            <div role="columnheader">Empreinte</div>
          </div>
          <div role="rowgroup" className="divide-y divide-slate-100 dark:divide-slate-800">
            {rows.map((l) => {
              const sev = severityFromStatus(l);
              return (
                <button
                  key={l.id}
                  role="row"
                  onClick={() => setSelected(l)}
                  className="grid w-full items-center gap-3 px-4 py-3 text-left text-sm transition hover:bg-slate-50/70 dark:hover:bg-slate-800/30"
                  style={{ gridTemplateColumns: grille }}
                >
                  <div role="cell" className="text-xs text-slate-500">
                    {new Date(l.created_at).toLocaleString('fr-FR')}
                  </div>
                  <div role="cell" className="truncate font-medium text-slate-900 dark:text-white">
                    {libelleEvenement(l.event_type)}
                  </div>
                  {avecProduit ? (
                    <div role="cell" className="truncate text-xs text-slate-600">
                      {l.produit ? NOM_PRODUIT[l.produit] : '—'}
                    </div>
                  ) : null}
                  <div role="cell" className="truncate text-xs text-slate-500">
                    {libelleChemin(l.path)}
                  </div>
                  <div role="cell" className="truncate text-slate-600 dark:text-slate-300">
                    {l.actor ?? '—'}
                  </div>
                  <div role="cell">
                    <StatusPill tone={SEVERITY_TONE[sev]}>{NOM_GRAVITE[sev]}</StatusPill>
                  </div>
                  <div role="cell" className="truncate text-xs font-mono text-slate-500">
                    {l.ip ?? '—'}
                  </div>
                  <div role="cell" className="truncate font-mono text-xs text-slate-500">
                    {l.current_hash.slice(0, 12)}…
                  </div>
                </button>
              );
            })}
          </div>
          </TableScroll>
        </Card>
      )}

      <Drawer
        open={!!selected}
        onClose={() => setSelected(null)}
        title="Détail de l’action"
        width="lg"
      >
        {selected ? (
          <div className="space-y-3 text-sm">
            <div className="grid gap-2 sm:grid-cols-2">
              <div>
                <div className="text-xs font-semibold uppercase text-slate-500">Quand</div>
                <div>{new Date(selected.created_at).toLocaleString('fr-FR')}</div>
              </div>
              <div>
                <div className="text-xs font-semibold uppercase text-slate-500">Événement</div>
                <div className="font-medium">{libelleEvenement(selected.event_type)}</div>
              </div>
              <div>
                <div className="text-xs font-semibold uppercase text-slate-500">Écran ou action</div>
                <div className="text-xs">{libelleChemin(selected.path)}</div>
              </div>
              {selected.path?.startsWith('api/') ? (
                <div className="sm:col-span-2">
                  <div className="text-xs font-semibold uppercase text-slate-500">Adresse technique</div>
                  <div className="break-all font-mono text-xs">{`${selected.event_type} ${selected.path}`}</div>
                </div>
              ) : null}
              <div>
                <div className="text-xs font-semibold uppercase text-slate-500">Statut</div>
                <div className="font-mono text-xs">{selected.status_code ?? '—'}</div>
              </div>
              <div>
                <div className="text-xs font-semibold uppercase text-slate-500">Acteur</div>
                <div>{selected.actor ?? '—'}</div>
              </div>
              <div>
                <div className="text-xs font-semibold uppercase text-slate-500">Cible</div>
                <div>{selected.target ?? '—'}</div>
              </div>
              <div>
                <div className="text-xs font-semibold uppercase text-slate-500">Adresse IP</div>
                <div className="font-mono text-xs">{selected.ip ?? '—'}</div>
              </div>
              <div>
                <div className="text-xs font-semibold uppercase text-slate-500">User agent</div>
                <div className="truncate text-xs">{selected.user_agent ?? '—'}</div>
              </div>
            </div>

            <div>
              <div className="mb-1 text-xs font-semibold uppercase text-slate-500">
                Contrôle d’intégrité
              </div>
              <div className="rounded-lg bg-slate-50 p-3 text-xs font-mono dark:bg-slate-800/60">
                <div>
                  <span className="text-slate-500">précédente :</span>{' '}
                  {selected.previous_hash ?? selected.prev_hash ?? '—'}
                </div>
                <div>
                  <span className="text-slate-500">actuelle :</span> {selected.current_hash}
                </div>
              </div>
            </div>

            <div>
              <div className="mb-1 text-xs font-semibold uppercase text-slate-500">
                Données techniques
              </div>
              <pre role="group" aria-label="Détail technique" tabIndex={0} className="overflow-auto rounded-lg bg-slate-50 p-3 text-xs dark:bg-slate-800/60">
                {JSON.stringify(selected.payload ?? selected, null, 2)}
              </pre>
            </div>
          </div>
        ) : null}
      </Drawer>
    </div>
  );
}

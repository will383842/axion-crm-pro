import { useId, useState } from 'react';
import { keepPreviousData, useQuery } from '@tanstack/react-query';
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
import { Pagination } from '@/features/companies/components/Pagination';
import { useAntiRebond } from '@/hooks/useAntiRebond';
import { useEtatListe, usePageBornee } from '@/hooks/useEtatListe';
import { api, qualifierErreur } from '@/lib/api';
import { refuserDegrade } from '@/lib/lecture';
import { useConsoleFeatures } from '@/features/crm-console/useConsoleFeatures';
import { codesDuMot, libelleChemin, libelleEvenement } from './libellesJournal';
import { ResultatControle, type Controle } from './ResultatControle';

type Severity = 'info' | 'error' | 'critical';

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

/** Une page du journal ; `meta` absent : la démonstration, qui tient en une page. */
interface ReponseJournal {
  data: AuditLog[];
  meta?: { total: number; last_page: number };
}

const SEVERITY_TONE: Record<Severity, StatusTone> = {
  info: 'info',
  error: 'danger',
  critical: 'danger',
};

/** Les mêmes mots que le filtre « Gravité ». */
const NOM_GRAVITE: Record<Severity, string> = { info: 'Info', error: 'Erreur', critical: 'Critique' };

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
  // Le mot cherché peut être un nom : il reste dans l'onglet, jamais dans l'adresse.
  const { etat: { gravite, q }, page, filtrer, allerPage } = useEtatListe({ gravite: '', q: '' }, { permis: { gravite: ['', ...Object.keys(NOM_GRAVITE)] }, prives: ['q'] });
  // Une lettre seule ramènerait presque tout le journal : la recherche part à partir de deux.
  const saisi = useAntiRebond(q).trim();
  const mot = saisi.length >= 2 ? saisi : '';
  const [selected, setSelected] = useState<AuditLog | null>(null);
  const idGravite = useId();
  const { console_v2: consoleOuverte } = useConsoleFeatures();

  const list = useQuery({
    queryKey: ['audit-logs', 'liste', { gravite, mot, page }],
    // Pages, recherche et gravité : au serveur, sur tout le journal. Le mot part avec les codes que nos libellés lui donnent.
    queryFn: async () => refuserDegrade((await api.get<ReponseJournal>('/audit-logs', {
      params: { page, ...(gravite === '' ? {} : { gravite }), ...(mot === '' ? {} : { q: mot, ...codesDuMot(mot) }) },
    })).data),
    placeholderData: keepPreviousData,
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

  const rows = list.data?.data ?? [];
  const meta = list.data?.meta;
  usePageBornee(page, meta?.last_page, allerPage);
  const filtre = mot !== '' || gravite !== '';
  // Refusé par le serveur : aucune commande au-dessus d'un écran qui ne peut rien lire.
  const refuse = qualifierErreur(list.error).status === 403;

  return (
    <div>
      <PageHeader
        surTitre="Commun"
        title="Journal des actions"
        subtitle="Toutes les demandes faites au serveur, avec leur preuve : rien ne peut y être effacé. Pour relire simplement les connexions, les comptes et les fiches, ouvrez le « Journal du CRM »."
        actions={refuse ? null :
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

      {!refuse && saisi.length === 1 ? <p role="status" className="mb-2 text-sm text-slate-600">Tapez au moins 2 lettres pour chercher.</p> : null}

      {refuse ? null : <Toolbar
        left={
          <>
            <Champ label="Recherche" htmlFor={null}>
              <SearchInput
                label="Rechercher dans le journal d'audit"
                value={q}
                onChange={(texte) => { filtrer({ q: texte.slice(0, 100) }); }}
                placeholder="Événement, écran, adresse IP, auteur…"
                className="w-72"
              />
            </Champ>
            <Champ label="Gravité" htmlFor={idGravite}>
            <select
              id={idGravite}
              value={gravite}
              onChange={(e) => { filtrer({ gravite: e.target.value }); }}
              className="h-9 rounded-lg bg-white px-3 text-sm text-slate-900 ring-1 ring-slate-200 transition focus:outline-none focus:ring-2 focus:ring-slate-300 dark:bg-slate-900 dark:text-white dark:ring-slate-700"
            >
              <option value="">Toutes</option>
              <option value="info">Info</option>
              <option value="error">Erreur</option>
              <option value="critical">Critique</option>
            </select>
            </Champ>
          </>
        }
      />}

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
          title={filtre ? 'Aucune action ne correspond' : 'Aucun journal d\'audit'}
          {...(filtre ? { action: <Button variant="secondary" onClick={() => { filtrer({ gravite: '', q: '' }); }}>Effacer les filtres</Button> } : {})}
          description={
            filtre
              ? 'Aucune action ne correspond à votre recherche ou à la gravité choisie, dans tout le journal.'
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
                    {libelleEvenement(l.event_type, l.path)}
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
      {list.data === undefined ? null : <Pagination page={page} lastPage={meta?.last_page ?? 1} total={meta?.total} onChange={allerPage} />}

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
                <div className="font-medium">{libelleEvenement(selected.event_type, selected.path)}</div>
              </div>
              <div>
                <div className="text-xs font-semibold uppercase text-slate-500">Écran ou action</div>
                <div className="text-xs">{libelleChemin(selected.path)}</div>
              </div>
              {selected.path ? (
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
                <div className="text-xs font-semibold uppercase text-slate-500">Navigateur</div>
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

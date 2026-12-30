import { useMemo, useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { toast } from 'sonner';
import { AlertTriangle, Bot, FileText, ShieldAlert } from 'lucide-react';
import {
  Button,
  Card,
  Input,
  Modal,
  CardEyebrow,
  CardHeader,
  CardTitle,
  CompaniesTableSkeleton,
  Drawer,
  Chiffre,
  EmptyState,
  KpiCard,
  PageHeader,
  QueryErrorState,
  StatusPill,
  type StatusTone,
  cn,
  TableScroll,
  useAvantDePerdre,
  useFermetureRetenue,
} from '@/components/ui';
import { useUneFois } from '@/hooks/useUneFois';
import { api, messageApiLisible } from '@/lib/api';
import { refuserDegrade } from '@/lib/lecture';

type RiskClass = 'prohibited' | 'high' | 'limited' | 'minimal';

interface AiActEntry {
  id: number;
  system_name: string;
  purpose: string;
  risk_class: RiskClass;
  provider?: string | null;
  model?: string | null;
  impact_assessment: Record<string, unknown>;
  dpia_url?: string | null;
}

const RISK_TONE: Record<RiskClass, StatusTone> = {
  prohibited: 'danger',
  high: 'warning',
  limited: 'info',
  minimal: 'success',
};

const RISK_LABEL: Record<RiskClass, string> = {
  prohibited: 'Interdit',
  high: 'Élevé',
  limited: 'Limité',
  minimal: 'Faible',
};

const GRID = 'minmax(220px,2fr) 110px minmax(180px,1fr)';

/** Le nom enregistré est aussi une clé du serveur (`ClassementLlm::SYSTEME_IA`) : on ne le change qu'à l'affichage. */
const NOMS: Record<string, string> = {
  'LLM Router — Classification Axion-IA': 'Classement des entreprises',
  'Classement des commerciaux collectés (V3-11)': 'Classement des commerciaux collectés',
};
const nomDuSysteme = (nom: string): string => (Object.hasOwn(NOMS, nom) ? NOMS[nom] ?? nom : nom);
const nomDuFournisseur = (nom: string | null | undefined): string => nom?.replace('(fallback)', '(secours)') ?? '—';
const SUPERVISION: Record<string, string> = { systematic: 'Toujours : une personne contrôle' };

function supervision(e: AiActEntry): string {
  const brut = (e.impact_assessment as { human_oversight?: string } | null)?.human_oversight;
  return brut === undefined ? '—' : SUPERVISION[brut] ?? brut;
}

const VIDE = { system_name: '', purpose: '', risk_class: 'minimal' as RiskClass, provider: '', model: '' };
const CHAMPS = [['system_name', 'Nom de l’outil'], ['purpose', 'À quoi il sert'], ['provider', 'Fournisseur (facultatif)'], ['model', 'Modèle (facultatif)']] as const;

/** Montée à l’ouverture seulement : une saisie abandonnée ne revient pas. */
function FenetreAjoutOutil({ onFermer }: { onFermer: () => void }) {
  const [saisie, setSaisie] = useState(VIDE);
  const client = useQueryClient();
  const uneFois = useUneFois();
  const ajout = useMutation({
    mutationFn: async () => (await api.post<{ data: { id: number } }>('/ai-act/register', saisie)).status,
    onSuccess: (statut) => {
      // 200 : la même entrée vient d’être enregistrée, rien n’a été ajouté.
      if (statut === 200) toast.info('Cette entrée est déjà au registre');
      else toast.success('Outil ajouté au registre');
      onFermer();
      void client.invalidateQueries({ queryKey: ['ai-act-register'] });
    },
    onSettled: () => { uneFois.liberer(); },
  });
  const complet = saisie.system_name.trim() !== '' && saisie.purpose.trim() !== '';

  const aPerdre = useAvantDePerdre((Object.keys(VIDE) as (keyof typeof VIDE)[]).some((cle) => saisie[cle] !== VIDE[cle]));
  const retenue = useFermetureRetenue(ajout.isPending, aPerdre.garder(onFermer), ajout.isPaused);

  return (
      <Modal
        open
        onClose={retenue.fermer}
        title="Ajouter un outil d’IA"
        footer={
          <>
            <Button variant="secondary" onClick={retenue.fermer}>Annuler</Button>
            <Button loading={ajout.isPending} disabled={!complet} onClick={() => uneFois.lancer(() => ajout.mutate())}>Ajouter</Button>
          </>
        }
      >
        <fieldset disabled={ajout.isPending} className="min-w-0 space-y-3">
          {CHAMPS.map(([cle, nom]) => (
            <label key={cle} className="block text-sm font-medium text-slate-700 dark:text-slate-200">
              {nom}
              <Input value={saisie[cle]} maxLength={cle === 'purpose' ? 5000 : 255} onChange={(e) => setSaisie({ ...saisie, [cle]: e.target.value })} />
            </label>
          ))}
          <label className="block text-sm font-medium text-slate-700 dark:text-slate-200">
            Niveau de risque
            <select
              value={saisie.risk_class}
              onChange={(e) => setSaisie({ ...saisie, risk_class: e.target.value as RiskClass })}
              className="block h-9 w-full rounded-lg bg-white px-3 text-sm ring-1 ring-slate-200 dark:bg-slate-900 dark:ring-slate-700"
            >
              {(Object.keys(RISK_LABEL) as RiskClass[]).map((r) => <option key={r} value={r}>{RISK_LABEL[r]}</option>)}
            </select>
          </label>
          {ajout.isError ? <p role="alert" className="text-sm text-rose-700">{messageApiLisible(ajout.error) ?? 'Ajout impossible.'}</p> : null}
        </fieldset>
        {retenue.avis}
      </Modal>
  );
}

function AjouterOutil() {
  const [ouvert, setOuvert] = useState(false);
  return (
    <>
      <Button droit="traiterRgpd" onClick={() => setOuvert(true)}>Ajouter une entrée</Button>
      {ouvert ? <FenetreAjoutOutil onFermer={() => setOuvert(false)} /> : null}
    </>
  );
}

export function AiActRegisterPage() {
  const [selected, setSelected] = useState<AiActEntry | null>(null);

  const { data, isLoading, error, refetch } = useQuery({
    queryKey: ['ai-act-register'],
    queryFn: async () => refuserDegrade((await api.get<{ data: AiActEntry[] }>('/ai-act/register')).data),
  });

  // DETTE 2026-08-13 (Gate 0 CI) : `rows` change d'identité à chaque rendu, ce
  // qui invalide le useMemo ci-dessous. Correctif = mémoïser `rows`, hors
  // périmètre de la PR outillage — avertissement figé explicitement ici.
  // eslint-disable-next-line react-hooks/exhaustive-deps
  const rows = data?.data ?? [];

  const kpis = useMemo(() => {
    const total = rows.length;
    const high = rows.filter((r) => r.risk_class === 'high' || r.risk_class === 'prohibited').length;
    return { total, high };
  }, [rows]);
  const chiffre = (n: number) => <Chiffre valeur={data === undefined ? null : n} enAttente={error === null} />;

  return (
    <div>
      <PageHeader
        title="Registre de l’IA"
        subtitle="Les outils d’IA utilisés et leur niveau de risque."
        actions={<AjouterOutil />}
      />

      <div className="mb-4 rounded-2xl border-l-4 border-sky-400 bg-sky-50 p-4 text-sm text-sky-900 dark:border-sky-700 dark:bg-sky-950/40 dark:text-sky-200">
        <p className="flex items-start gap-2">
          <FileText className="mt-0.5 h-4 w-4 shrink-0" />
          <span>
            Un outil au niveau de risque <strong>élevé</strong> doit être décrit ici en détail : analyse
            des risques, mesures prises, contrôle par une personne et révision chaque année.
          </span>
        </p>
      </div>

      <div className="mb-6 grid gap-3 sm:grid-cols-2 lg:grid-cols-2">
        <KpiCard tone="slate" label="Outils d’IA enregistrés" value={chiffre(kpis.total)} icon={<Bot className="h-4 w-4" />} />
        <KpiCard
          tone="rose"
          label="Risque élevé"
          value={chiffre(kpis.high)}
          sublabel="interdits compris"
          icon={<ShieldAlert className="h-4 w-4" />}
        />
      </div>

      {error !== null && data === undefined ? (
        <QueryErrorState error={error} contexte="le registre des outils d’IA" onRetry={() => void refetch()} />
      ) : isLoading ? (
        <CompaniesTableSkeleton rows={3} />
      ) : rows.length === 0 ? (
        <EmptyState
          icon={<Bot className="h-10 w-10" />}
          title="Aucun outil d’IA enregistré"
          description="Les outils d’IA apparaissent ici une fois le serveur installé."
        />
      ) : (
        <Card padding="none" className="overflow-hidden">
          {/* D30-002 — conteneur a defilement horizontal. Sans lui, les 1002 px
              de largeur minimale de ce tableau etaient coupes net par le
              `overflow-hidden` de la Card, sans aucun moyen de les atteindre. */}
          <TableScroll aria-label="Registre de l’IA" tableau template={GRID}>
          <div
            role="row"
            className={cn(
              'sticky top-0 z-10 grid items-center gap-3 border-b border-slate-200 bg-slate-50/80 px-4 py-3 text-xs font-semibold uppercase tracking-wider text-slate-600 backdrop-blur',
              'dark:border-slate-800 dark:bg-slate-900/80 dark:text-slate-400',
            )}
            style={{ gridTemplateColumns: GRID }}
          >
            <div role="columnheader">Cas d'usage</div>
            <div role="columnheader">Risque</div>
            <div role="columnheader">Fournisseur · Modèle</div>
          </div>
          <div role="rowgroup" className="divide-y divide-slate-100 dark:divide-slate-800">
            {rows.map((e) => (
              <button
                key={e.id}
                onClick={() => setSelected(e)}
                role="row"
                className="grid w-full items-center gap-3 px-4 py-3 text-left text-sm transition hover:bg-slate-50/70 dark:hover:bg-slate-800/30"
                style={{ gridTemplateColumns: GRID }}
              >
                <div role="cell" className="min-w-0">
                  <div className="truncate font-medium text-slate-900 dark:text-white">
                    {nomDuSysteme(e.system_name)}
                  </div>
                  <div className="truncate text-xs text-slate-500">{e.purpose}</div>
                </div>
                <div role="cell">
                  <StatusPill tone={RISK_TONE[e.risk_class]} forme={e.risk_class !== 'high' && e.risk_class !== 'prohibited'}>
                    {e.risk_class === 'high' || e.risk_class === 'prohibited' ? (
                      <AlertTriangle className="-ml-0.5 mr-0.5 h-3 w-3" />
                    ) : null}
                    {RISK_LABEL[e.risk_class]}
                  </StatusPill>
                </div>
                <div role="cell" className="min-w-0">
                  <div className="truncate text-slate-700 dark:text-slate-200">
                    {nomDuFournisseur(e.provider)}
                  </div>
                  <div className="truncate font-mono text-xs text-slate-500">
                    {e.model ?? '—'}
                  </div>
                </div>
              </button>
            ))}
          </div>
          </TableScroll>
        </Card>
      )}

      <Drawer
        open={!!selected}
        onClose={() => setSelected(null)}
        title={selected === null ? 'Détail de l’outil d’IA' : nomDuSysteme(selected.system_name)}
        width="lg"
      >
        {selected ? (
          <div className="space-y-4">
            <div className="flex flex-wrap items-center gap-2">
              <StatusPill tone={RISK_TONE[selected.risk_class]}>
                Risque : {RISK_LABEL[selected.risk_class]}
              </StatusPill>
            </div>

            <Card>
              <CardHeader>
                <div>
                  <CardEyebrow>Finalité</CardEyebrow>
                  <CardTitle className="mt-1 text-base">Objet du traitement</CardTitle>
                </div>
              </CardHeader>
              <p className="text-sm text-slate-700 dark:text-slate-200">{selected.purpose}</p>
            </Card>

            <div className="grid gap-3 sm:grid-cols-2">
              <Card>
                <CardEyebrow>Fournisseur</CardEyebrow>
                <p className="mt-1 text-sm">{nomDuFournisseur(selected.provider)}</p>
              </Card>
              <Card>
                <CardEyebrow>Modèle</CardEyebrow>
                <p className="mt-1 font-mono text-xs">{selected.model ?? '—'}</p>
              </Card>
              <Card>
                <CardEyebrow>Supervision humaine</CardEyebrow>
                <p className="mt-1 text-sm">
                  {supervision(selected)}
                </p>
              </Card>
              {selected.dpia_url ? (
                <Card>
                  <CardEyebrow>Étude d’impact sur les données</CardEyebrow>
                  {/* Texte libre côté serveur : seule une adresse web devient un lien. */}
                  <p className="mt-1 break-all text-sm">
                    {/^https?:\/\//i.test(selected.dpia_url) ? <a href={selected.dpia_url} target="_blank" rel="noreferrer" className="underline">{selected.dpia_url}</a> : selected.dpia_url}
                  </p>
                </Card>
              ) : null}
              <Card>
                <CardEyebrow>Route de désinscription</CardEyebrow>
                <p className="mt-1 font-mono text-xs">
                  {(selected.impact_assessment as { opt_out_route?: string })?.opt_out_route ??
                    '/rgpd/requests'}
                </p>
              </Card>
            </div>

            <Card>
              <CardHeader>
                <div>
                  <CardEyebrow>Analyse d'impact</CardEyebrow>
                  <CardTitle className="mt-1 text-base">Analyse complète</CardTitle>
                </div>
              </CardHeader>
              <pre role="group" aria-label="Détail technique" tabIndex={0} className="overflow-auto rounded-lg bg-slate-50 p-3 text-xs dark:bg-slate-800/60">
                {JSON.stringify(selected.impact_assessment, null, 2)}
              </pre>
            </Card>
          </div>
        ) : null}
      </Drawer>
    </div>
  );
}

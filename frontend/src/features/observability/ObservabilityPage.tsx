import { useQuery } from '@tanstack/react-query';
import { Link } from '@tanstack/react-router';
import { Activity, AlertTriangle, MailCheck, Archive, MapPin } from 'lucide-react';
import { Card, Chiffre, KpiCard, PageHeader, QueryErrorState, SiDroit } from '@/components/ui';
import { api } from '@/lib/api';
import { misAJour } from '@/lib/fraicheur';
import { relireSiBesoin } from '@/lib/lecture';
import { ReglagesTechniques } from '@/features/settings/ReglagesTechniques';
import { CarteSauvegardes, type EtatSauvegardes } from './CarteSauvegardes';
import { elementConcerne, libelleEvenementMetier, libelleMotifArchivage, type ElementConcerne } from './libelles';

interface ObservabilitySummary {
  waterfall_errors_24h: number | null;
  /** Une rubrique que le serveur n'a pas pu lire vaut `null` et figure dans `indisponibles` : jamais zéro. */
  hunter_quota_month: { used: number; soft_limit: number; percent: number } | null;
  google_places_quota: { used: number; soft_limit: number; percent: number; pending_companies: number } | null;
  indisponibles?: string[];
  archive_reasons: Record<string, number> | null;
  audience_failures_7d: number | null;
  /** Réceptions depuis le site (`null` : illisible). Absent d'un serveur plus ancien. */
  site_sync?: { ingested_today: number; ingested_7d: number; last_ingested_at: string | null } | null;
  /** File des envois vers le site (`null` : illisible). La route ne date pas les envois. */
  outbound?: { pending: number; gave_up: number } | null;
  /** Date du calcul (chiffres gardés en cache côté serveur). */
  calcule_le?: string;
  /** Présent seulement quand le serveur annonce les sauvegardes (la carte reste cachée sinon). */
  sauvegardes?: EtatSauvegardes;
  /** Écritures du journal des actions qui ont échoué (`null` : compteur illisible). Absent d'un serveur plus ancien. */
  journal_actions?: { echecs_7j: number | null; dernier_echec_le: string | null };
  recent_events: Array<{
    id: number;
    action: string;
    resource_type: string | null;
    resource_id: string | null;
    context: Record<string, unknown> | null;
    created_at: string;
  }> | null;
}

/** Les rubriques en clair, pour dire lesquelles manquent. */
const RUBRIQUES: Readonly<Record<string, string>> = {
  waterfall_errors_24h: 'erreurs d’enrichissement',
  archive_reasons: 'archivages',
  hunter_quota_month: 'quota Hunter.io',
  google_places_quota: 'quota Google Places',
  audience_failures_7d: 'échecs de mise à jour de segment',
  recent_events: 'derniers événements',
  site_sync: 'réceptions depuis le site',
  outbound: 'envois vers le site',
};
const ILLISIBLE = 'lecture impossible pour le moment';

/**
 * Sprint H4 — Dashboard observabilité.
 * KPI cards + table dernières 50 business_events.
 * Data via /api/v1/observability/summary, servi depuis un cache de 5 min par
 * espace côté serveur (le calcul complet peut prendre plusieurs secondes).
 */
export function ObservabilityPage() {
  // P1-12 — les réglages techniques quittent les Paramètres et vivent ici,
  // sous « Technique ». Ils s'affichent même si le résumé ne se charge pas.
  // Même droit que le menu et que la route `/observability/summary`.
  return (
    <SiDroit droit="gererEspace" sinon={<PageHeader title="État des serveurs du CRM" subtitle="Cette page est réservée au propriétaire." />}>
      <div className="space-y-10">
        <SanteDuSysteme />
        <ReglagesTechniques />
      </div>
    </SiDroit>
  );
}

function SanteDuSysteme() {
  const { data, isLoading, error, refetch } = useQuery({
    queryKey: ['observability', 'summary'],
    queryFn: async () => {
      const res = await api.get<{ data: ObservabilitySummary | null }>('/observability/summary');
      return res.data.data;
    },
    // `null` : le serveur calcule encore (cache vide) ; on redemande plus vite, un temps.
    refetchInterval: (q) => relireSiBesoin(q, q.state.data === null) || 30_000,
    // 2026-10-03 — pas de nouvel essai automatique. Avec les trois essais par
    // défaut (et 30 s de délai chacun), une réponse lente laissait l'écran
    // plus d'une minute et demie sur « Chargement… » avant d'avouer l'échec.
    // L'état d'erreur propose « Réessayer », et le rafraîchissement toutes
    // les 30 s retente de lui-même.
    retry: false,
  });

  if (isLoading) {
    return <div className="text-sm text-slate-500">Chargement de la santé du système…</div>;
  }
  if (error !== null && data === undefined) {
    // P0-3 — le composant d'erreur partagé : nature de l'échec + « Réessayer ».
    return (
      <div>
        <QueryErrorState error={error} contexte="la santé du système" onRetry={() => void refetch()} />
      </div>
    );
  }
  if (data === null) {
    return <div role="status" className="text-sm text-slate-500">Le serveur calcule la santé du système : les chiffres arrivent dans un instant.</div>;
  }
  if (!data) {
    return null;
  }

  const calculeLe = misAJour(data.calcule_le);
  const { google_places_quota: places, hunter_quota_month: hunter } = data;
  const manquantes = (data.indisponibles ?? []).map((r) => RUBRIQUES[r] ?? r);
  const { waterfall_errors_24h: erreurs, archive_reasons: motifs } = data;
  const totalArchived = motifs === null ? null : Object.values(motifs).reduce((a, b) => a + b, 0);

  return (
    <div className="space-y-6">
      <PageHeader
        title="État des serveurs du CRM"
        subtitle="Les traitements automatiques tournent-ils bien ? Quotas, archivages, erreurs."
        {...(calculeLe === null ? {} : { badge: <span className="text-xs text-slate-500">Chiffres {calculeLe}</span> })}
      />

      {manquantes.length > 0 ? (
        <p role="alert" className="rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900">
          Le serveur n’a pas pu lire : {manquantes.join(', ')}. Ces chiffres sont inconnus, pas nuls.
        </p>
      ) : null}

      <div className="grid grid-cols-1 gap-4 md:grid-cols-2 xl:grid-cols-5">
        <KpiCard
          label="Erreurs d’enrichissement (24 h)"
          value={<Chiffre valeur={erreurs} />}
          {...(erreurs === null ? { sublabel: ILLISIBLE } : {})}
          icon={<AlertTriangle className="size-4" />}
          tone={erreurs === null ? 'amber' : erreurs > 10 ? 'rose' : 'slate'}
        />
        {places === null ? <KpiCard label="Quota Google Places (mois)" value={<Chiffre valeur={null} />} sublabel={ILLISIBLE} icon={<MapPin className="size-4" />} tone="amber" /> : <KpiCard
          label="Quota Google Places (mois)"
          value={places.soft_limit > 0 ? `${places.used} / ${places.soft_limit}` : 'Non réglé'}
          sublabel={
            places.soft_limit <= 0 ? 'Aucun plafond posé sur le serveur.' :
            places.pending_companies > 5000
              ? `${places.pending_companies} ${places.pending_companies > 1 ? 'fiches' : 'fiche'} en attente : le quota est peut-être trop bas.`
              : places.pending_companies > 0
              ? `${places.percent}% utilisé · ${places.pending_companies} en attente (reprise le 1er du mois)`
              : `${places.percent}% utilisé · fiches qui ont déjà un e-mail ignorées`
          }
          progress={places.percent}
          icon={<MapPin className="size-4" />}
          tone={
            places.pending_companies > 5000
              ? 'rose'
              : places.percent >= 100
              ? 'rose'
              : places.percent > 80
              ? 'amber'
              : 'sky'
          }
        />}
        {hunter === null ? <KpiCard label="Quota Hunter.io (mois)" value={<Chiffre valeur={null} />} sublabel={ILLISIBLE} icon={<MailCheck className="size-4" />} tone="amber" /> : <KpiCard
          label="Quota Hunter.io (mois)"
          value={`${hunter.used} / ${hunter.soft_limit}`}
          sublabel={`${hunter.percent}% utilisé`}
          progress={hunter.percent}
          icon={<MailCheck className="size-4" />}
          tone={hunter.percent > 80 ? 'amber' : 'sky'}
        />}
        <KpiCard
          label="Entreprises archivées"
          value={<Chiffre valeur={totalArchived} />}
          {...(totalArchived === null ? { sublabel: ILLISIBLE } : {})}
          icon={<Archive className="size-4" />}
          tone="slate"
        />
        <KpiCard
          label="Échecs de mise à jour de segment (7 j)"
          value={<Chiffre valeur={data.audience_failures_7d} />}
          {...(data.audience_failures_7d === null ? { sublabel: ILLISIBLE } : {})}
          icon={<Activity className="size-4" />}
          tone={data.audience_failures_7d === 0 ? 'emerald' : 'amber'}
        />
      </div>

      {data.journal_actions !== undefined && data.journal_actions.echecs_7j !== 0 && (
        <div role="alert" className="rounded-lg border border-rose-200 bg-rose-50 p-4 text-sm text-rose-900">
          {data.journal_actions.echecs_7j === null
            ? 'Journal des actions : impossible de savoir si des écritures ont échoué.'
            : `Journal des actions : ${data.journal_actions.echecs_7j} écriture(s) en échec sur 7 jours. Des actions récentes n’y figurent pas.`}
          {data.journal_actions.dernier_echec_le
            ? ` Dernier échec : ${new Date(data.journal_actions.dernier_echec_le).toLocaleString('fr-FR', { timeZone: 'Europe/Paris' })}.`
            : null}
        </div>
      )}

      {data.sauvegardes !== undefined && <CarteSauvegardes etat={data.sauvegardes} />}

      {(data.site_sync !== undefined || data.outbound !== undefined) && (
        <Card>
          <CardSection title="Échanges avec le site">
            <div role="group" aria-label="Échanges avec le site" className="space-y-2">
              <Echanges
                nom="Réceptions depuis le site"
                tuiles={data.site_sync == null ? null : [
                  ['Reçus aujourd’hui', data.site_sync.ingested_today],
                  ['Reçus sur 7 jours', data.site_sync.ingested_7d],
                  ['Dernière réception', data.site_sync.last_ingested_at === null ? 'Aucune' : dateDeParis(data.site_sync.last_ingested_at)],
                ]}
              />
              <Echanges
                nom="Envois vers le site"
                tuiles={data.outbound == null ? null : [
                  ['Envois en attente', data.outbound.pending],
                  ['Envois abandonnés', data.outbound.gave_up],
                ]}
              />
            </div>
          </CardSection>
        </Card>
      )}

      <Card>
        <CardSection title="Archivages par raison">
          {motifs === null ? (
            <div role="status" className="text-sm text-amber-800">Les archivages n’ont pas pu être lus.</div>
          ) : Object.entries(motifs).length === 0 ? (
            <div className="text-sm text-slate-500">Aucun archivage enregistré.</div>
          ) : (
            <div className="grid grid-cols-2 gap-2 text-sm md:grid-cols-5">
              {motifsEnClair(motifs).map(([libelle, count]) => (
                <div
                  key={libelle}
                  className="rounded-lg border border-slate-200 bg-slate-50 p-3 dark:border-slate-700 dark:bg-slate-800/40"
                >
                  <div className="text-xs text-slate-500">{libelle}</div>
                  <div className="text-lg font-semibold">{count}</div>
                </div>
              ))}
            </div>
          )}
        </CardSection>
      </Card>

      <Card>
        <CardSection title="50 derniers événements">
          {calculeLe === null ? null : <p className="mb-2 text-xs text-slate-500">Événements {calculeLe}</p>}
          <div role="group" aria-label="50 derniers événements" tabIndex={0} className="max-h-[480px] overflow-y-auto text-sm">
            {data.recent_events === null ? (
              <div role="status" className="text-amber-800">Les derniers événements n’ont pas pu être lus.</div>
            ) : data.recent_events.length === 0 ? (
              <div className="text-slate-500">Aucun événement récent.</div>
            ) : (
              <table className="w-full">
                <thead className="sticky top-0 bg-white text-xs uppercase text-slate-500 dark:bg-slate-900">
                  <tr>
                    <th className="p-2 text-left">Date</th>
                    <th className="p-2 text-left">Action</th>
                    <th className="p-2 text-left">Élément</th>
                  </tr>
                </thead>
                <tbody>
                  {data.recent_events.map((event) => (
                    <tr key={event.id} className="border-t border-slate-100 dark:border-slate-800">
                      <td className="p-2 text-xs text-slate-500">
                        {new Date(event.created_at).toLocaleString('fr-FR')}
                      </td>
                      <td className="p-2 text-xs">{libelleEvenementMetier(event.action)}</td>
                      <td className="p-2 text-xs text-slate-500">
                        <ElementCell element={elementConcerne(event.resource_type, event.resource_id)} />
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            )}
          </div>
        </CardSection>
      </Card>
    </div>
  );
}

/**
 * Les motifs d'archivage en clair, regroupés par libellé (deux codes inconnus
 * tombent tous deux sous « Autre raison » : une seule tuile, leurs nombres
 * additionnés).
 */
function motifsEnClair(motifs: Record<string, number>): Array<[string, number]> {
  const parLibelle = new Map<string, number>();
  for (const [motif, nombre] of Object.entries(motifs)) {
    const libelle = libelleMotifArchivage(motif);
    parLibelle.set(libelle, (parLibelle.get(libelle) ?? 0) + nombre);
  }
  return [...parLibelle.entries()];
}

/** Le serveur rend « 2026-12-28 09:30:00+00 » : remis au format strict, le seul que tous les navigateurs lisent. */
function dateDeParis(date: string): string {
  return new Date(date.replace(' ', 'T').replace(/([+-]\d{2})$/, '$1:00')).toLocaleString('fr-FR', { timeZone: 'Europe/Paris' });
}

function Echanges({ nom, tuiles }: { nom: string; tuiles: Array<[string, number | string]> | null }) {
  if (tuiles === null) return <p className="text-sm text-amber-800">{nom} : {ILLISIBLE}.</p>;
  return (
    <dl className="grid grid-cols-2 gap-2 text-sm md:grid-cols-3">
      {tuiles.map(([libelle, valeur]) => (
        <div key={libelle} className="rounded-lg border border-slate-200 bg-slate-50 p-3 dark:border-slate-700 dark:bg-slate-800/40">
          <dt className="text-xs text-slate-500">{libelle}</dt>
          <dd className="text-lg font-semibold">{valeur}</dd>
        </div>
      ))}
    </dl>
  );
}

const CLASSE_LIEN = 'text-indigo-700 hover:underline dark:text-indigo-300';

function ElementCell({ element }: { element: ElementConcerne | null }) {
  if (element === null) return <>—</>;
  const { texte, lien } = element;
  if (lien === null) return <>{texte}</>;
  switch (lien.to) {
    case '/companies/$companyId':
      return (
        <Link to="/companies/$companyId" params={lien.params} className={CLASSE_LIEN}>
          {texte}
        </Link>
      );
    case '/audiences/$audienceId':
      return (
        <Link to="/audiences/$audienceId" params={lien.params} className={CLASSE_LIEN}>
          {texte}
        </Link>
      );
    case '/listes/$listeId':
      return (
        <Link to="/listes/$listeId" params={lien.params} className={CLASSE_LIEN}>
          {texte}
        </Link>
      );
  }
}

function CardSection({ title, children }: { title: string; children: React.ReactNode }) {
  return (
    <div className="p-4">
      <h3 className="mb-3 text-sm font-medium text-slate-700 dark:text-slate-200">{title}</h3>
      {children}
    </div>
  );
}

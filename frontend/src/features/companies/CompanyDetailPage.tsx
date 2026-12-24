import { useState, useMemo } from 'react';
import { useParams } from '@tanstack/react-router';
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import { toast } from 'sonner';
import {
  Avatar,
  Breadcrumbs,
  Button,
  Card,
  CardEyebrow,
  CardHeader,
  CardTitle,
  DropdownMenu,
  EmptyState,
  IconButton,
  PageShell,
  QualityBadge,
  QueryErrorState,
  SizeCategoryBadge,
  Spinner,
  cn,
} from '@/components/ui';
import { api, qualifierErreur } from '@/lib/api';
import { rechercheDeLaListe } from '@/hooks/useEtatListe';
import { ContactsCard, type ContactItem } from './components/ContactsCard';
import { RecuDeLaConsoleCard, type ContactAvecRole, type RecuConsole } from './components/RecuDeLaConsoleCard';
import { QualityScoreCard } from './components/QualityScoreCard';
import { EnrichmentTimeline, deriveTimelineFromSignals } from './components/EnrichmentTimeline';
import { ApporteursEchangesCard } from './components/ApporteursEchangesCard';
import { EvenementsCard } from './components/EvenementsCard';
import { TachesCrmCard } from './components/TachesCrmCard';
import { EtiquettesCard, type EtiquetteFiche } from './components/EtiquettesCard';
import { ListesDeLaFiche } from '@/features/listes/ListesDeLaFiche';
import { RelationCard } from './components/RelationCard';
import type { LifecycleStage, RelationType } from '@/features/crm-console/types';
import { libelleCategorieJuridique } from '@/lib/categories-juridiques';
import { libelleActivite } from '@/lib/naf-divisions';
import { libelleEffectif } from './effectif';
import { LibelleEtCode } from './components/LibelleEtCode';
import { libelleFermeture } from './fermees';
import { useProduits } from '@/features/socle/produits/useProduits';
import { SuiviCommercialCard, type AffaireFiche } from './components/SuiviCommercialCard';
import { HistoriqueCard, type LigneHistorique } from './components/HistoriqueCard';
import { LiensEntreprisesCard, type LienFiche } from './components/LiensEntreprisesCard';
import { EnvoisRecusCard, type EnvoiFiche } from './components/EnvoisRecusCard';

interface CompanyDetail {
  id: number;
  siren: string;
  denomination?: string | null;
  archive_reason?: string | null;
  naf?: string | null;
  naf_label?: string | null;
  legal_form?: string | null;
  effectif_range?: string | null;
  size_category?: string | null;
  address?: string | null;
  postcode?: string | null;
  city?: string | null;
  department?: string | null;
  website?: string | null;
  phone?: string | null;
  linkedin_url?: string | null;
  quality_score?: number | null;
  quality_breakdown?: {
    email?: number | null;
    phone?: number | null;
    website?: number | null;
    contact?: number | null;
  } | null;
  priority?: string | null;
  /** Fermeture INSEE (`AAAA-MM-JJ`), `null` si l'entreprise est active. */
  insee_ferme_le?: string | null;
  signals?: Record<string, unknown>;
  created_at?: string | null;
  enriched_at?: string | null;
  contacts?: (ContactItem & ContactAvecRole)[];
  tags?: EtiquetteFiche[];
  // Chantiers B et D (2026-10-01).
  relation_type?: RelationType;
  lifecycle_stage?: LifecycleStage;
  relation_saisie_manuelle_at?: string | null;
  joignabilite?: string | null;
  // Lot O14 (05/10/2026) — IDCC et OPCO, en lecture seule (`companies_opco`).
  opco?: CompanyOpco | null;
  // Lot C2 — ce que la console envoie (`metadata.console`), en lecture seule.
  metadata?: { console?: RecuConsole | null } | null;
  // DM1-ENT — suivi commercial, groupe et envois venus d'Envoi.
  responsable?: string | null;
  affaire?: AffaireFiche | null;
  historique?: LigneHistorique[];
  liens?: LienFiche[];
  envois?: EnvoiFiche[];
}

interface CompanyOpco {
  idcc: string | null;
  opco: string | null;
  opco_libelle: string | null;
  opco_gestion: string | null;
  opco_gestion_libelle: string | null;
  source: 'siro' | 'saisie';
  releve_le: string | null;
  mention: string;
}

export function CompanyDetailPage() {
  const qc = useQueryClient();
  const { companyId } = useParams({ strict: false }) as { companyId?: string };
  const [showRaw, setShowRaw] = useState(false);
  const envoiActif = useProduits().envoi === 'actif';

  const { data: c, isLoading, isError, error, refetch } = useQuery({
    queryKey: ['company', companyId],
    queryFn: async () => (await api.get<CompanyDetail>(`/companies/${companyId}`)).data,
    enabled: !!companyId,
  });

  const enrichMut = useMutation({
    // H46-008 — le generique ferme le `any` que rendait `api.post` sans
    // parametre ; la suppression `no-unsafe-return` correspondante a ete
    // retiree de `frontend/eslint-suppressions.json` dans le meme geste.
    //
    // Mesure du 2026-08-22, `CompaniesController::enrich()` : la fiche est
    // rendue A LA RACINE, `->fresh()->load('contacts')` et masquee — donc la
    // MEME forme que la lecture ci-dessus. On reemploie `CompanyDetail` plutot
    // que d'ecrire un second type parallele, qui divergerait a la premiere
    // colonne ajoutee.
    mutationFn: async () => (await api.post<CompanyDetail>(`/companies/${companyId}/enrich`)).data,
    onSuccess: () => {
      toast.success('Enrichissement lancé');
      qc.invalidateQueries({ queryKey: ['company', companyId] });
    },
    onError: () => toast.error('Échec lancement enrichissement'),
  });

  const timeline = useMemo(() => deriveTimelineFromSignals(c?.signals), [c?.signals]);

  if (isLoading) {
    return (
      <PageShell title="Chargement…">
        <div className="flex items-center gap-2 text-sm text-slate-500">
          <Spinner /> Chargement de la fiche entreprise…
        </div>
      </PageShell>
    );
  }
  // P0-3 — « Introuvable » seulement sur un VRAI 404. Une panne, un refus de
  // droits ou un réseau coupé ne prouvent pas que l'entreprise n'existe pas.
  if (isError && qualifierErreur(error).nature !== 'introuvable') {
    return (
      <PageShell title="Fiche entreprise">
        <QueryErrorState error={error} contexte="la fiche de cette entreprise" onRetry={() => void refetch()} />
      </PageShell>
    );
  }
  if (isError || !c) {
    return (
      <PageShell title="Entreprise introuvable">
        <EmptyState
          title="Cette entreprise n’existe plus"
          description="Cette entreprise n'existe pas ou a été supprimée."
        />
      </PageShell>
    );
  }

  const name = c.denomination ?? c.siren;
  const dept = c.department ?? c.postcode?.slice(0, 2) ?? '—';
  const addressLine = [c.address, c.postcode, c.city].filter(Boolean).join(', ') || '—';
  const fermeture = libelleFermeture(c.insee_ferme_le);

  return (
    <div>
      <Breadcrumbs
        items={[
          { label: 'Entreprises', to: '/companies', search: rechercheDeLaListe('/companies') },
          { label: name },
        ]}
        className="mb-3"
      />

      {/* 04/10/2026 — une entreprise fermée est masquée des listes, mais sa
          fiche reste ouverte par son lien direct : on le dit d'emblée. */}
      {fermeture ? (
        <div
          role="status"
          className="mb-4 rounded-xl bg-amber-50 px-4 py-3 text-sm font-medium text-amber-900 ring-1 ring-amber-200"
        >
          {fermeture}
          <span className="ml-1 font-normal text-amber-800">
            — elle n’apparaît plus dans les listes, sauf si vous affichez les entreprises fermées.
          </span>
        </div>
      ) : null}

      <header className="mb-6 flex flex-wrap items-start justify-between gap-4">
        <div className="flex min-w-0 items-start gap-4">
          <Avatar name={name} size="lg" />
          <div className="min-w-0">
            <h1 className="text-2xl font-semibold tracking-tight md:text-3xl bg-gradient-to-br from-slate-900 to-slate-600 bg-clip-text text-transparent dark:from-white dark:to-slate-300">
              {name}
            </h1>
            <div className="mt-2 flex flex-wrap items-center gap-2 text-xs text-slate-500 dark:text-slate-400">
              <span className="font-mono tabular-nums">SIREN {c.siren}</span>
              <Dot />
              <span>Dept {dept}</span>
              <Dot />
              <SizeCategoryBadge size={c.size_category} />
              <Dot />
              <QualityBadge score={c.quality_score} />
              {c.priority ? (
                <>
                  <Dot />
                  <span className="rounded-full bg-slate-100 px-2 py-0.5 text-xs font-medium text-slate-700 dark:bg-slate-800 dark:text-slate-300">
                    Priorité {c.priority}
                  </span>
                </>
              ) : null}
            </div>
          </div>
        </div>

        <div className="flex items-center gap-2">
          <Button
            droit="modifier"
            variant="secondary"
            size="md"
            loading={enrichMut.isPending}
            onClick={() => enrichMut.mutate()}
          >
            {enrichMut.isPending ? 'Enrichissement…' : 'Enrichir maintenant'}
          </Button>
          <Button variant="secondary" size="md">Exporter</Button>
          <DropdownMenu
            align="right"
            trigger={
              <IconButton label="Plus d'actions" variant="outline" size="md">
                <svg viewBox="0 0 20 20" className="h-4 w-4" fill="currentColor" aria-hidden>
                  <circle cx="4" cy="10" r="1.5" />
                  <circle cx="10" cy="10" r="1.5" />
                  <circle cx="16" cy="10" r="1.5" />
                </svg>
              </IconButton>
            }
            items={[
              { id: 'vcf', label: 'Exporter en vCard (VCF)' },
              { id: 'dup', label: 'Marquer doublon' },
              { id: 'sep', label: '', divider: true },
              { id: 'obsolete', label: 'Marquer obsolète', destructive: true },
            ]}
          />
        </div>
      </header>

      <div className="grid grid-cols-1 gap-6 lg:grid-cols-3">
        {/* LEFT COLUMN (2/3) */}
        <div className="space-y-6 lg:col-span-2">
          <Card padding="md">
            <CardHeader>
              <div>
                <CardEyebrow>Identité légale</CardEyebrow>
                <CardTitle>Informations entreprise</CardTitle>
              </div>
            </CardHeader>
            <dl className="grid grid-cols-2 gap-x-6 gap-y-4 text-sm">
              <Item label="SIREN"><span className="font-mono tabular-nums">{c.siren}</span></Item>
              {/* 03/10/2026 — forme juridique, activité et effectif EN CLAIR ; le
                  code INSEE reste visible en petit (et en infobulle) pour qui
                  veut le recouper. Un code inconnu s'affiche seul. */}
              <Item label="Forme juridique">
                <LibelleEtCode
                  libelle={libelleCategorieJuridique(c.legal_form)}
                  code={c.legal_form}
                  infobulle="Catégorie juridique INSEE"
                />
              </Item>
              <Item label="Activité">
                <LibelleEtCode
                  libelle={libelleActivite(c.naf_label, c.naf)}
                  code={c.naf}
                  infobulle="Code d’activité (NAF)"
                />
              </Item>
              <Item label="Effectif">
                <LibelleEtCode
                  libelle={libelleEffectif(c.effectif_range)}
                  code={c.effectif_range}
                  infobulle="Tranche d’effectif INSEE"
                  codeVisible={false}
                />
              </Item>
              {/* Lot O14 — convention collective et OPCO, en lecture seule. La
                  mention dit d'où vient la donnée (table SIRET → OPCO de France
                  compétences, et le mois de la DSN). */}
              <Item label="Convention collective (IDCC)">
                {c.opco?.idcc ? <span className="font-mono tabular-nums">{c.opco.idcc}</span> : '—'}
              </Item>
              <Item label="OPCO">
                {c.opco?.opco_libelle ? (
                  <span>
                    {c.opco.opco_libelle}
                    {c.opco.opco_gestion_libelle && c.opco.opco_gestion !== c.opco.opco ? (
                      <span className="ml-1.5 text-xs text-slate-500 dark:text-slate-400">
                        (gestion : {c.opco.opco_gestion_libelle})
                      </span>
                    ) : null}
                  </span>
                ) : '—'}
              </Item>
              {c.opco ? (
                <Item label="Source IDCC / OPCO" wide>
                  <span className="text-xs text-slate-500 dark:text-slate-400">{c.opco.mention}</span>
                </Item>
              ) : null}
              <Item label="Adresse" wide>{addressLine}</Item>
              <Item label="Site web">
                {c.website ? (
                  <a className="text-brand-600 hover:underline dark:text-sky-400" href={c.website} target="_blank" rel="noopener noreferrer">
                    {c.website}
                  </a>
                ) : '—'}
              </Item>
              <Item label="Téléphone">{c.phone ? <span className="tabular-nums">{c.phone}</span> : '—'}</Item>
              <Item label="LinkedIn">
                {c.linkedin_url ? (
                  <a className="text-brand-600 hover:underline dark:text-sky-400" href={c.linkedin_url} target="_blank" rel="noopener noreferrer">
                    Voir le profil →
                  </a>
                ) : '—'}
              </Item>
              <Item label="Date création">
                {c.created_at ? new Date(c.created_at).toLocaleDateString('fr-FR') : '—'}
              </Item>
              <Item label="Enrichi le">
                {c.enriched_at ? new Date(c.enriched_at).toLocaleString('fr-FR') : 'Jamais'}
              </Item>
            </dl>
          </Card>

          <EnrichmentTimeline steps={timeline} />

          {/* V4-13 — propriétaire seul : la carte ne rend rien pour un autre rôle. */}
          <ApporteursEchangesCard companyId={c.id} />

          {/* DM1-ENT — ces cartes ne s'affichent que si le serveur fournit le
              champ : le vrai `GET /companies/{id}` ne les sert pas encore, et une
              carte vide affirmerait à tort « aucun lien », « rien à afficher ». */}
          {c.liens !== undefined ? <LiensEntreprisesCard liens={c.liens} /> : null}
          {c.historique !== undefined ? <HistoriqueCard lignes={c.historique} /> : null}

          {/* Raw data accordion */}
          <Card padding="md">
            <button
              type="button"
              onClick={() => setShowRaw((v) => !v)}
              className="flex w-full items-center justify-between gap-2 text-left"
              aria-expanded={showRaw}
            >
              <div>
                <CardEyebrow>Technique</CardEyebrow>
                <CardTitle>Données brutes</CardTitle>
              </div>
              <svg
                viewBox="0 0 20 20"
                className={cn('h-4 w-4 text-slate-500 transition-transform', showRaw && 'rotate-180')}
                fill="none"
                stroke="currentColor"
                strokeWidth="2"
                aria-hidden
              >
                <path d="M6 8l4 4 4-4" strokeLinecap="round" strokeLinejoin="round" />
              </svg>
            </button>
            {showRaw ? (
              c.signals && Object.keys(c.signals).length > 0 ? (
                <pre role="group" aria-label="Données brutes" tabIndex={0} className="mt-3 max-h-80 overflow-auto rounded-lg bg-slate-50 p-3 text-xs leading-relaxed text-slate-700 ring-1 ring-slate-200 dark:bg-slate-950 dark:text-slate-300 dark:ring-slate-800">
                  {JSON.stringify(c.signals, null, 2)}
                </pre>
              ) : (
                <p className="mt-3 text-sm text-slate-500 dark:text-slate-400">Aucun signal capté.</p>
              )
            ) : null}
          </Card>
        </div>

        {/* RIGHT COLUMN (1/3) */}
        <aside className="space-y-6">
          <RecuDeLaConsoleCard console={c.metadata?.console} contacts={c.contacts} archiveIci={!!c.archive_reason} />
          <RelationCard
            key={`${c.relation_type ?? 'prospect'}-${c.lifecycle_stage ?? 'nouveau'}-${c.relation_saisie_manuelle_at ?? ''}`}
            companyId={c.id}
            relationType={c.relation_type ?? 'prospect'}
            lifecycleStage={c.lifecycle_stage ?? 'nouveau'}
            saisieManuelleLe={c.relation_saisie_manuelle_at}
            joignabilite={c.joignabilite}
          />
          {c.responsable !== undefined || c.affaire !== undefined ? (
            <SuiviCommercialCard responsable={c.responsable} affaire={c.affaire} />
          ) : null}
          {envoiActif && c.envois !== undefined ? <EnvoisRecusCard companyId={c.id} envois={c.envois} /> : null}
          <ContactsCard contacts={c.contacts ?? []} />
          <EvenementsCard companyId={c.id} />
          <TachesCrmCard companyId={c.id} />
          <EtiquettesCard companyId={c.id} etiquettes={c.tags ?? []} />
          {/* 2026-09-30 — les listes manuelles de la fiche, et « ajouter à une liste ». */}
          <ListesDeLaFiche companyId={c.id} contacts={c.contacts ?? []} />
          <QualityScoreCard
            score={c.quality_score}
            breakdown={c.quality_breakdown ?? undefined}
          />
          <Card padding="md">
            <CardHeader>
              <div>
                <CardEyebrow>Actions rapides</CardEyebrow>
                <CardTitle>Workflow</CardTitle>
              </div>
            </CardHeader>
            <div className="flex flex-col gap-2">
              <Button
                droit="modifier"
                variant="secondary"
                size="md"
                full
                loading={enrichMut.isPending}
                onClick={() => enrichMut.mutate()}
              >
                Enrichir maintenant
              </Button>
              <Button variant="secondary" size="md" full>
                Exporter (vCard / VCF)
              </Button>
              <Button variant="ghost" size="md" full>
                Marquer obsolète
              </Button>
            </div>
          </Card>
        </aside>
      </div>
    </div>
  );
}

function Item({ label, children, wide }: { label: string; children: React.ReactNode; wide?: boolean }) {
  return (
    <div className={`min-w-0 break-words ${wide ? 'col-span-2' : ''}`}>
      <dt className="text-xs font-semibold uppercase tracking-wider text-slate-500 dark:text-slate-400">
        {label}
      </dt>
      <dd className="mt-1 text-slate-900 dark:text-white">{children}</dd>
    </div>
  );
}

function Dot() {
  return <span aria-hidden className="text-slate-500 dark:text-slate-600">·</span>;
}

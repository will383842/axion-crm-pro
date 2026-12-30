import { useId, useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { Mail, Phone, Linkedin, UserCircle2 } from 'lucide-react';
import {
  Avatar,
  Card,
  Champ,
  CompaniesTableSkeleton,
  EmptyState,
  LinkedinMasque,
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
import { libelleFonction } from '@/features/contacts/ajout-rapide/types';
import { refuserDegrade, relireSiBesoin, totalARelire, type MetaDatee } from '@/lib/lecture';
import { Pagination } from '@/features/companies/components/Pagination';
import { FERMEES_INCLURE } from '@/features/companies/fermees';
import { usePaysOptions } from '@/features/companies/pays';
import { useAntiRebond } from '@/hooks/useAntiRebond';
import { useAttente } from '@/hooks/useAttente';
import { TELEPHONE_COMPACT, useMedia } from '@/hooks/useMedia';
import { useEtatListe, usePageBornee } from '@/hooks/useEtatListe';
import { JOIGNABILITE_OPTIONS, PROSPECTION_STATUS_OPTIONS } from '@/lib/prospection-referentiels';
import { JOIGNABILITES } from '@/lib/referentiels.generated';
import { BadgeOpposee } from '@/features/crm-console/BadgeOpposee';
import type { OppositionStatut } from '@/features/crm-console/types';
import { AjouterAUneListe } from '@/features/listes/AjouterAUneListe';
import { CelluleDernierMessage, PANNE_DERNIER_MESSAGE, type DernierMessage } from '@/features/sollicitations/DernierMessage';
import { useProduits } from '@/features/socle/produits/useProduits';
import { FILTRES_ENVOI_VIDES, FiltresEnvoi, TITRE_FILTRE_REFUSE } from '@/features/sollicitations/FiltresEnvoi';

interface Contact {
  id: number;
  first_name?: string | null;
  last_name: string;
  role?: string | null;
  email?: string | null;
  email_status?: string | null;
  // Chantier D — état calculé (`crm:joignabilite:calculer`), null tant qu'il ne l'est pas.
  joignabilite?: string | null;
  email_score?: number | null;
  phone?: string | null;
  linkedin_url?: string | null;
  /** Le profil existe, mais ce compte ne voit pas les coordonnées (le lien vaut alors `null`). */
  linkedin_masque?: boolean;
  discovery_source?: string | null;
  company_id?: number | null;
  company?: { id: number; denomination?: string | null } | null;
  dernier_message?: DernierMessage | null;
  opposition?: OppositionStatut;
  // V4-15 — seul « ouvert » donne un lien d'appel : absent ou inconnu, on ne sait pas si la personne refuse.
  etat_telephone?: 'ouvert' | 'oppose' | 'inconnu';
}

interface ContactsResponse {
  data: Contact[];
  /** `total: null` = pas encore compté : la page est là, le nombre arrive après. */
  meta: MetaDatee & {
    degraded?: boolean;
    /** `null` tant que le total est inconnu ; `suite` dit alors s'il y a une page de plus. */
    last_page?: number | null;
    suite?: boolean;
    sollicitations_illisibles?: boolean;
  };
  /** Filtre refusé : `message` dit pourquoi rien n'est rendu. Ce n'est pas « aucun contact ». */
  indice?: 'filtre_refuse';
  message?: string;
  /** Posé par l'écran sur une page gardée d'un AUTRE filtre : ni son total ni son nombre de pages ne valent ici. */
  autre_filtre?: boolean;
}

const EMAIL_STATUS_OPTIONS: Array<{ value: string; label: string }> = [
  { value: '', label: 'Tous statuts e-mail' },
  { value: 'valid', label: 'Valide' },
  { value: 'catchall', label: 'Non vérifiable' },
  { value: 'unknown', label: 'Inconnu' },
  { value: 'invalid', label: 'Invalide' },
  { value: 'role', label: 'Rôle générique' },
  { value: 'disposable', label: 'Jetable' },
];

const EMAIL_TONE: Record<string, StatusTone> = {
  valid: 'success',
  catchall: 'warning',
  unknown: 'neutral',
  invalid: 'danger',
  role: 'info',
  disposable: 'danger',
};

const GRID = 'minmax(220px,1.4fr) minmax(140px,1fr) minmax(220px,1.6fr) 110px minmax(140px,1fr) minmax(140px,1fr)';
const GRID_ENVOI = `${GRID} minmax(170px,1.2fr)`;

function fullName(c: Contact) {
  return [c.first_name, c.last_name].filter(Boolean).join(' ') || c.last_name;
}

function translateEmailStatus(status: string): string {
  const map: Record<string, string> = {
    valid: 'Valide',
    catchall: 'Non vérifiable',
    unknown: 'Inconnu',
    invalid: 'Invalide',
    role: 'Rôle générique',
    disposable: 'Jetable',
  };
  return map[status.toLowerCase()] ?? status;
}

const JOIGNABILITE_TONE: Record<string, StatusTone> = {
  email_valide: 'success',
  email_partage: 'warning',
  email_non_verifie: 'neutral',
  email_personnel: 'warning',
  email_invalide: 'danger',
  email_interdit: 'danger',
  sans_email_avec_telephone: 'info',
  sans_contact: 'neutral',
};

function libelleJoignabilite(code: string): string {
  return JOIGNABILITES.find((j) => j.code === code)?.libelle ?? code;
}

const FILTRES_PERMIS = {
  statut_email: EMAIL_STATUS_OPTIONS.map((o) => o.value),
  prospection: PROSPECTION_STATUS_OPTIONS.map((o) => o.value),
  joignabilite: JOIGNABILITE_OPTIONS.map((o) => o.value),
  fermees: ['', FERMEES_INCLURE],
};

const SELECT_CLS =
  'h-9 max-w-[calc(100vw-3rem)] rounded-lg bg-white px-3 text-sm max-md:text-base text-slate-900 ring-1 ring-slate-200 transition focus:outline-none focus:ring-2 focus:ring-slate-300 dark:bg-slate-900 dark:text-white dark:ring-slate-700';

export function ContactsListPage() {
  const envoiActif = useProduits().envoi === 'actif';
  const grille = envoiActif ? GRID_ENVOI : GRID;
  // La page et les filtres vivent dans l'adresse, comme sur Entreprises. Le nom cherché, lui, n'y va jamais (`prives`).
  const { etat, page, filtrer, allerPage } = useEtatListe(
    { statut_email: '', pays: '', prospection: '', joignabilite: '', recherche: '', fermees: '', ...FILTRES_ENVOI_VIDES },
    { permis: FILTRES_PERMIS, prives: ['recherche'] },
  );
  const { statut_email: emailStatus, pays: country, prospection, joignabilite, recherche: search, fermees, jamais_contactee: jamais, contactee_depuis: depuis, campagne } = etat;
  const envoiFiltre = Boolean(jamais || depuis || campagne);
  const optionsPaysListe = usePaysOptions(country);
  const idf = useId();
  // G42-010 — anti-rebond de 300 ms AVANT la requete.
  //
  // Mesure du 2026-08-20 sur `/companies`, meme cablage (voir
  // `tests/perf/recherche-anti-rebond.test.tsx`) : taper « boulangerie »
  // (11 caracteres) lancait 11 requetes serveur. Apres : 1.
  //
  // ⚠️ Le champ garde `search` (valeur IMMEDIATE) pour son `value` : la
  // lettre s'affiche sans attendre. Seule la requete patiente.
  const rechercheDifferee = useAntiRebond(search);
  // 2026-09-30 — les personnes cochées vont dans une liste manuelle
  // (« seulement certains contacts »). Identifiants VISIBLES seulement.
  const [cochees, setCochees] = useState<Set<number>>(new Set());

  const filtres = JSON.stringify([emailStatus, country, prospection, joignabilite, rechercheDifferee, fermees, jamais, depuis, campagne]);
  const { data, isLoading, isPlaceholderData, error, refetch } = useQuery<ContactsResponse>({
    queryKey: ['contacts', filtres, page],
    queryFn: async () => {
      const params = new URLSearchParams({ page: String(page), per_page: '50' });
      if (emailStatus) params.set('filter[email_status]', emailStatus);
      if (country) params.set('filter[country_code]', country);
      if (prospection) params.set('filter[prospection_status]', prospection);
      if (joignabilite) params.set('filter[joignabilite]', joignabilite);
      if (rechercheDifferee) params.set('filter[nom]', rechercheDifferee);
      if (fermees) params.set('fermees', fermees);
      if (jamais) params.set('filter[jamais_contactee]', jamais);
      if (depuis) params.set('filter[contactee_depuis]', depuis);
      if (campagne) params.set('filter[campagne]', campagne);
      const reponse = (await api.get<ContactsResponse>(`/contacts?${params}`)).data;
      // `degraded` : le serveur n'a pas pu lire. Sa liste vide est une panne, pas « aucun contact ».
      refuserDegrade(reponse.meta);
      return reponse;
    },
    // Garde les lignes précédentes pendant le chargement du filtre suivant :
    // sans quoi chaque frappe vide l'écran. `isPlaceholderData` distingue alors
    // « on charge » de « c'est vraiment vide » — le défaut corrigé sur le hub
    // le même jour (#66), qui affichait « aucun contact » sur 4,29 M de fiches.
    placeholderData: (previous, avant) => previous && { ...previous, autre_filtre: avant?.queryKey[1] !== filtres },
    refetchInterval: (q) => relireSiBesoin(q, totalARelire(q.state.data?.meta)),
  });

  const meta = data?.autre_filtre === true ? undefined : data?.meta;
  const total = meta?.total;
  // Total inconnu : « … » tant que l'écran le redemande, « — » quand il a renoncé ou que la lecture a échoué.
  const totalAttendu = useAttente(['contacts', filtres, page]) && !(error !== null && data === undefined);
  const lastPage = meta?.last_page ?? (meta?.suite === true ? page + 1 : page);
  usePageBornee(page, isPlaceholderData ? undefined : (meta?.last_page ?? undefined), allerPage);
  const rows = data?.data ?? [];
  const telephone = useMedia(TELEPHONE_COMPACT, false);
  const hasFilter = Boolean(emailStatus || country || prospection || joignabilite || search || envoiFiltre);

  const etiquette = (nom: string) => (telephone ? <span className="text-xs text-slate-500">{nom} : </span> : null);
  /** Les six cellules d'un contact : les colonnes du tableau, ou les blocs d'une carte au téléphone. */
  const cellules = (c: Contact) => {
    const name = fullName(c);
    const scoreTone =
      c.email_score === null || c.email_score === undefined
        ? null
        : c.email_score >= 70
          ? 'success'
          : c.email_score >= 40
            ? 'warning'
            : 'danger';
    return (
      <>
        <div className="flex min-w-0 items-center gap-3">
          <input
            type="checkbox"
            aria-label={`Cocher ${name}`}
            checked={cochees.has(c.id)}
            onChange={() =>
              setCochees((actuelles) => {
                const suivantes = new Set(actuelles);
                if (suivantes.has(c.id)) suivantes.delete(c.id);
                else suivantes.add(c.id);
                return suivantes;
              })
            }
          />
          <Avatar name={name} size="sm" />
          <div className="min-w-0">
            <div className="truncate font-medium text-slate-900 dark:text-white">
              {name}
            </div>
            {c.opposition?.opposee === true ? (
              <div className="mt-1">
                <BadgeOpposee opposition={c.opposition} />
              </div>
            ) : null}
            {c.company?.denomination ? (
              <div className="truncate text-xs text-slate-500 dark:text-slate-400">
                {c.company.denomination}
              </div>
            ) : null}
            {c.joignabilite ? (
              <div className="mt-1">
                <StatusPill tone={JOIGNABILITE_TONE[c.joignabilite] ?? 'neutral'}>
                  {libelleJoignabilite(c.joignabilite)}
                </StatusPill>
              </div>
            ) : null}
          </div>
        </div>
        <div className="truncate text-slate-600 dark:text-slate-300">{etiquette('Rôle')}{c.role ? libelleFonction(c.role) : '—'}</div>
        <div className="min-w-0">
          {c.email ? (
            <div className="flex flex-col gap-1 max-sm:items-start">
              <a
                href={
                  c.opposition?.opposee === true || c.joignabilite === 'email_interdit'
                    ? undefined
                    : `mailto:${c.email}`
                }
                className={`inline-flex items-center gap-1.5 truncate text-slate-900 dark:text-slate-200 ${c.opposition?.opposee === true || c.joignabilite === 'email_interdit' ? '' : 'hover:underline'}`}
              >
                <Mail className="h-3.5 w-3.5 shrink-0 text-slate-500" />
                <span className="truncate">{c.email}</span>
              </a>
              {c.email_status ? (
                <StatusPill tone={EMAIL_TONE[c.email_status] ?? 'neutral'}>
                  {translateEmailStatus(c.email_status)}
                </StatusPill>
              ) : null}
            </div>
          ) : (
            <span className="text-slate-500">—</span>
          )}
        </div>
        <div>
          {etiquette('Score de l’e-mail')}
          {scoreTone && c.email_score !== null && c.email_score !== undefined ? (
            <StatusPill tone={scoreTone as StatusTone}>{c.email_score}</StatusPill>
          ) : (
            <span className="text-slate-500">—</span>
          )}
        </div>
        <div className="truncate text-slate-600 dark:text-slate-300">
          {etiquette('Téléphone')}
          {c.phone && c.etat_telephone !== 'ouvert' ? (
            <>
              <div className="truncate">{c.phone}</div>
              <div className="whitespace-normal text-xs text-rose-800 dark:text-rose-200">
                {c.etat_telephone === 'oppose' ? 'Ne pas appeler : refus enregistré' : 'Ne pas appeler : oppositions illisibles'}
              </div>
            </>
          ) : c.phone ? (
            <a
              href={`tel:${c.phone}`}
              className="inline-flex items-center gap-1.5 hover:underline"
            >
              <Phone className="h-3.5 w-3.5 shrink-0 text-slate-500" />
              {c.phone}
            </a>
          ) : (
            '—'
          )}
        </div>
        <div className="flex items-center gap-2 text-xs text-slate-500">
          {c.linkedin_url ? (
            <a
              href={c.linkedin_url}
              target="_blank"
              rel="noopener noreferrer"
              className="inline-flex items-center gap-1 rounded px-1.5 py-0.5 text-brand-600 hover:bg-brand-50"
              aria-label="Profil LinkedIn"
            >
              <Linkedin className="h-3.5 w-3.5" />
            </a>
          ) : c.linkedin_masque === true ? <LinkedinMasque /> : null}
          {etiquette('Source')}
          <span className="truncate">{c.discovery_source ?? '—'}</span>
        </div>
        {envoiActif ? (
          <div className="min-w-0">
            {etiquette('Dernier message')}
            <CelluleDernierMessage message={c.dernier_message} illisible={data?.meta.sollicitations_illisibles === true} />
          </div>
        ) : null}
      </>
    );
  };

  return (
    <div>
      <PageHeader
        title="Contacts"
        subtitle={
          <>
            <span className="font-semibold tabular-nums text-slate-700 dark:text-slate-200">
              {typeof total === 'number' ? total.toLocaleString('fr-FR') : totalAttendu ? '…' : '—'}
            </span>{' '}
            décideurs identifiés
          </>
        }
      />

      <Toolbar
        left={
          <>
            <Champ label="Recherche" htmlFor={null}>
              <SearchInput
                label="Rechercher un contact par prénom ou nom"
                value={search}
                onChange={(recherche) => filtrer({ recherche })}
                placeholder="Prénom, nom…"
                className="w-72"
              />
            </Champ>
            <Champ label="Statut de l’e-mail" htmlFor={`${idf}-email`}>
              <select
                value={emailStatus}
                onChange={(e) => filtrer({ statut_email: e.target.value })}
                id={`${idf}-email`}
                className="h-9 rounded-lg bg-white px-3 text-sm max-md:text-base text-slate-900 ring-1 ring-slate-200 transition focus:outline-none focus:ring-2 focus:ring-slate-300 dark:bg-slate-900 dark:text-white dark:ring-slate-700"
              >
                {EMAIL_STATUS_OPTIONS.map((o) => (
                  <option key={o.value} value={o.value}>
                    {o.label}
                  </option>
                ))}
              </select>
            </Champ>

            {/* Pays et statut de prospection vivent sur l'ENTREPRISE rattachée.
                Sans eux, les 605 contacts roumains restaient noyés dans 1,3 M
                de fiches françaises : visibles, mais introuvables. */}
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

            <Champ label="Joignabilité" htmlFor={`${idf}-joignabilite`}>
              <select
                value={joignabilite}
                onChange={(e) => filtrer({ joignabilite: e.target.value })}
                id={`${idf}-joignabilite`}
                className={SELECT_CLS}
              >
                {JOIGNABILITE_OPTIONS.map((o) => (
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
      />

      {/* P0-3 — une panne n'est jamais « Aucun contact ». */}
      {error !== null && data === undefined ? (
        <QueryErrorState error={error} contexte="la liste des contacts" onRetry={() => void refetch()} />
      ) : isLoading || isPlaceholderData ? (
        <CompaniesTableSkeleton rows={6} />
      ) : data?.indice === 'filtre_refuse' ? (
        <EmptyState icon={<UserCircle2 className="h-10 w-10" />} title={TITRE_FILTRE_REFUSE} description={data.message ?? 'Modifiez vos filtres, puis réessayez.'} />
      ) : rows.length === 0 ? (
        <EmptyState
          icon={<UserCircle2 className="h-10 w-10" />}
          title={page > 1 ? 'Cette page est vide' : 'Aucun contact'}
          description={
            page > 1
              ? 'La liste s’arrête avant cette page : revenez à la page précédente.'
              : hasFilter
              ? 'Aucun résultat avec ces filtres.'
              : 'Aucun contact pour l’instant.'
          }
        />
      ) : (
        <Card padding="none" className="overflow-hidden">
          {cochees.size > 0 ? (
            <div className="flex flex-wrap items-center gap-2 border-b border-slate-200 bg-brand-50/60 px-4 py-2 text-sm dark:border-slate-800 dark:bg-slate-800/60">
              <span className="font-medium text-slate-700 dark:text-slate-200">{cochees.size} personne(s) cochée(s)</span>
              <AjouterAUneListe contactIds={[...cochees]} onAjoute={() => setCochees(new Set())} />
            </div>
          ) : null}
          {envoiActif && data?.meta.sollicitations_illisibles === true ? (
            <p role="alert" className="border-b border-amber-200 bg-amber-50 px-4 py-2 text-sm text-amber-900">{PANNE_DERNIER_MESSAGE}</p>
          ) : null}
          {telephone ? (
            <ul aria-label="Contacts" className="divide-y divide-slate-100 dark:divide-slate-800">
              {rows.map((c) => (
                <li key={c.id} className="space-y-2 px-4 py-3 text-sm">{cellules(c)}</li>
              ))}
            </ul>
          ) : (
          <>
          {/* D30-002 — conteneur a defilement horizontal. Sans lui, les 1062 px
              de largeur minimale de ce tableau etaient coupes net par le
              `overflow-hidden` de la Card, sans aucun moyen de les atteindre. */}
          <TableScroll aria-label="Contacts" template={grille}>
          <div
            role="row"
            className={cn(
              'sticky top-0 z-10 grid items-center gap-3 border-b border-slate-200 bg-slate-50/80 px-4 py-3 text-xs font-semibold uppercase tracking-wider text-slate-600 backdrop-blur',
              'dark:border-slate-800 dark:bg-slate-900/80 dark:text-slate-400',
            )}
            style={{ gridTemplateColumns: grille }}
          >
            <div>Contact</div>
            <div>Rôle</div>
            <div>Email</div>
            <div>Score</div>
            <div>Téléphone</div>
            <div>Source</div>
            {envoiActif ? <div>Dernier message</div> : null}
          </div>
          <div role="rowgroup" className="divide-y divide-slate-100 dark:divide-slate-800">
            {rows.map((c) => (
                <div
                  key={c.id}
                  role="row"
                  className="grid items-center gap-3 px-4 py-3 text-sm transition hover:bg-slate-50/70 dark:hover:bg-slate-800/30"
                  style={{ gridTemplateColumns: grille }}
                >
                  {cellules(c)}
                </div>
            ))}
          </div>
          </TableScroll>
          </>
          )}
        </Card>
      )}

      <Pagination page={page} lastPage={lastPage} total={total ?? undefined} inconnu={typeof meta?.last_page !== 'number'} onChange={allerPage} />
    </div>
  );
}

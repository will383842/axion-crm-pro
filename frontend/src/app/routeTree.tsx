import { createRootRoute, createRoute, Outlet, redirect, useRouterState } from '@tanstack/react-router';
import { RootLayout } from './RootLayout';
import { RouteErrorBoundary } from './RouteErrorBoundary';
import { useTitreOnglet } from '@/components/layout/useTitreOnglet';
import { adresseANettoyer } from '@/lib/arrivee-console';
import { pageLue } from '@/hooks/useEtatListe';
import { EntreeConnexion, EntreeLienMagique, EntreeMotDePasse } from '@/features/auth/EntreeConnexion';
import { TwoFactorPage } from '@/features/auth/TwoFactorPage';
import { MagicLinkVerifyPage } from '@/features/auth/MagicLinkVerifyPage';
import { DashboardPage } from '@/features/dashboard/DashboardPage';
import { CompaniesListPage } from '@/features/companies/CompaniesListPage';
import { CompanyDetailPage } from '@/features/companies/CompanyDetailPage';
import { validerRechercheEntreprises, type RechercheEntreprises } from '@/features/companies/filtresUrl';
import { EvenementsPage } from '@/features/evenements/EvenementsPage';
import { EvenementDetailPage } from '@/features/evenements/EvenementDetailPage';
import { FederationsPage } from '@/features/federations/FederationsPage';
import { FederationDetailPage } from '@/features/federations/FederationDetailPage';
import { ATraiterPage, ongletDeLAdresse, type OngletATraiter } from '@/features/a-traiter/ATraiterPage';
import { ContactsAValiderPage } from '@/features/contacts-a-valider/ListePage';
import { TransmissionPage } from '@/features/contacts-a-valider/DetailPage';
import { JournalAValiderPage } from '@/features/contacts-a-valider/JournalPage';
import { ProspectsApporteursPage } from '@/features/prospects-apporteurs/ProspectsApporteursPage';
import { ProspectFichePage } from '@/features/prospects-apporteurs/ProspectFichePage';
import { PropositionsProspectsPage } from '@/features/prospects-apporteurs/PropositionsProspectsPage';
import { ListesManuellesPage } from '@/features/listes/ListesManuellesPage';
import { ListeManuelleDetailPage } from '@/features/listes/ListeManuelleDetailPage';
// D22-005 — la route `/contacts` ne monte plus l'écran directement : elle passe
// par `ContactsRoute`, qui redirige vers `/console/contacts` quand le drapeau
// `console_v2` est ouvert. Sans cela, l'écran restait joignable par signet alors
// que la barre latérale ne le montrait plus.
import { ContactsRoute } from '@/features/contacts/ContactsRoute';
import { RelationsLinkedinPage } from '@/features/relations-linkedin/RelationsLinkedinPage';
import { MediaDetailPage } from '@/features/media/MediaDetailPage';
import { PodcastsPage } from '@/features/media/podcasts/PodcastsPage';
import { versPodcasts } from '@/features/media/podcasts/anciennes-adresses';
import { JournalistsListPage } from '@/features/media/JournalistsListPage';
import { JournalistDetailPage } from '@/features/media/JournalistDetailPage';
import { EnvoisPressePage } from '@/features/media/EnvoisPressePage';
import { MediasHubPage, ongletMediasDeLAdresse, type OngletMedias } from '@/features/media/MediasHubPage';
import { CoveragePage } from '@/features/coverage/CoveragePage';
import { ScraperRunsPage } from '@/features/scraping/ScraperRunsPage';
import { LlmRouterPage } from '@/features/llm/LlmRouterPage';
import { ProxyProvidersPage } from '@/features/llm/ProxyProvidersPage';
import { RotationsPage } from '@/features/llm/RotationsPage';
import { RgpdRequestsPage } from '@/features/rgpd/RgpdRequestsPage';
import { OriginesPage } from '@/features/origines/OriginesPage';
import { FileLinkedinPage } from '@/features/prospection-linkedin/FileLinkedinPage';
import { AiActRegisterPage } from '@/features/rgpd/AiActRegisterPage';
import { AuditLogsPage } from '@/features/rgpd/AuditLogsPage';
import { SansContactPage } from '@/features/rgpd/SansContactPage';
import { UsersPage } from '@/features/users/UsersPage';
import { DroitsPage } from '@/features/users/DroitsPage';
import { SettingsPage } from '@/features/settings/SettingsPage';
import { SecteursPage } from '@/features/reglages/SecteursPage';
import { NotFoundPage } from '@/features/misc/NotFoundPage';
import { PasEncoreLivrePage } from '@/features/misc/PasEncoreLivrePage';
// Sprint 19.7 — Collectes (ex-« campaigns » ; DM0-COL)
import { CollectesListePage } from '@/features/collectes/CollectesListePage';
import { CollecteNouvellePage } from '@/features/collectes/CollecteNouvellePage';
import { CollecteDetailPage } from '@/features/collectes/CollecteDetailPage';
import { CollecteVueEnsemblePage } from '@/features/collecte/CollecteVueEnsemblePage';
import { CollecteSystemePage } from '@/features/collecte/CollecteSystemePage';
import { SitesListePage } from '@/features/collecte/sites/SitesListePage';
import { SiteDetailPage } from '@/features/collecte/sites/SiteDetailPage';
// Sprint Pipeline 360° — Tags Manager + Audiences
import { TagsManagerPage } from '@/features/tags/TagsManagerPage';
import { AudiencesListPage } from '@/features/audiences/AudiencesListPage';
import { AudienceBuilderPage } from '@/features/audiences/AudienceBuilderPage';
import { AudienceDetailPage } from '@/features/audiences/AudienceDetailPage';
// Sprint H4 Hardening — Dashboard observabilité
import { ObservabilityPage } from '@/features/observability/ObservabilityPage';
// Lot L6 — Console CRM v2 (derrière le drapeau runtime CRM_CONSOLE_V2_ENABLED).
// Préfixe `/console` et non `/crm` : au moment du Lot L6, `/crm` était pris par
// le stub Phase 2 `CrmStub`, et écraser une route existante pour un lot gaté
// aurait remplacé un écran qui répond par un écran qui n'affiche rien.
// ⚠️ Depuis F7 (étape 0), `CrmStub` et `AnalyticsStub` sont SUPPRIMÉS : `/crm`
// et `/analytics` sont LIBRES. Le préfixe `/console` est conservé tel quel —
// le chantier CRM cible pourra reprendre `/crm` sans collision, et c'est lui
// qui décidera si `/console/*` y est redirigé ou reste l'adresse de la v2.
import { ContactsHubPage } from '@/features/crm-console/ContactsHubPage';
import { CandidatesPage } from '@/features/crm-console/CandidatesPage';
import { JournalPage } from '@/features/crm-console/journal/JournalPage';
import { ApporteursPage } from '@/features/apporteurs/ApporteursPage';
import { ApporteurFichePage } from '@/features/apporteurs/ApporteurFichePage';
import { LienApporteurPage } from '@/features/apporteurs/LienApporteurPage';
import { PersonTimelinePage } from '@/features/crm-console/PersonTimelinePage';
import { PersonnesPage } from '@/features/crm-console/PersonnesPage';
import { PersonneDetailPage } from '@/features/crm-console/PersonneDetailPage';
// DM0-COQ — coquille à deux produits : toutes les routes des deux produits,
// chacune vers SON fichier de page (« en attente » jusqu'au lot qui la remplit).
import { exigerProduit } from '@/features/socle/exigerProduit';
import { MesTachesPage } from '@/features/crm/taches/MesTachesPage';
import { AffairesPage } from '@/features/crm/affaires/AffairesPage';
import { ComptePage } from '@/features/settings/ComptePage';
import { CampagnesPage } from '@/features/envoi/campagnes/CampagnesPage';
import { CalendrierEnvoisPage } from '@/features/envoi/campagnes/CalendrierEnvoisPage';
import { CampagneSuiviPage } from '@/features/envoi/campagnes/CampagneSuiviPage';
import { NouvelleCampagnePage } from '@/features/envoi/campagnes/NouvelleCampagnePage';
import { MessagesTypesPage } from '@/features/envoi/messages/MessagesTypesPage';
import { MessageEditeurPage } from '@/features/envoi/messages/MessageEditeurPage';
import { ResultatsPage } from '@/features/envoi/pilotage/ResultatsPage';
import { DestinatairesPage } from '@/features/envoi/conformite/DestinatairesPage';
import { ReponsesPage } from '@/features/envoi/reponses/ReponsesPage';
import { ReponsesARattacherPage } from '@/features/envoi/reponses/ReponsesARattacherPage';
import { ValidationsPage } from '@/features/envoi/reponses/ValidationsPage';
import { ReponsesTraiteesPage } from '@/features/envoi/reponses/ReponsesTraiteesPage';
import { AdressesEnvoiPage } from '@/features/envoi/infrastructure/AdressesEnvoiPage';
import { BoitesPage } from '@/features/envoi/infrastructure/BoitesPage';
import { BoitePage } from '@/features/envoi/infrastructure/BoitePage';
import { DomainesPage } from '@/features/envoi/infrastructure/DomainesPage';
import { DomainePage } from '@/features/envoi/infrastructure/DomainePage';
import { ServeursPage } from '@/features/envoi/infrastructure/ServeursPage';
import { ConfigurationPage } from '@/features/envoi/infrastructure/ConfigurationPage';
import { ChauffePage } from '@/features/envoi/infrastructure/ChauffePage';
import { SantePage } from '@/features/envoi/pilotage/SantePage';
import { ReputationPage } from '@/features/envoi/pilotage/ReputationPage';
import { ReputationLotPage } from '@/features/envoi/pilotage/ReputationLotPage';
import { AdressesEcarteesPage } from '@/features/envoi/conformite/AdressesEcarteesPage';
import { ChercherEnvoiPage } from '@/features/envoi/pilotage/ChercherEnvoiPage';
import { FeuVertPage } from '@/features/envoi/pilotage/FeuVertPage';
import { MiseEnRoutePage } from '@/features/envoi/pilotage/MiseEnRoutePage';
import { DesinscriptionsPage } from '@/features/envoi/conformite/DesinscriptionsPage';
import { AlertesEnvoiPage } from '@/features/envoi/conformite/AlertesEnvoiPage';
import { SequencesPage } from '@/features/envoi/sequences/SequencesPage';
import { SequencePage } from '@/features/envoi/sequences/SequencePage';
import { InscriptionsPage } from '@/features/envoi/pilotage/InscriptionsPage';
import { ReglagesEnvoiPage } from '@/features/envoi/reglages/ReglagesEnvoiPage';
import { IdentitePage } from '@/features/envoi/reglages/IdentitePage';
import { ReglagesAlertesPage } from '@/features/envoi/reglages/ReglagesAlertesPage';
import { ReglesPrudencePage } from '@/features/envoi/reglages/ReglesPrudencePage';
import { ConnexionCrmPage } from '@/features/envoi/reglages/ConnexionCrmPage';
// Phase 2 scaffold stubs

// P6-UI-005 — SITE DE MONTAGE 1/3 de la frontiere d'erreur (cf.
// `RouteErrorBoundary.tsx` pour la mesure et la justification des trois sites).
//
// Cette frontiere-ci couvre ce que la coquille ne couvre PAS : les quatre
// ecrans d'authentification ci-dessous (`/login`, `/2fa`, `/magic-link`,
// `/password-reset`) sont enfants de `rootRoute`, pas de `layoutRoute`. Une
// reparation qui n'aurait touche que `RootLayout` les aurait laisses sur
// l'ecran anglais « Something went wrong! » de TanStack Router.
//
// Elle est posee A L'INTERIEUR du routeur, donc SOUS le filet global de la
// librairie (`@tanstack/react-router/dist/esm/Matches.js:36`) : une frontiere
// React plus profonde attrape en premier, et c'est notre message qui gagne.
export const rootRoute = createRootRoute({
  component: function Racine() {
    // Aussi pour les écrans hors coquille (connexion, mot de passe), que `RootLayout` ne couvre pas.
    useTitreOnglet(useRouterState({ select: (s) => s.location.pathname }));
    return (
      <RouteErrorBoundary level="root">
        <Outlet />
      </RouteErrorBoundary>
    );
  },
  // D22-007 / D28-013 — l'écran « Page introuvable » existait, était importé,
  // était livré dans le bundle… et ne s'est JAMAIS affiché. Il était branché sur
  // une route `path: '/*'`, or le jeton fourre-tout de TanStack Router v1 est
  // `$` et non `*` (`router-core/dist/esm/new-process-route-tree.js:53` ne teste
  // que le code 36, `'$'`) : `'/*'` n'était qu'un segment STATIQUE nommé « * ».
  // Une URL inconnue tombait donc sur l'écran par défaut de la librairie —
  // `react-router/dist/esm/not-found.js:41`, un `<p>Not Found</p>` en anglais,
  // sans un seul élément atteignable au clavier (mesure du 2026-08-22).
  //
  // `notFoundComponent` sur la racine plutôt que `path: '$'` : `Match.js:73`
  // consulte cette option pour la route racine, et cette voie ne touche PAS
  // l'appariement des routes — corriger le chemin en `'$'` aurait fait
  // correspondre une vraie route fourre-tout, avec le risque de capter des URL
  // qui tombaient jusque-là ailleurs.
  notFoundComponent: NotFoundPage,
});

const layoutRoute = createRoute({
  getParentRoute: () => rootRoute,
  id: 'layout',
  component: RootLayout,
});

const loginRoute = createRoute({
  getParentRoute: () => rootRoute,
  path: '/login',
  component: EntreeConnexion,
});
const twoFactorRoute = createRoute({ getParentRoute: () => rootRoute, path: '/2fa', component: TwoFactorPage });
const magicLinkRoute = createRoute({ getParentRoute: () => rootRoute, path: '/magic-link', component: EntreeLienMagique });
const magicLinkVerifyRoute = createRoute({ getParentRoute: () => rootRoute, path: '/magic-link/verify', component: MagicLinkVerifyPage });
const passwordResetRoute = createRoute({ getParentRoute: () => rootRoute, path: '/password-reset', component: EntreeMotDePasse });

const dashboardRoute = createRoute({ getParentRoute: () => layoutRoute, path: '/', component: DashboardPage });
// Lot 4 (audit UX 2026-10-02, P1-4) — les filtres de la liste vivent dans
// l'adresse : un lien du tableau de bord arrive filtré, un rechargement les
// garde. Chaque paramètre est vérifié (`filtresUrl.ts`) : l'URL n'est pas sûre.
const companiesRoute = createRoute({
  getParentRoute: () => layoutRoute,
  path: '/companies',
  component: CompaniesListPage,
  validateSearch: validerRechercheEntreprises,
});
const companyDetailRoute = createRoute({ getParentRoute: () => layoutRoute, path: '/companies/$companyId', component: CompanyDetailPage });
const contactsRoute = createRoute({ getParentRoute: () => layoutRoute, path: '/contacts', component: ContactsRoute });
// V1-28 : plus d'entrée « Roumanie » — le filtre Pays de la liste des entreprises la remplace.
const roumanieRoute = createRoute({
  getParentRoute: () => layoutRoute,
  path: '/international/roumanie',
  beforeLoad: () => {
    // eslint-disable-next-line @typescript-eslint/only-throw-error
    throw redirect({ to: '/companies', search: { pays: 'RO' } as unknown as RechercheEntreprises, replace: true });
  },
});
// 03/10/2026 — `?onglet=relances` : la carte « Événements à relancer » de
// l'accueil ouvre directement l'onglet « Relances à faire ».
const evenementsRoute = createRoute({
  getParentRoute: () => layoutRoute,
  path: '/evenements',
  component: EvenementsPage,
  validateSearch: (recherche: Record<string, unknown>): { onglet?: 'organisateurs' | 'relances' } =>
    recherche.onglet === 'organisateurs' || recherche.onglet === 'relances' ? { onglet: recherche.onglet } : {},
});
const evenementDetailRoute = createRoute({ getParentRoute: () => layoutRoute, path: '/evenements/$eventId', component: EvenementDetailPage });
const federationsRoute = createRoute({ getParentRoute: () => layoutRoute, path: '/federations', component: FederationsPage });
const federationDetailRoute = createRoute({ getParentRoute: () => layoutRoute, path: '/federations/$companyId', component: FederationDetailPage });
// 2026-09-30 — chantier 5 : la file des doublons à vérifier.
// V1-30 : l'écran « À traiter » à onglets ; les anciennes adresses (doublons, effacements, arbitrage, propositions)
// redirigent vers l'onglet correspondant (`redirigerVersOnglet`).
const aTraiterRoute = createRoute({
  getParentRoute: () => layoutRoute,
  path: '/a-traiter',
  component: ATraiterPage,
  // `personnes` : ancien onglet, que l'écran renvoie vers sa page.
  validateSearch: (recherche: Record<string, unknown>): { onglet?: OngletATraiter | 'personnes' } =>
    recherche.onglet === undefined ? {} : { onglet: recherche.onglet === 'personnes' ? 'personnes' : ongletDeLAdresse(recherche.onglet) },
});
// MC-07 — contacts transmis par les apporteurs (E-34) et leur journal (E-34b).
const contactsAValiderRoute = createRoute({ getParentRoute: () => layoutRoute, path: '/contacts-a-valider', component: ContactsAValiderPage });
const journalAValiderRoute = createRoute({ getParentRoute: () => layoutRoute, path: '/contacts-a-valider/journal', component: JournalAValiderPage });
const transmissionRoute = createRoute({ getParentRoute: () => layoutRoute, path: '/contacts-a-valider/$transmissionId', component: TransmissionPage });
function versOnglet(onglet: OngletATraiter) {
  return () => {
    // eslint-disable-next-line @typescript-eslint/only-throw-error
    throw redirect({ to: '/a-traiter', search: { onglet } as never, replace: true });
  };
}
const doublonsRoute = createRoute({ getParentRoute: () => layoutRoute, path: '/doublons', beforeLoad: versOnglet('doublons') });
// 2026-09-30 — listes manuelles : des fiches choisies à la main, sous un nom.
const prospectsApporteursRoute = createRoute({ getParentRoute: () => layoutRoute, path: '/prospects-apporteurs', component: ProspectsApporteursPage });
const prospectsAVerifierRoute = createRoute({
  getParentRoute: () => layoutRoute,
  path: '/prospects-apporteurs/a-verifier',
  component: PropositionsProspectsPage,
  // `vue` et `page` : l'état de la liste, relu et contrôlé par `useEtatListe`.
  validateSearch: (recherche: Record<string, unknown>): { prospect?: string; vue?: string; page?: number } => ({
    ...(typeof recherche['prospect'] === 'string' ? { prospect: recherche['prospect'] } : {}),
    ...(recherche['vue'] === 'plus_tard' ? { vue: 'plus_tard' } : {}),
    ...(pageLue(recherche['page']) > 1 ? { page: pageLue(recherche['page']) } : {}),
  }),
});
const prospectFicheRoute = createRoute({ getParentRoute: () => layoutRoute, path: '/prospects-apporteurs/$prospectId', component: ProspectFichePage });
const listesRoute = createRoute({ getParentRoute: () => layoutRoute, path: '/listes', component: ListesManuellesPage });
const listeDetailRoute = createRoute({ getParentRoute: () => layoutRoute, path: '/listes/$listeId', component: ListeManuelleDetailPage });
// Un seul écran Médias : `/medias`. L'ancienne adresse y mène en gardant ses filtres et sa page ; les fiches `/media/{id}` restent.
const mediaRoute = createRoute({
  getParentRoute: () => layoutRoute,
  path: '/media',
  beforeLoad: ({ search }) => {
    // eslint-disable-next-line @typescript-eslint/only-throw-error
    throw redirect({ to: '/medias', search: search as never, replace: true });
  },
});
// V2-58 : l'écran Médias à onglets.
const mediasHubRoute = createRoute({
  getParentRoute: () => layoutRoute,
  path: '/medias',
  component: MediasHubPage,
  // La vue Podcasts a sa page ; revenir à l'ancien écran = retirer cette seule ligne.
  beforeLoad: ({ search }) => { versPodcasts(search); },
  validateSearch: (recherche: Record<string, unknown>): { onglet?: OngletMedias } =>
    recherche.onglet === undefined ? {} : { onglet: ongletMediasDeLAdresse(recherche.onglet) },
});
const podcastsRoute = createRoute({ getParentRoute: () => layoutRoute, path: '/podcasts', component: PodcastsPage });
const mediaDetailRoute = createRoute({ getParentRoute: () => layoutRoute, path: '/media/$mediaId', component: MediaDetailPage });
const journalistsRoute = createRoute({ getParentRoute: () => layoutRoute, path: '/journalists', component: JournalistsListPage });
const journalistDetailRoute = createRoute({ getParentRoute: () => layoutRoute, path: '/journalists/$journalistId', component: JournalistDetailPage });
const envoisPresseRoute = createRoute({ getParentRoute: () => layoutRoute, path: '/presse/envois', component: EnvoisPressePage });
const coverageRoute = createRoute({ getParentRoute: () => layoutRoute, path: '/coverage', component: CoveragePage });
// V1-34 — l'écran « Passages » absorbe l'ancien `/scraper-runs` (qui redirige, mêmes données).
const collecteVueEnsembleRoute = createRoute({ getParentRoute: () => layoutRoute, path: '/collecte', component: CollecteVueEnsemblePage });
const collecteSystemeRoute = createRoute({ getParentRoute: () => layoutRoute, path: '/collecte/systemes/$cle', component: CollecteSystemePage });
const collectePassagesRoute = createRoute({ getParentRoute: () => layoutRoute, path: '/collecte/passages', component: ScraperRunsPage });
const scraperRunsRoute = createRoute({
  getParentRoute: () => layoutRoute,
  path: '/scraper-runs',
  beforeLoad: () => {
    // eslint-disable-next-line @typescript-eslint/only-throw-error
    throw redirect({ to: '/collecte/passages', replace: true });
  },
});
const llmRouterRoute = createRoute({ getParentRoute: () => layoutRoute, path: '/llm/router', component: LlmRouterPage });
const proxyProvidersRoute = createRoute({ getParentRoute: () => layoutRoute, path: '/llm/proxy-providers', component: ProxyProvidersPage });
const rotationsRoute = createRoute({ getParentRoute: () => layoutRoute, path: '/llm/rotations', component: RotationsPage });
const rgpdRoute = createRoute({ getParentRoute: () => layoutRoute, path: '/rgpd/requests', component: RgpdRequestsPage });
const sansContactRoute = createRoute({ getParentRoute: () => layoutRoute, path: '/rgpd/sans-contact', component: SansContactPage });
const effacementsRoute = createRoute({ getParentRoute: () => layoutRoute, path: '/rgpd/effacements', beforeLoad: versOnglet('effacements') });
const fileLinkedinRoute = createRoute({ getParentRoute: () => layoutRoute, path: '/prospection-linkedin', component: FileLinkedinPage });
const originesRoute = createRoute({ getParentRoute: () => layoutRoute, path: '/origines', component: OriginesPage });
const aiActRoute = createRoute({ getParentRoute: () => layoutRoute, path: '/rgpd/ai-act', component: AiActRegisterPage });
const auditRoute = createRoute({ getParentRoute: () => layoutRoute, path: '/audit-logs', component: AuditLogsPage });
const usersRoute = createRoute({ getParentRoute: () => layoutRoute, path: '/users', component: UsersPage });
const settingsRoute = createRoute({ getParentRoute: () => layoutRoute, path: '/settings', component: SettingsPage });
const secteursRoute = createRoute({ getParentRoute: () => layoutRoute, path: '/reglages/secteurs', component: SecteursPage });

// Sprint 19.7 — Campagnes de scraping (live)
const collectesRoute = createRoute({ getParentRoute: () => layoutRoute, path: '/collectes', component: CollectesListePage });
const collectesNewRoute = createRoute({ getParentRoute: () => layoutRoute, path: '/collectes/new', component: CollecteNouvellePage });
const collecteDetailRoute = createRoute({ getParentRoute: () => layoutRoute, path: '/collectes/$collecteId', component: CollecteDetailPage });
// V1-43/44 — sites de commerciaux
const collecteSitesRoute = createRoute({ getParentRoute: () => layoutRoute, path: '/collecte/sites', component: SitesListePage });
const collecteSiteDetailRoute = createRoute({ getParentRoute: () => layoutRoute, path: '/collecte/sites/$siteId', component: SiteDetailPage });

// DM0-COL — anciennes adresses `/campaigns…`, gardées 6 mois (jusqu'au
// 2027-05-01) : elles mènent aux `/collectes…`. Le mot « campagnes » est
// réservé aux campagnes d'e-mails d'Envoi.
const campaignsRedirectRoute = createRoute({
  getParentRoute: () => layoutRoute,
  path: '/campaigns',
  beforeLoad: () => {
    // eslint-disable-next-line @typescript-eslint/only-throw-error
    throw redirect({ to: '/collectes', replace: true });
  },
});
const campaignsNewRedirectRoute = createRoute({
  getParentRoute: () => layoutRoute,
  path: '/campaigns/new',
  beforeLoad: () => {
    // eslint-disable-next-line @typescript-eslint/only-throw-error
    throw redirect({ to: '/collectes/new', replace: true });
  },
});
const campaignDetailRedirectRoute = createRoute({
  getParentRoute: () => layoutRoute,
  path: '/campaigns/$campaignId',
  beforeLoad: ({ params }) => {
    // eslint-disable-next-line @typescript-eslint/only-throw-error
    throw redirect({ to: '/collectes/$collecteId', params: { collecteId: params.campaignId }, replace: true });
  },
});
// Sprint Pipeline 360° — Tags + Audiences
const tagsRoute = createRoute({ getParentRoute: () => layoutRoute, path: '/tags', component: TagsManagerPage });
const audiencesRoute = createRoute({ getParentRoute: () => layoutRoute, path: '/audiences', component: AudiencesListPage });
const audiencesNewRoute = createRoute({ getParentRoute: () => layoutRoute, path: '/audiences/new', component: AudienceBuilderPage });
const audienceDetailRoute = createRoute({ getParentRoute: () => layoutRoute, path: '/audiences/$audienceId', component: AudienceDetailPage });
// Sprint H4 Hardening — Dashboard observabilité
const observabilityRoute = createRoute({ getParentRoute: () => layoutRoute, path: '/admin/observability', component: ObservabilityPage });
// Lot L6 — Console CRM v2
const consoleContactsRoute = createRoute({ getParentRoute: () => layoutRoute, path: '/console/contacts', component: ContactsHubPage });
const relationsLinkedinRoute = createRoute({ getParentRoute: () => layoutRoute, path: '/console/relations-linkedin', component: RelationsLinkedinPage });
const consoleVivierRoute = createRoute({ getParentRoute: () => layoutRoute, path: '/console/vivier', component: CandidatesPage });
// L8-08 — journal du CRM (lecture seule, droit `audit.view`).
const consoleJournalRoute = createRoute({ getParentRoute: () => layoutRoute, path: '/console/journal', component: JournalPage });
const consoleDroitsRoute = createRoute({ getParentRoute: () => layoutRoute, path: '/console/droits', component: DroitsPage });
// V2-31 — apporteurs, lecture seule.
const apporteursRoute = createRoute({ getParentRoute: () => layoutRoute, path: '/apporteurs', component: ApporteursPage });
const apporteurFicheRoute = createRoute({ getParentRoute: () => layoutRoute, path: '/apporteurs/$apporteurId', component: ApporteurFichePage });
// V2-31b — bouton « Voir dans le CRM Pro » de la console du site : cette adresse est remplacée par celle de la fiche.
const lienApporteurRoute = createRoute({ getParentRoute: () => layoutRoute, path: '/reseau/lien/$uuid', component: LienApporteurPage });
const consoleArbitrageRoute = createRoute({ getParentRoute: () => layoutRoute, path: '/console/arbitrage', beforeLoad: versOnglet('arbitrage') });
// N13 (03/10/2026) — valeurs venues d'un tiers, à accepter ou refuser (owner seul).
const consolePropositionsRoute = createRoute({ getParentRoute: () => layoutRoute, path: '/console/propositions', beforeLoad: versOnglet('propositions') });
const consolePersonRoute = createRoute({ getParentRoute: () => layoutRoute, path: '/console/personnes/$personKey', component: PersonTimelinePage });
// Lot L4-C — « Personnes (lettre et guide) » : liste et fiche. Chemin distinct
// de `/console/personnes/$personKey` (fiche 360° tous univers).
const consoleLettreGuideRoute = createRoute({ getParentRoute: () => layoutRoute, path: '/console/lettre-et-guide', component: PersonnesPage });
const consoleLettreGuideDetailRoute = createRoute({ getParentRoute: () => layoutRoute, path: '/console/lettre-et-guide/$personneId', component: PersonneDetailPage });
// Phase 2 stubs
// ════════════════════════════════════════════════════════════════════════════
// LES REDIRECTIONS DU §8.2 DE `10_NAVIGATION-CIBLE.md` — 4 sur 8, et il faut
// dire lesquelles manquent et pourquoi.
// ════════════════════════════════════════════════════════════════════════════
//
// Le document prescrit HUIT redirections. Quatre sont ecrites ici. Les quatre
// autres NE LE SONT PAS, et ce n'est pas un oubli :
//
//   `/console/contacts` -> `/companies` ......... fusion d'un ecran QUI MARCHE
//   `/journalists` -> `/contacts?vue=presse` .... la vue epinglee n'existe pas
//   `/media` -> `/companies?vue=presse` ......... idem
//   `/international/roumanie` -> `/coverage?pays=RO` .. le filtre pays n'existe pas
//
// Les trois dernieres pointent vers des VUES EPINGLEES et un FILTRE PAYS que le
// §8.2 range lui-meme parmi les elements « crees » — donc absents aujourd'hui.
// Ecrire ces 301 maintenant remplacerait trois ecrans qui fonctionnent par une
// liste non filtree : ce serait une regression deguisee en avancement. La
// premiere retire un ecran de la console v2, ce qui est une decision produit.
//
// 🔑 CELLES QUI SONT ECRITES SONT TOUTES UN GAIN NET : leurs quatre adresses
// sont aujourd'hui soit un 404 hors gabarit (D23-009), soit un ecran de
// demonstration qui donne le change (I48-008).

/**
 * §8.2 n. 24 et 25 — `/cold-email` et `/linkedin` sont SUPPRIMEES : un vieux signet mène à l'écran qui les remplace.
 *
 * `I48-008` : « le seul endroit ou le produit DEPASSE son perimetre ». Le lot
 * L7 est explicitement exclu, et ces deux ecrans en portaient l'apparence.
 * `beforeLoad` jette la redirection AVANT tout rendu : le bouchon ne s'affiche
 * plus une fraction de seconde.
 */
const coldEmailRoute = createRoute({
  getParentRoute: () => layoutRoute,
  path: '/cold-email',
  beforeLoad: () => {
    // `redirect()` de TanStack ne rend PAS une Error : c'est un objet de
    // controle que le routeur intercepte, et `throw` est la facon PRESCRITE
    // par la librairie de rediriger depuis `beforeLoad`. La regle a raison en
    // general et tort ici ; on la desarme sur CETTE ligne, jamais sur le
    // fichier — un fichier entier desarme finit par cacher un vrai defaut.
    // eslint-disable-next-line @typescript-eslint/only-throw-error
    throw redirect({ to: '/envoi/campagnes', replace: true });
  },
});
const linkedInRoute = createRoute({
  getParentRoute: () => layoutRoute,
  path: '/linkedin',
  beforeLoad: () => {
    // `redirect()` de TanStack ne rend PAS une Error : c'est un objet de
    // controle que le routeur intercepte, et `throw` est la facon PRESCRITE
    // par la librairie de rediriger depuis `beforeLoad`. La regle a raison en
    // general et tort ici ; on la desarme sur CETTE ligne, jamais sur le
    // fichier — un fichier entier desarme finit par cacher un vrai defaut.
    // eslint-disable-next-line @typescript-eslint/only-throw-error
    throw redirect({ to: '/prospection-linkedin', replace: true });
  },
});

/** Ecran « pas encore livre ». Hors menu : on n'y arrive que par un signet. */
const pasEncoreLivreRoute = createRoute({
  getParentRoute: () => layoutRoute,
  path: '/pas-encore-livre',
  component: PasEncoreLivrePage,
  // D25-007 dit qu'AUCUNE route du depot ne declare `validateSearch`, si bien
  // qu'aucun etat d'ecran ne survit a un rechargement. Celle-ci le declare :
  // c'est une route neuve, autant ne pas naitre avec le defaut.
  //  `exactOptionalPropertyTypes` est a `true` dans ce depot : ecrire
  //  `{ lot: undefined }` n'est PAS la meme chose que ne pas ecrire la cle, et
  //  le compilateur refuse la confusion. On omet donc la cle absente.
  validateSearch: (recherche: Record<string, unknown>): { lot?: string } =>
    typeof recherche.lot === 'string' ? { lot: recherche.lot } : {},
});

/**
 * §8.2 n. 26 — `/crm` -> `/contacts`.
 *
 * `D23-009` : retiree a l'etape 0 SANS redirection, elle tombait sur l'ecran
 * « Page introuvable », lequel a pour parent `rootRoute` et non `layoutRoute` —
 * donc rendu HORS gabarit, sans barre laterale, avec un seul lien. La cible
 * `/contacts` existe et fonctionne.
 */
const crmRedirectRoute = createRoute({
  getParentRoute: () => layoutRoute,
  path: '/crm',
  beforeLoad: () => {
    // `redirect()` de TanStack ne rend PAS une Error : c'est un objet de
    // controle que le routeur intercepte, et `throw` est la facon PRESCRITE
    // par la librairie de rediriger depuis `beforeLoad`. La regle a raison en
    // general et tort ici ; on la desarme sur CETTE ligne, jamais sur le
    // fichier — un fichier entier desarme finit par cacher un vrai defaut.
    // eslint-disable-next-line @typescript-eslint/only-throw-error
    throw redirect({ to: '/contacts', replace: true });
  },
});

/**
 * §8.2 n. 27 — `/analytics` -> le tableau de bord.
 *
 * ⚠️ ECART ASSUME, ET IL FAUT L'ECRIRE. Le document prescrit `301 -> /pilotage`.
 * Le groupe PILOTAGE fait partie des elements « crees » du §8.2 : il N'EXISTE
 * PAS. Rediriger un 404 vers un autre 404 serait pire que de ne rien faire.
 *
 * La cible retenue est `/`, et ce n'est pas un pis-aller arbitraire : le meme
 * §8.2 dit que les quatre indicateurs de collecte de l'accueil DESCENDENT vers
 * PILOTAGE › Tableaux de bord. L'accueil d'aujourd'hui porte donc exactement ce
 * que la cible portera. Le jour ou `/pilotage` existe, cette ligne le vise.
 */
const analyticsRedirectRoute = createRoute({
  getParentRoute: () => layoutRoute,
  path: '/analytics',
  beforeLoad: () => {
    // `redirect()` de TanStack ne rend PAS une Error : c'est un objet de
    // controle que le routeur intercepte, et `throw` est la facon PRESCRITE
    // par la librairie de rediriger depuis `beforeLoad`. La regle a raison en
    // general et tort ici ; on la desarme sur CETTE ligne, jamais sur le
    // fichier — un fichier entier desarme finit par cacher un vrai defaut.
    // eslint-disable-next-line @typescript-eslint/only-throw-error
    throw redirect({ to: '/', replace: true });
  },
});
// F7 — `/crm` et `/analytics` retirés : les écrans bouchons portaient le
// vocabulaire du chantier CRM cible. Ils tombent désormais sur l'écran
// « Page introuvable » — ce qui n'est vrai que depuis D22-007 : jusque-là ils
// tombaient sur le `<p>Not Found</p>` anglais de la librairie.

// D22-007 / D28-013 — `notFoundRoute` (`path: '/*'`) est SUPPRIMÉE : elle
// n'attrapait rien (voir `notFoundComponent` sur `rootRoute` ci-dessus) et sa
// seule présence laissait croire le contraire à la lecture.

// ════════════════════════════════════════════════════════════════════════════
// DM0-COQ — COQUILLE À DEUX PRODUITS (plan 30 § 4.2)
// ════════════════════════════════════════════════════════════════════════════
//
// TOUTES les routes des deux produits sont créées ici, d'un coup : les lots
// d'écran remplacent le CONTENU de leur fichier de page et ne touchent jamais
// ce fichier. Chaque route d'Envoi porte `exigerProduit('envoi')` : sans
// `produits.envoi` posé par la console (le cas d'Axion en production), elle
// répond « Page introuvable », sans indice.

// CRM Pro — onglets du tableau de bord, et l'écran commun « Mon compte ».
const tachesRoute = createRoute({ getParentRoute: () => layoutRoute, path: '/taches', component: MesTachesPage });
const affairesRoute = createRoute({ getParentRoute: () => layoutRoute, path: '/affaires', component: AffairesPage });
const compteRoute = createRoute({ getParentRoute: () => layoutRoute, path: '/compte', component: ComptePage });

// Envoi — `/envoi` seul mène aux campagnes.
const envoiRoute = createRoute({
  getParentRoute: () => layoutRoute,
  path: '/envoi',
  beforeLoad: async (options) => {
    await exigerProduit('envoi')(options);
    // eslint-disable-next-line @typescript-eslint/only-throw-error
    throw redirect({ to: '/envoi/campagnes', replace: true });
  },
});
const gardeEnvoi = exigerProduit('envoi');
const envoiCampagnesRoute = createRoute({ getParentRoute: () => layoutRoute, path: '/envoi/campagnes', beforeLoad: gardeEnvoi, component: CampagnesPage });
const envoiCalendrierRoute = createRoute({ getParentRoute: () => layoutRoute, path: '/envoi/campagnes/calendrier', beforeLoad: gardeEnvoi, component: CalendrierEnvoisPage });
const envoiNouvelleCampagneRoute = createRoute({
  getParentRoute: () => layoutRoute,
  path: '/envoi/campagnes/nouvelle',
  // V2-36f — arrivée depuis la console du site : tout paramètre inconnu ou personnel quitte l'adresse AVANT l'affichage.
  beforeLoad: async (options) => {
    const propre = adresseANettoyer(options.search);
    // eslint-disable-next-line @typescript-eslint/only-throw-error
    if (propre !== null) throw redirect({ to: '/envoi/campagnes/nouvelle', search: propre as never, replace: true });
    await gardeEnvoi(options);
  },
  component: NouvelleCampagnePage,
});
const envoiMessagesRoute = createRoute({ getParentRoute: () => layoutRoute, path: '/envoi/campagnes/messages', beforeLoad: gardeEnvoi, component: MessagesTypesPage });
const envoiMessageRoute = createRoute({ getParentRoute: () => layoutRoute, path: '/envoi/campagnes/messages/$messageId', beforeLoad: gardeEnvoi, component: MessageEditeurPage });
const envoiResultatsRoute = createRoute({ getParentRoute: () => layoutRoute, path: '/envoi/campagnes/resultats', beforeLoad: gardeEnvoi, component: ResultatsPage });
// Offre « Envoi seul » : le carnet de destinataires (ADR-11 § 11.5).
const envoiDestinatairesRoute = createRoute({ getParentRoute: () => layoutRoute, path: '/envoi/campagnes/destinataires', beforeLoad: gardeEnvoi, component: DestinatairesPage });
const envoiCampagneRoute = createRoute({ getParentRoute: () => layoutRoute, path: '/envoi/campagnes/$campagneId', beforeLoad: gardeEnvoi, component: CampagneSuiviPage });
// Lot 3 F11 : `?contact_id=` (entier > 0) filtre l'écran sur un contact (lien depuis sa fiche) ; toute autre valeur est ignorée.
const envoiReponsesRoute = createRoute({
  getParentRoute: () => layoutRoute,
  path: '/envoi/reponses',
  beforeLoad: gardeEnvoi,
  component: ReponsesPage,
  validateSearch: (recherche: Record<string, unknown>): { contact_id?: number } => {
    const brut = recherche.contact_id;
    const valeur = typeof brut === 'string' && /^[1-9][0-9]{0,14}$/.test(brut) ? Number(brut) : brut;
    return typeof valeur === 'number' && Number.isSafeInteger(valeur) && valeur > 0 ? { contact_id: valeur } : {};
  },
});
const envoiReponsesARattacherRoute = createRoute({ getParentRoute: () => layoutRoute, path: '/envoi/reponses/a-rattacher', beforeLoad: gardeEnvoi, component: ReponsesARattacherPage });
const envoiValidationsRoute = createRoute({ getParentRoute: () => layoutRoute, path: '/envoi/reponses/a-valider', beforeLoad: gardeEnvoi, component: ValidationsPage });
const envoiReponsesTraiteesRoute = createRoute({ getParentRoute: () => layoutRoute, path: '/envoi/reponses/traitees', beforeLoad: gardeEnvoi, component: ReponsesTraiteesPage });
const envoiBoitesRoute = createRoute({ getParentRoute: () => layoutRoute, path: '/envoi/boites', beforeLoad: gardeEnvoi, component: BoitesPage });
const envoiAdressesRoute = createRoute({ getParentRoute: () => layoutRoute, path: '/envoi/boites/adresses', beforeLoad: gardeEnvoi, component: AdressesEnvoiPage });
const envoiBoiteRoute = createRoute({ getParentRoute: () => layoutRoute, path: '/envoi/boites/$boiteId', beforeLoad: gardeEnvoi, component: BoitePage });
const envoiDomainesRoute = createRoute({ getParentRoute: () => layoutRoute, path: '/envoi/domaines', beforeLoad: gardeEnvoi, component: DomainesPage });
const envoiDomaineRoute = createRoute({ getParentRoute: () => layoutRoute, path: '/envoi/domaines/$domaineId', beforeLoad: gardeEnvoi, component: DomainePage });
const envoiServeursRoute = createRoute({ getParentRoute: () => layoutRoute, path: '/envoi/serveurs', beforeLoad: gardeEnvoi, component: ServeursPage });
const envoiConfigurationRoute = createRoute({ getParentRoute: () => layoutRoute, path: '/envoi/serveurs/configuration', beforeLoad: gardeEnvoi, component: ConfigurationPage });
const envoiChauffeRoute = createRoute({ getParentRoute: () => layoutRoute, path: '/envoi/chauffe', beforeLoad: gardeEnvoi, component: ChauffePage });
const envoiSanteRoute = createRoute({ getParentRoute: () => layoutRoute, path: '/envoi/sante', beforeLoad: gardeEnvoi, component: SantePage });
const envoiChercherRoute = createRoute({ getParentRoute: () => layoutRoute, path: '/envoi/sante/chercher', beforeLoad: gardeEnvoi, component: ChercherEnvoiPage });
const envoiReputationRoute = createRoute({ getParentRoute: () => layoutRoute, path: '/envoi/sante/reputation', beforeLoad: gardeEnvoi, component: ReputationPage });
const envoiMiseEnRouteRoute = createRoute({ getParentRoute: () => layoutRoute, path: '/envoi/sante/mise-en-route', beforeLoad: gardeEnvoi, component: MiseEnRoutePage });
const envoiFeuVertRoute = createRoute({ getParentRoute: () => layoutRoute, path: '/envoi/sante/feu-vert', beforeLoad: gardeEnvoi, component: FeuVertPage });
const envoiSequencesRoute = createRoute({ getParentRoute: () => layoutRoute, path: '/envoi/sequences', beforeLoad: gardeEnvoi, component: SequencesPage });
const envoiSequenceRoute = createRoute({ getParentRoute: () => layoutRoute, path: '/envoi/sequences/$sequenceId', beforeLoad: gardeEnvoi, component: SequencePage });
const envoiInscriptionsRoute = createRoute({ getParentRoute: () => layoutRoute, path: '/envoi/sante/inscriptions', beforeLoad: gardeEnvoi, component: InscriptionsPage });
const envoiReputationLotRoute = createRoute({ getParentRoute: () => layoutRoute, path: '/envoi/sante/reputation/lot', beforeLoad: gardeEnvoi, component: ReputationLotPage });
const envoiAdressesEcarteesRoute = createRoute({ getParentRoute: () => layoutRoute, path: '/envoi/desinscriptions/ecartees', beforeLoad: gardeEnvoi, component: AdressesEcarteesPage });
const envoiDesinscriptionsRoute = createRoute({ getParentRoute: () => layoutRoute, path: '/envoi/desinscriptions', beforeLoad: gardeEnvoi, component: DesinscriptionsPage });
const envoiAlertesRoute = createRoute({ getParentRoute: () => layoutRoute, path: '/envoi/alertes', beforeLoad: gardeEnvoi, component: AlertesEnvoiPage });
const envoiReglagesRoute = createRoute({ getParentRoute: () => layoutRoute, path: '/envoi/reglages', beforeLoad: gardeEnvoi, component: ReglagesEnvoiPage });
const envoiIdentiteRoute = createRoute({ getParentRoute: () => layoutRoute, path: '/envoi/reglages/identite', beforeLoad: gardeEnvoi, component: IdentitePage });
const envoiReglagesAlertesRoute = createRoute({ getParentRoute: () => layoutRoute, path: '/envoi/reglages/alertes', beforeLoad: gardeEnvoi, component: ReglagesAlertesPage });
const envoiReglesRoute = createRoute({ getParentRoute: () => layoutRoute, path: '/envoi/reglages/regles', beforeLoad: gardeEnvoi, component: ReglesPrudencePage });
const envoiConnexionCrmRoute = createRoute({ getParentRoute: () => layoutRoute, path: '/envoi/reglages/connexion-crm', beforeLoad: gardeEnvoi, component: ConnexionCrmPage });

// La page PUBLIQUE de désinscription (lien d'un e-mail) est servie par le BACKEND
// (`/desinscription/*` routé par le Caddyfile) : aucune route SPA ne doit la masquer.

export const routeTree = rootRoute.addChildren([
  loginRoute,
  twoFactorRoute,
  magicLinkRoute,
  magicLinkVerifyRoute,
  passwordResetRoute,
  layoutRoute.addChildren([
    dashboardRoute,
    companiesRoute,
    companyDetailRoute,
    contactsRoute,
    roumanieRoute,
    evenementsRoute,
    evenementDetailRoute,
    federationsRoute,
    federationDetailRoute,
    aTraiterRoute,
    contactsAValiderRoute,
    journalAValiderRoute,
    transmissionRoute,
    doublonsRoute,
    listesRoute,
    prospectsApporteursRoute,
    prospectsAVerifierRoute,
    prospectFicheRoute,
    listeDetailRoute,
    mediaRoute,
    mediaDetailRoute,
    podcastsRoute,
    mediasHubRoute,
    journalistsRoute,
    envoisPresseRoute,
    journalistDetailRoute,
    coverageRoute,
    scraperRunsRoute,
    collecteVueEnsembleRoute,
    collecteSystemeRoute,
    collectePassagesRoute,
    llmRouterRoute,
    proxyProvidersRoute,
    rotationsRoute,
    rgpdRoute,
    sansContactRoute,
    effacementsRoute,
    originesRoute,
    fileLinkedinRoute,
    aiActRoute,
    auditRoute,
    usersRoute,
    settingsRoute,
    secteursRoute,
    collectesRoute,
    collectesNewRoute,
    collecteDetailRoute,
    collecteSitesRoute,
    collecteSiteDetailRoute,
    campaignsRedirectRoute,
    campaignsNewRedirectRoute,
    campaignDetailRedirectRoute,
    tagsRoute,
    audiencesRoute,
    audiencesNewRoute,
    audienceDetailRoute,
    observabilityRoute,
    consoleContactsRoute,
    relationsLinkedinRoute,
    consoleVivierRoute,
    consoleJournalRoute,
    consoleDroitsRoute,
    apporteursRoute,
    apporteurFicheRoute,
    lienApporteurRoute,
    consoleArbitrageRoute,
    consolePropositionsRoute,
    consolePersonRoute,
    consoleLettreGuideRoute,
    consoleLettreGuideDetailRoute,
    coldEmailRoute,
    linkedInRoute,
    pasEncoreLivreRoute,
    crmRedirectRoute,
    analyticsRedirectRoute,
    tachesRoute,
    affairesRoute,
    compteRoute,
    envoiRoute,
    envoiCampagnesRoute,
    envoiCalendrierRoute,
    envoiNouvelleCampagneRoute,
    envoiMessagesRoute,
    envoiMessageRoute,
    envoiResultatsRoute,
    envoiDestinatairesRoute,
    envoiCampagneRoute,
    envoiReponsesRoute,
    envoiReponsesARattacherRoute,
    envoiValidationsRoute,
    envoiReponsesTraiteesRoute,
    envoiBoitesRoute,
    envoiAdressesRoute,
    envoiBoiteRoute,
    envoiDomainesRoute,
    envoiDomaineRoute,
    envoiServeursRoute,
    envoiConfigurationRoute,
    envoiChauffeRoute,
    envoiSanteRoute,
    envoiReputationRoute,
    envoiReputationLotRoute,
    envoiAdressesEcarteesRoute,
    envoiChercherRoute,
    envoiFeuVertRoute,
    envoiMiseEnRouteRoute,
    envoiSequencesRoute,
    envoiSequenceRoute,
    envoiInscriptionsRoute,
    envoiDesinscriptionsRoute,
    envoiAlertesRoute,
    envoiReglagesRoute,
    envoiIdentiteRoute,
    envoiReglagesAlertesRoute,
    envoiReglesRoute,
    envoiConnexionCrmRoute,
  ]),
]);

/**
 * Sidebar 2026 — Axion CRM Pro
 *
 * Sidebar groupée style Linear/Notion. 260 px expanded / 64 px collapsed.
 * Sections groupées avec headers uppercase. NavLink avec icon lucide-react.
 *
 * Important : préserve les `data-tour` attributes pour l'onboarding Joyride
 * (data-tour="sidebar", "nav-dashboard", "nav-companies", "nav-settings").
 */
import { useMemo, useRef, useState, type ReactNode } from 'react';
import { Link, useRouterState } from '@tanstack/react-router';
import { useQuery } from '@tanstack/react-query';
import { api } from '@/lib/api';
import {
  LayoutDashboard,
  Building2,
  Users as UsersIcon,
  Map as MapIcon,
  Store,
  Activity,
  Bot,
  Network,
  RotateCw,
  ShieldCheck,
  FileText,
  ScrollText,
  UserCog,
  Settings as SettingsIcon,
  Megaphone,
  ChevronsLeft,
  ChevronRight,
  ChevronsRight,
  Lock,
  Hash,
  Users2,
  Newspaper,
  Mic,
  Mail,
  Scale,
  Send,
  GraduationCap,
  CalendarDays,
  Landmark,
  Compass,
  CopyCheck,
  ListChecks,
  Inbox,
  Linkedin,
  Briefcase,
  Target,
  List,
  UserX,
  Handshake,
  UserSearch,
  History,
  Gauge,
} from 'lucide-react';
import { cn, Tooltip } from '@/components/ui';
import { fileLinkedinDisponible } from './useDrapeauxMenu';
import { WorkspaceSelector } from './WorkspaceSelector';
import { SelecteurProduit, PastilleProduit } from './SelecteurProduit';
import { construireMenu, DRAPEAUX_FERMES, type DrapeauxMenu } from './navigationRegistre';
import { sectionsEnvoi, LIBELLES_COMPTEUR_ENVOI, type CleCompteurEnvoi } from './navigationEnvoi';
import { useProduitCourant, type Produit } from '@/features/socle/produit/useProduitCourant';
import { dernierEspace, type EspaceProduit } from '@/features/socle/produit/dernierePage';
import { useProduitsVisibles } from '@/features/socle/produits/useProduits';
import { PointDeFeu, feuAffiche, useCompteursEnvoi, useEtatEnvois, type CompteursEnvoi, type FeuEnvois } from '@/features/socle/EtatEnvois';
import { useConsoleFeatures } from '@/features/crm-console/useConsoleFeatures';
import type { ConsoleFeatures } from '@/features/crm-console/useConsoleFeatures';
import { PastilleCompteur } from '@/features/a-traiter/PastilleCompteur';
import { useEstOwner } from '@/features/propositions/useEstOwner';
import { useMesPermissions } from '@/lib/permissions';
import {
  LIBELLES_COMPTEUR,
  libelleTotalATraiter,
  totalDesCompteurs,
  avecTotalATraiter,
  useCompteursATraiter,
  type CleCompteur,
  type CompteursATraiter,
} from '@/features/a-traiter/compteurs';

export interface NavItem {
  to: string;
  label: string;
  icon: ReactNode;
  dataTour?: string;
  locked?: boolean;
  /**
   * Pastille « À traiter » (audit UX lot 8) : le nombre d'éléments en attente
   * de la file, servi par `/crm/a-traiter/compteurs`. Rien n'est affiché tant
   * que le compteur est inconnu, en échec ou nul.
   */
  compteur?: CleCompteur;
  /** DM0-COQ — pastille de la barre d'Envoi, servie par `GET /envoi/compteurs`. */
  compteurEnvoi?: CleCompteurEnvoi;
  /** DM0-COQ — point de feu des envois (« Santé des envois »). */
  pointDeFeu?: boolean;
}

export interface NavSection {
  id: string;
  title: string;
  items: NavItem[];
  /** Section sans en-tête, toujours dépliée (le tableau de bord seul). */
  sansTitre?: boolean;
  /** Repliée à l'arrivée (lue du registre). */
  repliee?: boolean;
  /** Couleur de l'espace : Envoi garde son turquoise. */
  produit?: 'envoi';
}

/**
 * Lot 2 UX (audit du 02/10/2026, P1-1 et P1-2) — la barre RÉORGANISÉE.
 *
 * Avant : 27 entrées, dont ONZE sous « Contacts » (contacts, entreprises,
 * presse, événements, fédérations, doublons…) et six outils de développeur
 * au premier niveau (« LLM Router », « Proxies », « Rotations »,
 * « Observabilité », « Registre AI Act », « Journaux d'audit »).
 *
 * Après : le tableau de bord seul en tête, des sections claires dans l'ordre
 * de la journée, puis une section « Technique » en dernier :
 *  - À traiter         : ce qui attend une décision (doublons, rattachements) ;
 *  - Ma base           : entreprises, contacts, newsletter et guide,
 *                        candidats (les entreprises étrangères passent par le filtre Pays ;
 *                        pas d’entrée par pays) ;
 *  - Presse            : médias, journalistes, communiqués ;
 *  - Réseaux           : fédérations et ordres, événements ;
 *  - Ciblage           : audiences, listes (CHOISIR à qui s'adresser) ;
 *  - Alimenter la base : collectes, carte de France (FAIRE ENTRER des
 *                        entreprises — un autre geste que cibler, revue A09) ;
 *  - Réglages          : paramètres, utilisateurs, étiquettes, demandes RGPD ;
 *  - Technique         : REPLIÉE par défaut (l'accordéon ne l'ouvre que si la
 *    page courante en fait partie, ou sur un clic). Tout y est renommé en
 *    français ; les routes, elles, ne changent pas.
 *
 * Un libellé = un mot partout : le menu, le titre de la page et le fil
 * d'Ariane (`AutoBreadcrumbs.tsx`) disent la même chose — garde
 * `tests/components/navigation-cible.test.tsx`.
 *
 * Les `data-tour` de la visite guidée sont préservés (nav-dashboard,
 * nav-companies, nav-settings, nav-campaigns).
 */
const icone = (I: typeof LayoutDashboard) => <I className="h-4 w-4" />;

/** Icône de chaque clé du registre (`navigationRegistre.ts`) : UNE icône distincte par entrée (test navigation-registre). */
export const ICONES: Record<string, typeof LayoutDashboard> = {
  accueil: LayoutDashboard, taches: ListChecks, affaires: Briefcase, doublons: CopyCheck, arbitrage: Scale,
  propositions: Inbox, effacements: UserX, entreprises: Building2, contacts: Users2, 'contacts-ancien': UsersIcon,
  lettre: Mail, origines: Compass, candidats: GraduationCap, apporteurs: Handshake, 'prospects-apporteurs': UserSearch, collectes: Megaphone,
  carte: MapIcon, 'vue-ensemble': Gauge, passages: History, sites: Store, segments: Target, listes: List, linkedin: Linkedin, medias: Newspaper,
  journalistes: Mic, envois: Send, federations: Landmark, evenements: CalendarDays, parametres: SettingsIcon,
  utilisateurs: UserCog, etiquettes: Hash, rgpd: ShieldCheck, sante: Activity, moteurs: Bot, relais: Network,
  rotation: RotateCw, 'registre-ia': FileText, journal: ScrollText,
};

/** Identifiant de la section repliée par défaut — lu par la garde. */
export const SECTION_TECHNIQUE = 'technique';

/**
 * L'arborescence complète du menu, pour l'écran et pour les gardes. Elle est LUE du registre
 * (`navigationRegistre.ts`) : ici on ne fait que poser les icônes.
 */
export function sectionsDeNavigation(
  features: ConsoleFeatures,
  owner = false,
  linkedin = false,
  autres: Partial<Pick<DrapeauxMenu, 'envoi' | 'apporteurs_reseau' | 'medias_ecrans'>> = {},
  /** V1-29 — les droits du compte. Absent : pas de filtre (gardes) ; présent, même vide : seules les entrées permises. */
  permissions?: ReadonlySet<string>,
): NavSection[] {
  const drapeaux: DrapeauxMenu = {
    ...DRAPEAUX_FERMES,
    console_v2: features.console_v2,
    vivier: features.universes?.vivier === true,
    owner,
    linkedin,
    ...autres,
  };
  return construireMenu(drapeaux, undefined, undefined, permissions).map(({ items, ...section }) => ({
    ...section,
    items: items.map(({ icone: cle, section: _s, ordre: _o, drapeaux: _d, sauf: _x, permission: _p, ...item }) => ({
      ...item,
      icon: icone(ICONES[cle] ?? LayoutDashboard),
    })),
  }));
}

export { fileLinkedinDisponible };

/**
 * DM0-COQ — l'espace dont la barre montre le menu (ADR-14 : un produit à la
 * fois). Un écran COMMUN (utilisateurs, journal, RGPD, compte) garde la barre
 * du dernier produit parcouru.
 */
export function espaceDeLaBarre(produit: Produit, visibles: Record<EspaceProduit, boolean>, dernier: EspaceProduit | null): EspaceProduit {
  if (produit === 'envoi' && visibles.envoi) return 'envoi';
  if (produit === 'commun' && dernier !== null && visibles[dernier]) return dernier;
  if (visibles.crm) return 'crm';
  return visibles.envoi ? 'envoi' : 'crm';
}

export interface SidebarProps {
  collapsed: boolean;
  onToggleCollapse: () => void;
  /**
   * D30-005 — la barre prend la largeur de son conteneur au lieu de ses 260 px.
   *
   * Rendue DANS le tiroir mobile, la largeur fixe laissait une bande morte :
   * mesure du 2026-08-22, 375 px de téléphone moins 260 px de barre = 115 px de
   * vide qui n'était ni la barre ni le voile — on y tapotait sans effet. Le
   * drapeau reste optionnel : la colonne de bureau garde ses 260 px, qui sont
   * une largeur de gabarit et non un accident.
   */
  pleineLargeur?: boolean;
}

export function Sidebar({ collapsed, onToggleCollapse, pleineLargeur = false }: SidebarProps) {
  const router = useRouterState({ select: (s) => s.location.pathname });
  const features = useConsoleFeatures();
  const owner = useEstOwner();
  const { permissions } = useMesPermissions();
  // DM0-COQ — un produit à la fois. Sans Envoi (production d'Axion
  // aujourd'hui), `identite` est faux et la barre est EXACTEMENT celle d'avant
  // (empreinte HTML gardée par `tests/components/routes-envoi-gardees.test.tsx`).
  const produitCourant = useProduitCourant();
  const visibles = useProduitsVisibles();
  const espace = espaceDeLaBarre(produitCourant, visibles, dernierEspace());
  const identite = visibles.envoi;
  const deuxProduits = visibles.crm && visibles.envoi;
  // UI-LI — la réponse de la sonde dépend de l'espace : la clé le porte (jamais de réponse d'un espace pour un autre),
  // et sans espace connu on ne sonde pas. `staleTime` : la file n'est pas rechargée à chaque rendu.
  const { data: moi } = useQuery<{ user?: { current_workspace_id?: string | null } }>({
    queryKey: ['auth', 'me'],
    queryFn: async () => (await api.get<{ user?: { current_workspace_id?: string | null } }>('/auth/me')).data,
    retry: false,
    staleTime: 5 * 60_000,
  });
  const espaceCourant = moi?.user?.current_workspace_id ?? null;
  const { data: linkedin } = useQuery({
    queryKey: ['menu', 'prospection-linkedin-disponible', espaceCourant],
    queryFn: fileLinkedinDisponible,
    enabled: espace !== 'envoi' && espaceCourant !== null,
    retry: false,
    staleTime: 5 * 60_000,
    refetchOnWindowFocus: false,
  });
  const sections = espace === 'envoi' ? sectionsEnvoi(features) : sectionsDeNavigation(features, owner, linkedin === true, { envoi: visibles.envoi }, permissions);
  const dansEnvoi = espace === 'envoi' && visibles.envoi;
  const { data: compteursEnvoi } = useCompteursEnvoi(dansEnvoi);
  const { data: etatEnvois } = useEtatEnvois(dansEnvoi);
  const feu = feuAffiche(etatEnvois);
  // Les pastilles « À traiter » : la route vit derrière le drapeau de la
  // console, on ne la demande donc que console ouverte.
  const { data: compteursLus } = useCompteursATraiter(features.console_v2);
  const compteurs = useMemo(() => avecTotalATraiter(compteursLus), [compteursLus]);

  // PLUSIEURS sections peuvent être ouvertes (V1-28, décision du 16/12) : toutes le sont à l'arrivée, sauf
  // celles que le registre marque `repliee` (Administration technique). Un mur de liens n'en résulte plus : le
  // menu intermédiaire tient en 7 sections de 3 à 6 entrées.
  //
  // La section de la page courante est TOUJOURS ouverte à l'arrivée : arriver sur un écran dont l'entrée de
  // menu est repliée donnerait l'impression d'avoir quitté l'application.
  const sectionDeLaPage = sections.find((s) =>
    s.items.some((i) => entreeActive(i.to, router)),
  );
  const departOuvertes = (): ReadonlySet<string> =>
    new Set([...sections.filter((s) => s.repliee !== true).map((s) => s.id), ...(sectionDeLaPage ? [sectionDeLaPage.id] : [])]);
  const [etatOuvertes, setEtatOuvertes] = useState<{ espace: string; ouvertes: ReadonlySet<string>; connues: ReadonlySet<string> }>(() => ({
    espace,
    ouvertes: departOuvertes(),
    connues: new Set(sections.map((s) => s.id)),
  }));
  // Les sections du CRM et celles d'Envoi n'ont pas les mêmes identifiants : changer d'espace repart du départ de l'espace atteint.
  if (etatOuvertes.espace !== espace) {
    setEtatOuvertes({ espace, ouvertes: departOuvertes(), connues: new Set(sections.map((s) => s.id)) });
  }
  // V1-29 — le menu se filtre par droit : une section peut ARRIVER après le premier rendu (les droits
  // se lisent dans `/auth/me`). Une section vue pour la première fois prend son état de départ (ouverte,
  // sauf si le registre la marque repliée) ; celles que l'utilisateur a déjà pliées ou dépliées ne bougent pas.
  const nouvelles = sections.filter((s) => !etatOuvertes.connues.has(s.id));
  if (etatOuvertes.espace === espace && nouvelles.length > 0) {
    setEtatOuvertes({
      espace,
      ouvertes: new Set([...etatOuvertes.ouvertes, ...nouvelles.filter((s) => s.repliee !== true || s.id === sectionDeLaPage?.id).map((s) => s.id)]),
      connues: new Set([...etatOuvertes.connues, ...nouvelles.map((s) => s.id)]),
    });
  }
  const ouvertes = etatOuvertes.espace === espace ? etatOuvertes.ouvertes : departOuvertes();
  const setOuvertes = (suite: ReadonlySet<string> | ((avant: ReadonlySet<string>) => ReadonlySet<string>)) =>
    setEtatOuvertes((e) => ({ ...e, espace, ouvertes: typeof suite === 'function' ? suite(e.espace === espace ? e.ouvertes : departOuvertes()) : suite }));

  // La navigation peut aussi venir d'ailleurs (recherche globale, lien interne, retour arrière) : la section
  // de la page s'ouvre alors, sinon le menu dirait le contraire de l'écran. Les autres ne bougent pas.
  const derniereSectionSuivie = useRef<string | null>(sectionDeLaPage?.id ?? null);
  if (sectionDeLaPage !== undefined && derniereSectionSuivie.current !== sectionDeLaPage.id) {
    derniereSectionSuivie.current = sectionDeLaPage.id;
    // Mise à jour fonctionnelle : une section arrivée dans le même rendu (droits lus plus tard) ne doit pas être écrasée.
    const idPage = sectionDeLaPage.id;
    if (!ouvertes.has(idPage)) {
      setOuvertes((avant) => new Set([...avant, idPage]));
    }
  }

  return (
    <aside
      data-tour="sidebar"
      // DM0-COQ — liseré de 4 px à la couleur de l'espace (ADR-13 § 1). Posé
      // seulement quand Envoi existe : sans lui, rien ne change.
      {...(identite ? { 'data-produit': espace, 'data-lisere': '' } : {})}
      className={cn(
        'flex h-screen shrink-0 flex-col border-r border-sidebar-border bg-sidebar transition-[width] duration-200 ease-out',
        collapsed ? 'w-16' : pleineLargeur ? 'w-full' : 'w-[260px]',
        identite && 'border-l-4 border-l-produit',
      )}
      aria-label="Navigation latérale"
    >
      {/* Logo + workspace */}
      <div className={cn('flex flex-col gap-2 border-b border-sidebar-border px-3 py-4', collapsed && 'items-center px-2')}>
        {dansEnvoi ? (
          // Espace Envoi : la marque d'Envoi (maquette campagnes.html).
          <Link
            to="/envoi/campagnes"
            className={cn('flex items-center gap-2 px-1 py-0.5', collapsed && 'justify-center px-0')}
            aria-label={collapsed ? 'Axion Envoi — campagnes' : undefined}
          >
            <PastilleProduit produit="envoi" />
            {!collapsed && <span className="text-sm font-bold tracking-tight text-white">Axion Envoi</span>}
          </Link>
        ) : collapsed ? (
          <Link
            to="/"
            className="flex h-9 w-9 items-center justify-center rounded-lg bg-gradient-to-br from-brand-600 to-brand-700 text-sm font-bold text-white shadow-sm"
            aria-label="Axion CRM Pro — accueil"
          >
            A
          </Link>
        ) : (
          <>
            <Link to="/" className={cn('flex items-center gap-2 px-1 py-0.5', pleineLargeur && 'min-h-[44px]')}>
              <span className="flex h-8 w-8 items-center justify-center rounded-lg bg-gradient-to-br from-brand-600 to-brand-700 text-sm font-bold text-white shadow-sm">
                A
              </span>
              <span className="text-sm font-bold tracking-tight text-white">Axion CRM Pro</span>
            </Link>
          </>
        )}
        {deuxProduits && <SelecteurProduit espace={espace} reduit={collapsed} tactile={pleineLargeur} />}
        {!collapsed && <WorkspaceSelector />}
      </div>

      {/* Navigation groups */}
      <nav className="flex-1 overflow-y-auto px-2 py-3" aria-label="Navigation principale">
        {sections.map((section) => (
          <NavSectionBlock
            key={section.id}
            section={section}
            collapsed={collapsed}
            currentPath={router}
            compteurs={compteurs}
            compteursEnvoi={compteursEnvoi}
            feu={feu}
            identite={identite}
            ouverte={ouvertes.has(section.id)}
            tactile={pleineLargeur}
            onBasculer={() =>
              setOuvertes((avant) => {
                const apres = new Set(avant);
                if (apres.has(section.id)) apres.delete(section.id);
                else apres.add(section.id);
                return apres;
              })
            }
          />
        ))}
      </nav>

      {/* Collapse toggle */}
      <div className="border-t border-sidebar-border p-2">
        <button
          type="button"
          onClick={onToggleCollapse}
          className={cn(
            'inline-flex w-full items-center gap-2 rounded-lg px-2 py-1.5 text-xs font-medium text-sidebar-fg-muted transition',
            'hover:bg-white/10 hover:text-white',
            collapsed && 'justify-center',
          )}
          aria-label={collapsed ? 'Étendre la barre latérale' : 'Réduire la barre latérale'}
          title={collapsed ? 'Étendre' : 'Réduire'}
        >
          {collapsed ? <ChevronsRight className="h-4 w-4" /> : <ChevronsLeft className="h-4 w-4" />}
          {!collapsed && <span>Réduire</span>}
        </button>
      </div>
    </aside>
  );
}

function NavSectionBlock({
  section,
  collapsed,
  currentPath,
  compteurs,
  compteursEnvoi,
  feu,
  identite,
  ouverte,
  tactile = false,
  onBasculer,
}: {
  section: NavSection;
  collapsed: boolean;
  currentPath: string;
  compteurs: CompteursATraiter | undefined;
  compteursEnvoi: Partial<CompteursEnvoi> | undefined;
  feu: FeuEnvois;
  identite: boolean;
  ouverte: boolean;
  /** Dans le tiroir du téléphone : cibles d'au moins 44 px. */
  tactile?: boolean;
  onBasculer: () => void;
}) {
  // Barre réduite : il n'y a plus de titre sur lequel cliquer, et masquer les
  // icônes ne laisserait rien du tout. On affiche donc tout — l'accordéon n'a
  // de sens que quand les libellés sont là.
  const deplie = collapsed || ouverte || section.sansTitre === true;
  const idListe = `nav-section-${section.id}`;
  // Section repliée : ses pastilles sont cachées avec ses entrées. Le titre
  // porte alors le TOTAL, pour qu'on voie qu'il y a du travail sans déplier.
  const clesCompteur = section.items.flatMap((i) => (i.compteur === undefined ? [] : [i.compteur]));
  const totalReplie = !ouverte && clesCompteur.length > 0 ? totalDesCompteurs(compteurs, clesCompteur) : null;

  return (
    <div className="mb-3 last:mb-0">
      {/*
        D28-012 — ce titre de groupe était un `<h3>`. Six groupes, donc six
        `<h3>` émis AVANT le `<h1>` de la page (`PageHeader.tsx`) : le plan de
        titres du produit commençait par un niveau 3 et la navigation par titres
        rendait la hiérarchie inintelligible.
        On ne se contente pas de retirer les `<h3>` — cela supprimerait six
        points d'ancrage à qui s'en servait. Chaque liste devient un REPÈRE DE
        RÉGION nommé (`<nav aria-label>`) : l'ancrage change de nature, il ne
        disparaît pas.
        `aria-label` plutôt que `aria-labelledby` : barre réduite, le bouton
        porteur du titre n'est pas rendu du tout (`!collapsed` ci-dessous) et un
        `aria-labelledby` pointerait alors vers un identifiant inexistant — une
        région sans nom.
      */}
      {!collapsed && section.sansTitre !== true && (
        <div className="mb-1">
          <button
            type="button"
            onClick={onBasculer}
            aria-expanded={ouverte}
            aria-controls={idListe}
            className={cn(
              'flex w-full items-center gap-1 rounded-md px-2 py-1 text-[13px] font-semibold uppercase tracking-wide transition',
              tactile && 'min-h-[44px]',
              section.produit === 'envoi' ? 'text-teal-300 hover:bg-white/10' : 'text-sidebar-fg-muted hover:bg-white/10 hover:text-white',
            )}
          >
            <ChevronRight
              aria-hidden="true"
              className={cn('h-3 w-3 shrink-0 transition-transform duration-150', ouverte && 'rotate-90')}
            />
            <span className="flex-1 truncate text-left">{section.title}</span>
            <PastilleCompteur nombre={totalReplie} libelle={libelleTotalATraiter} />
          </button>
        </div>
      )}
      <nav aria-label={section.title}>
        <ul id={idListe} className={cn('flex flex-col gap-0.5', !deplie && 'hidden')}>
          {section.items.map((item) => (
            <li key={item.to}>
              <SidebarNavLink
                item={item}
                collapsed={collapsed}
                currentPath={currentPath}
                nombre={
                  item.compteur !== undefined
                    ? compteurs?.[item.compteur]
                    : item.compteurEnvoi !== undefined
                      ? compteursEnvoi?.[item.compteurEnvoi]
                      : undefined
                }
                feu={item.pointDeFeu === true ? feu : undefined}
                identite={identite}
                tactile={tactile}
              />
            </li>
          ))}
        </ul>
      </nav>
    </div>
  );
}

/**
 * Entrée active : '/' et '/collecte' en correspondance EXACTE (« Vue d'ensemble » ne doit pas rester allumée sur
 * `/collecte/passages`, qui a sa propre entrée ; en revanche elle reste allumée sur `/collecte/systemes/*`, qui n'a pas d'entrée) ; les autres : exacte ou sous-chemin.
 */
export function entreeActive(to: string, chemin: string): boolean {
  if (to === '/collecte') return chemin === to || chemin === '/collecte/systemes' || chemin.startsWith('/collecte/systemes/');
  if (to === '/') return chemin === to;
  return chemin === to || chemin.startsWith(`${to}/`);
}

function SidebarNavLink({
  item,
  collapsed,
  currentPath,
  nombre,
  feu,
  identite = false,
  tactile = false,
}: {
  tactile?: boolean;
  item: NavItem;
  collapsed: boolean;
  currentPath: string;
  nombre?: number | null | undefined;
  /** DM0-COQ — le feu des envois, sur l'entrée qui le porte. */
  feu?: FeuEnvois | undefined;
  /** DM0-COQ — Envoi existe : entrée active en fond pâle + barre de 3 px de la couleur du produit. */
  identite?: boolean;
}) {
  // Active = exact match for '/', startsWith for others
  const active = entreeActive(item.to, currentPath);
  const pastille =
    item.compteur !== undefined
      ? LIBELLES_COMPTEUR[item.compteur]
      : item.compteurEnvoi !== undefined
        ? LIBELLES_COMPTEUR_ENVOI[item.compteurEnvoi]
        : null;

  const link = (
    <Link
      to={item.to}
      {...(item.dataTour ? { 'data-tour': item.dataTour } : {})}
      className={cn(
        'group flex items-center gap-2 rounded-lg px-2 py-1.5 text-sm font-medium transition',
        tactile && 'min-h-[44px]',
        active
          ? identite
            ? 'relative bg-produit-pale text-produit-fonce before:absolute before:inset-y-1 before:left-0 before:w-[3px] before:rounded-full before:bg-produit [&_[data-pastille-compteur]]:bg-produit'
            : 'bg-sidebar-active text-white ring-1 ring-white/15'
          : 'text-sidebar-fg hover:bg-white/10 hover:text-white',
        item.locked && 'opacity-60',
        collapsed && 'justify-center px-2',
      )}
      aria-current={active ? 'page' : undefined}
    >
      <span className={cn('relative shrink-0', active ? (identite ? 'text-produit' : 'text-brand-300') : 'text-sidebar-fg-muted')}>
        {item.icon}
        {collapsed && pastille !== null && (
          <PastilleCompteur nombre={nombre} libelle={pastille} enExposant />
        )}
      </span>
      {!collapsed && (
        <>
          <span className="flex-1 truncate">{item.label}</span>
          {feu !== undefined && <PointDeFeu feu={feu} />}
          {pastille !== null && <PastilleCompteur nombre={nombre} libelle={pastille} />}
          {item.locked && (
            <Lock className="h-3 w-3 shrink-0 text-sidebar-fg-muted" aria-label="Bientôt disponible" />
          )}
        </>
      )}
    </Link>
  );

  if (collapsed) {
    return (
      <Tooltip content={item.locked ? `${item.label} (bientôt)` : item.label} side="right">
        {link}
      </Tooltip>
    );
  }
  if (item.locked) {
    return (
      <Tooltip content="Bientôt disponible" side="right">
        {link}
      </Tooltip>
    );
  }
  return link;
}

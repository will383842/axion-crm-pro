/**
 * CRM2-01 — le menu à deux niveaux : barre étroite (niveau 1) + panneau de la rubrique (niveau 2).
 *
 * `MenuDeuxNiveaux` ne fait que dessiner (données et chemin en entrée : testable sans réseau) ;
 * `MenuLateral` lit les droits, les drapeaux, les pastilles et les vues, puis l'alimente.
 *
 * Accessibilité : `nav` nommées, `aria-current="page"` sur l'entrée la plus précise, `aria-expanded` sur les
 * rubriques, Échap ferme le panneau, tout se fait au clavier. La rubrique de la page courante s'ouvre seule.
 */
import { useEffect, useRef, useState, type ReactNode } from 'react';
import { Link, useRouterState } from '@tanstack/react-router';
import { useQuery } from '@tanstack/react-query';
import { BarChart3, Briefcase, CheckSquare, Database, Home, Mail, Megaphone, Newspaper, Plus, Settings, type LucideIcon } from 'lucide-react';
import { cn } from '@/components/ui';
import { PastilleCompteur } from '@/features/a-traiter/PastilleCompteur';
import { LIBELLES_COMPTEUR, avecTotalATraiter, useCompteursATraiter } from '@/features/a-traiter/compteurs';
import { useConsoleFeatures } from '@/features/crm-console/useConsoleFeatures';
import { useEstOwner } from '@/features/propositions/useEstOwner';
import { useMesPermissions } from '@/lib/permissions';
import { PointDeFeu, feuAffiche, useCompteursEnvoi, useEtatEnvois, type FeuAffiche } from '@/features/socle/EtatEnvois';
import { SelecteurProduit } from './SelecteurProduit';
import { WorkspaceSelector } from './WorkspaceSelector';
import { espaceDeLaBarre } from './espaceDeLaBarre';
import { useProduitCourant } from '@/features/socle/produit/useProduitCourant';
import { dernierEspace } from '@/features/socle/produit/dernierePage';
import { useProduitsVisibles } from '@/features/socle/produits/useProduits';
import { CLE_VUES, chargerVues, filtreDeLaVue } from '@/features/companies/vues/vuesSauvegardees';
import { rechercheDepuisFiltre } from '@/features/companies/filtresUrl';
import { useFileLinkedin } from './useDrapeauxMenu';
import { DRAPEAUX_FERMES } from './navigationRegistre';
import { LIBELLES_COMPTEUR_ENVOI } from './navigationEnvoi';
import { CREATIONS_DE_BASE, adresseActive, construireRubriques, creationsVisibles, rubriqueActive, type Creation, type Rubrique } from './navigationDeuxNiveaux';

const ICONES: Record<string, LucideIcon> = {
  accueil: Home, 'a-faire': CheckSquare, 'ma-base': Database, affaires: Briefcase, emails: Mail,
  presse: Newspaper, collecte: Megaphone, rapports: BarChart3, reglages: Settings,
};

export interface VueMenu {
  id: number;
  nom: string;
  to: string;
  search: Record<string, unknown>;
}

export interface MenuDeuxNiveauxProps {
  rubriques: Rubrique[];
  chemin: string;
  pastilles: Partial<Record<string, number | null>>;
  vues?: VueMenu[];
  /** Ce que « Créer » propose : des écrans qui existent déjà (jamais la campagne). */
  creations?: Creation[];
  feu?: FeuAffiche;
  /** Le bouton « Tout arrêter » existant, posé en bas du panneau E-mails. */
  blocEnvois?: ReactNode;
  /** Espace de travail et sélecteur de produit, posés en haut de la barre étroite. */
  haut?: ReactNode;
  /** Tiroir du téléphone : le menu suit la largeur du panneau au lieu de ses 296 px fixes (D30-005). */
  pleineLargeur?: boolean;
}

/** Barre corail de 3 px à gauche de l'entrée active (posée à l'extérieur du bouton dans la barre étroite, où le libellé touche le bord). */
const BARRE_ACTIVE = 'before:absolute before:inset-y-1.5 before:w-[3px] before:rounded-full before:bg-brand-400';

const libelleTotal = (n: number) => `${n} à traiter`;
const somme = (...n: Array<number | null | undefined>) => n.reduce<number>((t, v) => t + (typeof v === 'number' ? v : 0), 0);

export function MenuDeuxNiveaux({ rubriques, chemin, pastilles, vues = [], creations = CREATIONS_DE_BASE, feu, blocEnvois, haut, pleineLargeur = false }: MenuDeuxNiveauxProps) {
  // Choix manuel valable pour UNE page : changer de page rend la main à l'URL.
  const [choix, setChoix] = useState<{ chemin: string; id: string | null } | null>(null);
  const [creerOuvert, setCreerOuvert] = useState(false);
  const creer = useRef<HTMLDivElement>(null);
  useEffect(() => {
    if (!creerOuvert) return undefined;
    const ailleurs = (e: PointerEvent) => { if (!creer.current?.contains(e.target as Node)) setCreerOuvert(false); };
    document.addEventListener('pointerdown', ailleurs);
    return () => { document.removeEventListener('pointerdown', ailleurs); };
  }, [creerOuvert]);
  const delUrl = rubriqueActive(rubriques, chemin);
  const ouverte = choix?.chemin === chemin ? choix.id : delUrl;
  const rubrique = rubriques.find((r) => r.id === ouverte && r.entrees.length > 0);
  const active = adresseActive(rubriques, chemin);
  const totalRubrique = (r: Rubrique) =>
    r.id === 'a-faire' ? pastilles['a_traiter'] : r.id === 'emails' ? somme(pastilles['reponses_a_traiter'], pastilles['alertes_ouvertes']) : null;

  return (
    <div
      className={cn('flex bg-sidebar text-sidebar-fg', pleineLargeur ? 'h-screen w-full min-w-0' : 'h-screen shrink-0')}
      onKeyDown={(e) => {
        if (e.key === 'Escape') {
          setChoix({ chemin, id: null });
          setCreerOuvert(false);
        }
      }}
    >
      <nav aria-label="Navigation principale" className="flex w-[72px] shrink-0 flex-col items-stretch gap-1 border-r border-sidebar-border px-1.5 py-3">
        {haut}
        <div ref={creer} className="relative mb-2">
          <button
            type="button"
            aria-haspopup="menu"
            aria-expanded={creerOuvert}
            onClick={() => setCreerOuvert((o) => !o)}
            className="flex w-full items-center justify-center gap-1 rounded-lg bg-brand-600 px-1 py-2 text-xs font-semibold text-white hover:bg-brand-700 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-white/60"
          >
            <Plus className="h-4 w-4" aria-hidden />
            Créer
          </button>
          {creerOuvert && (
            <ul role="menu" aria-label="Créer" className="absolute left-full top-0 z-30 ml-2 w-48 rounded-lg bg-white p-1 text-sm text-slate-800 shadow-lg ring-1 ring-black/10">
              {creations.map((c) => (
                <li key={c.to} role="none">
                  <Link to={c.to} search={c.recherche as never} role="menuitem" onClick={() => setCreerOuvert(false)} className="block rounded-md px-3 py-2 hover:bg-slate-100">
                    {c.label}
                  </Link>
                </li>
              ))}
            </ul>
          )}
        </div>
        <ul className="flex flex-col gap-1">
          {rubriques.map((r) => {
            const Icone = ICONES[r.id] ?? Home;
            const estActive = r.id === delUrl;
            const classes = cn(
              'relative flex w-full flex-col items-center gap-0.5 rounded-lg px-1 py-2 text-xs font-medium leading-tight transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-white/60',
              pleineLargeur && 'min-h-[44px]',
              estActive ? cn(BARRE_ACTIVE, 'before:-left-1 bg-sidebar-active text-white ring-1 ring-white/15') : 'text-sidebar-fg hover:bg-white/10 hover:text-white',
            );
            const contenu = (
              <>
                <Icone className="h-5 w-5" aria-hidden />
                <span className="text-center">{r.label}</span>
                <PastilleCompteur nombre={totalRubrique(r)} libelle={libelleTotal} enExposant />
              </>
            );
            return (
              <li key={r.id} data-niveau1={r.id}>
                {r.to ? (
                  <Link to={r.to} className={classes} aria-current={active === r.to ? 'page' : undefined}>
                    {contenu}
                  </Link>
                ) : (
                  <button
                    type="button"
                    className={classes}
                    aria-expanded={ouverte === r.id}
                    aria-controls={`menu-niveau2-${r.id}`}
                    onClick={() => setChoix({ chemin, id: ouverte === r.id ? null : r.id })}
                  >
                    {contenu}
                  </button>
                )}
              </li>
            );
          })}
        </ul>
      </nav>

      {rubrique && (
        <nav id={`menu-niveau2-${rubrique.id}`} aria-label={rubrique.label} className={cn('flex flex-col border-r border-sidebar-border px-2 py-3', pleineLargeur ? 'min-w-0 flex-1' : 'w-56 shrink-0')}>
          {/* Pas un titre : le menu est rendu avant le `h1` de la page. Le nom est porté par `nav aria-label`. */}
          <p className="px-2 pb-2 text-sm font-semibold text-white">{rubrique.label}</p>
          <ul className="flex flex-col gap-0.5">
            {rubrique.entrees.map((e) => {
              const estActive = active === e.to;
              const pastille = e.compteur
                ? { n: pastilles[e.compteur], f: LIBELLES_COMPTEUR[e.compteur] }
                : e.compteurEnvoi
                  ? { n: pastilles[e.compteurEnvoi], f: LIBELLES_COMPTEUR_ENVOI[e.compteurEnvoi] }
                  : null;
              return (
                <li key={e.to}>
                  <Link
                    to={e.to}
                    aria-current={estActive ? 'page' : undefined}
                    className={cn(
                      'relative flex items-center gap-2 rounded-lg px-2 py-1.5 text-sm font-medium transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-white/60',
                      pleineLargeur && 'min-h-[44px]',
                      estActive ? cn(BARRE_ACTIVE, 'before:left-0 bg-sidebar-active text-white ring-1 ring-white/15') : 'text-sidebar-fg hover:bg-white/10 hover:text-white',
                    )}
                  >
                    <span className="flex-1 truncate">{e.label}</span>
                    {pastille && <PastilleCompteur nombre={pastille.n} libelle={pastille.f} />}
                  </Link>
                </li>
              );
            })}
          </ul>
          {rubrique.id === 'ma-base' && vues.length > 0 && (
            <section aria-labelledby="menu-mes-vues" className="mt-4">
              <p id="menu-mes-vues" className="px-2 pb-1 text-xs font-semibold uppercase tracking-wide text-sidebar-fg-muted">Mes vues</p>
              <ul className="flex flex-col gap-0.5">
                {vues.map((v) => (
                  <li key={v.id}>
                    <Link
                      to={v.to}
                      search={v.search}
                      className={cn('block truncate rounded-lg px-2 py-1.5 text-sm text-sidebar-fg hover:bg-white/10 hover:text-white', pleineLargeur && 'flex min-h-[44px] items-center')}
                    >
                      {v.nom}
                    </Link>
                  </li>
                ))}
              </ul>
            </section>
          )}
          {rubrique.id === 'emails' && (
            <div data-testid="bloc-etat-envois" className="mt-auto flex flex-col gap-2 border-t border-sidebar-border pt-3">
              {/* Un voyant, pas un second lien : « Santé des envois » est déjà dans la liste au-dessus. */}
              <p className="flex items-center gap-2 px-2 py-1.5 text-sm text-sidebar-fg">
                {feu && <PointDeFeu feu={feu} />}
                <span>État des envois</span>
              </p>
              {blocEnvois}
            </div>
          )}
        </nav>
      )}
    </div>
  );
}

/** Le menu branché sur l'application : droits, drapeaux, pastilles, vues enregistrées. */
export function MenuLateral({ pleineLargeur = false }: { pleineLargeur?: boolean } = {}) {
  const produitCourant = useProduitCourant();
  const chemin = useRouterState({ select: (s) => s.location.pathname });
  const features = useConsoleFeatures();
  const owner = useEstOwner();
  const { permissions } = useMesPermissions();
  const visibles = useProduitsVisibles();
  const linkedin = useFileLinkedin();
  const { data: compteursLus } = useCompteursATraiter(features.console_v2);
  const { data: compteursEnvoi } = useCompteursEnvoi(visibles.envoi);
  const { data: etat } = useEtatEnvois(visibles.envoi);
  const { data: vuesLues } = useQuery({ queryKey: CLE_VUES, queryFn: chargerVues, retry: false, staleTime: 60_000 });

  const rubriques = construireRubriques(
    { ...DRAPEAUX_FERMES, console_v2: features.console_v2, vivier: features.universes?.vivier === true, owner, linkedin, envoi: visibles.envoi, apporteurs_reseau: features.universes?.apporteurs === true, a_valider: features.lectures?.a_valider === true },
    permissions,
  );
  const vues: VueMenu[] = (vuesLues ?? []).map((v) => ({ id: v.id, nom: v.name, to: '/companies', search: rechercheDepuisFiltre(filtreDeLaVue(v)) }));
  const espace = espaceDeLaBarre(produitCourant, visibles, dernierEspace());
  const haut = (
    <div className="mb-2 flex flex-col items-center gap-1 border-b border-sidebar-border pb-2">
      <WorkspaceSelector reduit />
      {visibles.crm && visibles.envoi ? <SelecteurProduit espace={espace} reduit tactile={pleineLargeur} /> : null}
    </div>
  );
  return (
    <MenuDeuxNiveaux
      haut={haut}
      pleineLargeur={pleineLargeur}
      rubriques={rubriques}
      creations={creationsVisibles(rubriques, permissions)}
      chemin={chemin}
      pastilles={{ ...(avecTotalATraiter(compteursLus) ?? {}), ...(compteursEnvoi ?? {}) }}
      vues={vues}
      feu={feuAffiche(etat)}
    />
  );
}

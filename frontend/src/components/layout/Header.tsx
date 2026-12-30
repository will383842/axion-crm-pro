/**
 * Header sticky — Axion CRM Pro 2026
 *
 * Layout : [hamburger mobile] Titre de la page | [Search] [Bell] [UserMenu] [Nouvelle campagne]
 *
 * CRM2-01 — en-tête minimal : le titre de la page à gauche, et à droite UN SEUL bouton « Nouvelle campagne »,
 * la seule porte de création de campagne de l'interface. « Tout arrêter » et le feu des envois restent
 * visibles en PERMANENCE dans l'en-tête dès que l'espace Envoi est visible (depuis le CRM aussi), sur toute page et sur mobile (commande de sécurité :
 * jamais cachée derrière un panneau).
 *
 * Important :
 *  - `data-tour="global-search"` préservé (onboarding Joyride).
 *  - GlobalSearch réutilisé tel quel. Plus de sélecteur de thème (lot 2 UX).
 */
import { Link, useRouterState } from '@tanstack/react-router';
import { Menu, Plus, Search as SearchIcon } from 'lucide-react';
import { GlobalSearch, IconButton, SiDroit } from '@/components/ui';
import { useNomDuSysteme } from '@/features/collecte/useCollecte';
import { libelleDeChemin } from './AutoBreadcrumbs';
import { NotificationsBell } from './NotificationsBell';
import { UserMenu } from './UserMenu';
import { useProduitCourant } from '@/features/socle/produit/useProduitCourant';
import { useProduitsVisibles } from '@/features/socle/produits/useProduits';
import { FeuDesEnvois } from '@/features/socle/EtatEnvois';
import { ToutArreter, montrerToutArreter } from '@/features/socle/ToutArreter';

export interface HeaderProps {
  onOpenMobileSidebar: () => void;
  onOpenMobileSearch: () => void;
}

export function Header({ onOpenMobileSidebar, onOpenMobileSearch }: HeaderProps) {
  const produit = useProduitCourant();
  const visibles = useProduitsVisibles();
  const chemin = useRouterState({ select: (s) => s.location.pathname });
  const systeme = useNomDuSysteme(chemin);
  const titre = systeme ?? libelleDeChemin(chemin);
  return (
    <header
      // Bleu profond, comme la barre latérale : navigation et repères se lisent
      // d'un bloc, le contenu reste la seule zone claire de l'écran.
      className="sticky top-0 z-20 flex items-center gap-2 border-b border-sidebar-border bg-sidebar px-4 py-2.5 md:px-6"
      role="banner"
    >
      {/* DM0-COQ (ADR-13 § 3) — bande de 4 px de la couleur du produit, posée
          seulement quand Envoi existe. */}
      {visibles.envoi ? (
        <span aria-hidden data-bande-produit className="pointer-events-none absolute inset-x-0 top-0 h-1 bg-produit-bandeau" />
      ) : null}
      {/* Mobile : bouton « Menu » (icône + mot : un mot se comprend mieux qu'un trait), cible tactile de 44 px. */}
      <button
        type="button"
        onClick={onOpenMobileSidebar}
        data-bouton-menu
        className="inline-flex min-h-[44px] min-w-[44px] items-center justify-center gap-2 rounded-lg px-3 text-sm font-medium text-sidebar-fg hover:bg-white/10 hover:text-white focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-white/60 lg:hidden"
      >
        <Menu className="h-4 w-4" aria-hidden />
        <span>Menu</span>
      </button>

      {/* Titre de la page courante (le fil d'Ariane complet n'est plus affiché ici). */}
      {/* Sous 1280 px, en dessous de 5 rem de large le titre est masqué plutôt que réduit à une lettre. */}
      <div className="@container min-w-0 flex-1">
        <p data-titre-page className="truncate text-sm font-semibold text-white max-xl:invisible max-xl:@min-[5rem]:visible">
          {titre}
        </p>
      </div>

      {/* Recherche desktop */}
      <div data-tour="global-search" className="hidden flex-1 max-w-md md:block">
        <GlobalSearch />
      </div>

      {/* Recherche mobile (icône) — réutilise quand même le data-tour pour le tour */}
      <div className="md:hidden" data-tour="global-search-mobile">
        <IconButton
          label="Rechercher"
          onClick={onOpenMobileSearch}
          variant="ghost"
          size="sm"
          className="!text-sidebar-fg hover:bg-white/10 hover:!text-white"
        >
          <SearchIcon className="h-4 w-4" />
        </IconButton>
      </div>

      {/*
        Notifications — D24-002.
        Cet emplacement portait un `IconButton` SANS `onClick` : le clic
        reussissait et rien ne s'ouvrait, alors que `GET /notifications` etait
        deja reel cote serveur. Tout le comportement (panneau, compteur de
        non-lues, etats d'echec, aveu sur le marquage non implemente) vit
        desormais dans `NotificationsBell`.
      */}
      {montrerToutArreter(produit, visibles.envoi) ? (
        <>
          <FeuDesEnvois />
          <ToutArreter />
        </>
      ) : null}

      <NotificationsBell />

      {/* Lot 2 UX — le sélecteur clair/sombre est RETIRÉ : pas de mode sombre
          sur la console (décision permanente). Voir `src/lib/theme.ts`. */}

      {/* User menu */}
      <UserMenu />

      {/* Seule porte de création de campagne (la route n'existe que si l'espace Envoi est visible) ; masquée sans le droit d'en créer. */}
      {visibles.envoi ? (
        <SiDroit droit="gererEspace">
          <Link
            to="/envoi/campagnes/nouvelle"
            className="inline-flex min-h-[44px] shrink-0 items-center gap-1.5 max-sm:min-w-[44px] max-sm:justify-center sm:min-h-[36px] rounded-lg bg-brand-600 px-3 text-sm font-semibold text-white transition hover:bg-brand-700 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-white/60"
          >
            <Plus className="h-4 w-4" aria-hidden />
            <span className="max-sm:sr-only">Nouvelle campagne</span>
          </Link>
        </SiDroit>
      ) : null}
    </header>
  );
}

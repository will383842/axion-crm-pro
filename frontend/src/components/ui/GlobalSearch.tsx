import { useEffect, useLayoutEffect, useRef, useState, useCallback } from 'react';
import { Command } from 'cmdk';
import { useNavigate } from '@tanstack/react-router';
import { useQuery } from '@tanstack/react-query';
import { api } from '@/lib/api';
import { nomEtiquette } from '@/lib/etiquettes';
import { useAntiRebond } from '@/hooks/useAntiRebond';
import { usePiegeFocus } from './useFocusTrap';
import { Search as IconeRecherche, CornerDownLeft } from 'lucide-react';
import { useDrapeauxMenu } from '@/components/layout/useDrapeauxMenu';
import { filtrerPages, pagesDeRecherche, pagesEnvoi, pagesFrequentes, type PageRecherche } from '@/components/layout/recherchePages';
import { P, useMesPermissions } from '@/lib/permissions';
import { libelleRaccourciRecherche } from '@/lib/raccourci';
// DM0-COQ — les actions des lots (`src/features/**/commandes.ts`), marquées par produit.
import { commandesDuRegistre, filtrerCommandes, type CommandeRecherche } from '@/features/socle/commandes/registre';
import { useConsoleFeatures } from '@/features/crm-console/useConsoleFeatures';
import { useProduitsVisibles } from '@/features/socle/produits/useProduits';
import { LIBELLE_ETAPE, type Etape } from '@/features/apporteurs/types';
import { MARQUE_DU_PRODUIT } from '@/features/socle/produit/useProduitCourant';

interface SearchResults {
  companies: { id: number; siren: string; denomination?: string|null }[];
  contacts: { id: number; first_name?: string|null; last_name: string; email?: string|null; phone?: string|null; person_key?: string|null; company_id: number }[];
  /** F3 — personnes de l'écran Journalistes et médias : nom seulement, jamais de coordonnée. */
  journalistes?: { id: number; first_name?: string | null; last_name?: string | null; media?: string | null }[];
  medias?: { id: number; name: string }[];
  tags: { id: number; slug: string; name: string }[];
  /** V2-59 — prospects apporteurs d'affaires (le téléphone n'existe que pour contacts.view_pii). */
  prospects_apporteurs?: { id: string; nom: string; url?: string | null; telephone?: string | null }[];
  /** V2-59 — apporteurs : référence et étape seulement (vide si le drapeau est fermé). */
  apporteurs?: { id: string; reference_externe: string; etape?: Etape }[];
  /** Pourquoi aucune entreprise n'a été cherchée par son nom (« SARL » seul, mot trop court). */
  indice_entreprises?: 'mots_vides' | 'trop_court' | 'siren_inconnu' | null;
}

/** La phrase à afficher quand le serveur n'a pas cherché d'entreprise par son nom. */
function conseilEntreprises(indice: SearchResults['indice_entreprises']): string | null {
  if (indice === 'mots_vides') return 'Ajoutez un mot du nom de l’entreprise : « SARL » seul ne suffit pas.';
  if (indice === 'trop_court') return 'Pour une entreprise, tapez au moins 3 lettres de son nom.';
  if (indice === 'siren_inconnu') return 'Aucune entreprise ne commence par ce numéro de SIREN.';
  return null;
}

/**
 * `ecouteRaccourci` : UNE SEULE instance écoute Ctrl+K / ⌘K (celle de l'en-tête). La copie ouverte dans la fenêtre du
 * téléphone passe `false` : deux écouteurs ouvriraient puis refermeraient la recherche d'un seul appui.
 */
export function GlobalSearch({ ecouteRaccourci = true }: { ecouteRaccourci?: boolean } = {}) {
  const [open, setOpen] = useState(false);
  const [search, setSearch] = useState('');
  const navigate = useNavigate();
  const raccourci = libelleRaccourciRecherche();

  // Cmd+K / Ctrl+K. `useLayoutEffect` : dès que le bouton se voit, le raccourci répond (un effet simple s'installe après l'affichage).
  useLayoutEffect(() => {
    if (!ecouteRaccourci) return;
    const down = (e: KeyboardEvent) => {
      if ((e.metaKey || e.ctrlKey) && e.key.toLowerCase() === 'k') {
        // Sous 768 px la recherche de l'en-tête est cachée : le raccourci n'existe pas (le bouton Rechercher sert).
        if (typeof window.matchMedia === 'function' && !window.matchMedia('(min-width: 768px)').matches) return;
        e.preventDefault();
        setOpen((o) => !o);
      }
      if (e.key === 'Escape') setOpen(false);
    };
    document.addEventListener('keydown', down);
    return () => document.removeEventListener('keydown', down);
  }, [ecouteRaccourci]);

  // G42-010 — la palette Cmd+K interrogeait `/search` a CHAQUE touche des la
  // deuxieme lettre. C'est le pire des huit sites : la palette est concue pour
  // qu'on y tape vite, et `/search` interroge TROIS tables (entreprises,
  // contacts, tags) en une requete.
  //
  // Mesure du 2026-08-20 sur `/companies`, meme cablage (voir
  // `tests/perf/recherche-anti-rebond.test.tsx`) : 11 caracteres tapes
  // lancaient 11 requetes. Apres : 1.
  //
  // ⚠️ Le champ garde `search` : les lettres s'affichent sans attendre, et le
  // message « Aucun resultat pour « … » » cite bien ce que l'operateur a tape.
  const rechercheDifferee = useAntiRebond(search);

  const { data: trouves } = useQuery({
    queryKey: ['global-search', rechercheDifferee],
    queryFn: async () => {
      if (rechercheDifferee.length < 2) return { companies: [], contacts: [], tags: [], prospects_apporteurs: [], apporteurs: [] };
      return (await api.get<SearchResults>(`/search?q=${encodeURIComponent(rechercheDifferee)}`)).data;
    },
    enabled: open && rechercheDifferee.length >= 2,
    staleTime: 30_000,
  });

  // DM0-COQ — les commandes du registre, filtrées sur ce qui est tapé et sur
  // les produits visibles (une commande d'Envoi n'existe pas sans Envoi).
  const visibles = useProduitsVisibles();
  // V1-29 — les PAGES, générées du registre du menu : mêmes drapeaux, mêmes droits. Sans l'ouverture, rien n'est calculé.
  const { drapeaux, permissions } = useDrapeauxMenu(open);
  const { a: aLeDroit, refuse } = useMesPermissions();
  const voirCoordonnees = aLeDroit(P.voirCoordonnees);
  const data = !visibles.crm && visibles.envoi ? undefined : trouves;
  const features = useConsoleFeatures();
  // Sans CRM, ni ses pages ni ses fiches : y aller renverrait aux campagnes sans rien dire.
  const sansCrm = !visibles.crm && visibles.envoi;
  const toutesLesPages = !open ? [] : sansCrm ? pagesEnvoi(features, permissions) : pagesDeRecherche(drapeaux, permissions);
  const pages: PageRecherche[] = search.trim() === '' ? pagesFrequentes(toutesLesPages) : filtrerPages(toutesLesPages, search);
  const titrePages = search.trim() === '' ? 'Pages fréquentes' : 'Pages';

  /** Une famille au moins, hors entreprises, a trouvé quelque chose. */
  const autresTrouves = Boolean(data?.contacts?.length || data?.journalistes?.length || data?.medias?.length || data?.tags?.length || data?.prospects_apporteurs?.length || data?.apporteurs?.length);

  const commandes = search.length >= 2 ? filtrerCommandes(commandesDuRegistre(), search, visibles, refuse) : [];

  const close = useCallback(() => {
    setOpen(false);
    setSearch('');
  }, []);

  /**
   * D28-003 — le déclencheur DISPARAÎT pendant l'ouverture (ce composant rend
   * soit le bouton, soit le dialogue, jamais les deux). Le nœud DOM mémorisé
   * par le piège n'existe donc plus à la fermeture, et `focus()` sur un nœud
   * détaché ne fait rien : c'est ainsi que l'agent 28 mesurait un retour du
   * focus sur `BUTTON "Importer"`, un bouton au hasard de la page.
   *
   * On ne restructure PAS le rendu pour garder le bouton monté (cela le
   * laisserait visible sous le voile, changement visuel non demandé) : on
   * signale la disparition, et le bouton reconstruit se reprend le focus.
   */
  const refDeclencheur = useRef<HTMLButtonElement | null>(null);
  const [aRendreLeFocus, setARendreLeFocus] = useState(false);
  const refDialogue = usePiegeFocus<HTMLDivElement>(open, {
    surDeclencheurDisparu: () => setARendreLeFocus(true),
  });

  useEffect(() => {
    if (!aRendreLeFocus) return;
    refDeclencheur.current?.focus();
    setARendreLeFocus(false);
  }, [aRendreLeFocus]);

  if (!open) {
    return (
      <button
        ref={refDeclencheur}
        onClick={() => setOpen(true)}
        className="inline-flex items-center gap-2 rounded-md border border-slate-300 bg-white px-3 py-1.5 text-sm text-slate-500 hover:border-slate-400 dark:border-slate-600 dark:bg-slate-800"
        aria-label="Recherche globale"
      >
        <IconeRecherche className="h-4 w-4" aria-hidden />
        <span>Rechercher</span>
        <kbd className="ml-2 hidden rounded bg-slate-100 px-1.5 py-0.5 text-xs font-mono text-slate-600 md:inline dark:bg-slate-700">{raccourci}</kbd>
      </button>
    );
  }

  return (
    <div
      ref={refDialogue}
      className="fixed inset-0 z-50 flex items-start justify-center bg-slate-900/50 p-4 pt-24"
      onClick={close}
      role="dialog"
      aria-modal="true"
      aria-label="Recherche globale"
    >
      <div className="w-full max-w-xl rounded-xl bg-white shadow-2xl dark:bg-slate-800" onClick={(e) => e.stopPropagation()}>
        <Command className="rounded-xl" shouldFilter={false}>
          <div className="flex items-center border-b border-slate-200 px-4 dark:border-slate-700">
            <IconeRecherche className="mr-2 h-4 w-4 text-slate-500" aria-hidden />
            <Command.Input
              autoFocus
              value={search}
              onValueChange={setSearch}
              placeholder="Chercher une page, une entreprise ou un contact"
              className="flex-1 bg-transparent py-3 text-sm outline-none placeholder:text-slate-500"
            />
            <kbd className="rounded bg-slate-100 px-1.5 py-0.5 text-xs text-slate-500 dark:bg-slate-700">Échap</kbd>
          </div>

          <Command.List className="max-h-96 overflow-y-auto p-2">
            {search.length === 1 && pages.length === 0 && (
              <Command.Empty className="py-8 text-center text-sm text-slate-500">
                Saisissez au moins 2 caractères.
              </Command.Empty>
            )}

            {pages.length > 0 && (
              <Command.Group heading={titrePages} className="mt-1 text-xs uppercase text-slate-500">
                {pages.map((pg) => (
                  <Command.Item
                    key={pg.id}
                    value={`page-${pg.id}`}
                    onSelect={() => { void navigate({ to: pg.to }); close(); }}
                    className="flex cursor-pointer items-center justify-between gap-2 rounded-md px-3 py-2 text-sm normal-case aria-selected:bg-slate-100 dark:aria-selected:bg-slate-700"
                  >
                    <span>{pg.libelle}</span>
                    <span className="flex items-center gap-1 text-xs text-slate-500">
                      {pg.section}
                      <CornerDownLeft className="h-3 w-3" aria-hidden />
                    </span>
                  </Command.Item>
                ))}
              </Command.Group>
            )}

            {search.length >= 2 && pages.length === 0 && commandes.length === 0 && !data?.companies?.length && !autresTrouves && (
              <Command.Empty className="py-8 text-center text-sm text-slate-500">
                Aucun résultat pour « {search} ».
                {conseilEntreprises(data?.indice_entreprises) !== null && (
                  <span className="mt-1 block text-sm text-slate-600">{conseilEntreprises(data?.indice_entreprises)}</span>
                )}
              </Command.Empty>
            )}

            {search.length >= 2 && !data?.companies?.length && autresTrouves && conseilEntreprises(data?.indice_entreprises) !== null && (
              <div role="note" className="px-3 py-1 text-sm text-slate-600">
                {conseilEntreprises(data?.indice_entreprises)}
              </div>
            )}

            {commandes.length > 0 && (
              <Command.Group heading="Actions" className="mt-1 text-xs uppercase text-slate-500">
                {commandes.map((c: CommandeRecherche) => (
                  <Command.Item
                    key={c.id}
                    value={`cmd-${c.id}`}
                    onSelect={() => {
                      if (c.aller !== undefined) void navigate({ to: c.aller });
                      else c.agir?.();
                      close();
                    }}
                    className="flex cursor-pointer items-center justify-between gap-2 rounded-md px-3 py-2 text-sm normal-case aria-selected:bg-slate-100"
                  >
                    <span>{c.libelle}</span>
                    {/* Marque de produit : carrée, comme dans la cloche (ADR-13 § 7). */}
                    <span
                      data-marque-produit
                      data-produit={c.produit}
                      className="inline-flex h-5 shrink-0 items-center rounded-sm bg-produit-bandeau px-1.5 text-xs font-semibold text-produit-sur-bandeau"
                    >
                      {MARQUE_DU_PRODUIT[c.produit]}
                    </span>
                  </Command.Item>
                ))}
              </Command.Group>
            )}

            {data?.companies && data.companies.length > 0 && (
              <Command.Group heading="Entreprises" className="mt-1 text-xs uppercase text-slate-500">
                {data.companies.map((c) => (
                  <Command.Item
                    key={c.id}
                    value={`co-${c.id}`}
                    onSelect={() => { navigate({ to: '/companies/$companyId', params: { companyId: String(c.id) } }); close(); }}
                    className="flex cursor-pointer items-center justify-between rounded-md px-3 py-2 text-sm aria-selected:bg-slate-100 dark:aria-selected:bg-slate-700"
                  >
                    <span>{c.denomination ?? c.siren}</span>
                    <span className="font-mono text-xs text-slate-500">{c.siren}</span>
                  </Command.Item>
                ))}
              </Command.Group>
            )}

            {data?.contacts && data.contacts.length > 0 && (
              <Command.Group heading="Contacts" className="mt-2 text-xs uppercase text-slate-500">
                {data.contacts.map((c) => (
                  <Command.Item
                    key={c.id}
                    value={`ct-${c.id}`}
                    onSelect={() => {
                      // Fiche personne quand on connaît sa clé, sinon fiche de son entreprise.
                      if (c.person_key) void navigate({ to: '/console/personnes/$personKey', params: { personKey: c.person_key } });
                      else void navigate({ to: '/companies/$companyId', params: { companyId: String(c.company_id) } });
                      close();
                    }}
                    className="flex cursor-pointer items-center justify-between rounded-md px-3 py-2 text-sm aria-selected:bg-slate-100 dark:aria-selected:bg-slate-700"
                  >
                    <span>{[c.first_name, c.last_name].filter(Boolean).join(' ')}</span>
                    {/* Sans le droit contacts.view_pii : ni e-mail ni téléphone, quoi que le serveur envoie. */}
                    {voirCoordonnees && (
                      <span className="text-xs text-slate-500">{[c.email, c.phone].filter(Boolean).join(' · ') || '—'}</span>
                    )}
                  </Command.Item>
                ))}
              </Command.Group>
            )}

            {data?.journalistes && data.journalistes.length > 0 && (
              <Command.Group heading="Journalistes" className="mt-2 text-xs uppercase text-slate-500">
                {data.journalistes.map((j) => (
                  <Command.Item
                    key={j.id}
                    value={`jo-${j.id}`}
                    onSelect={() => { void navigate({ to: '/journalists/$journalistId', params: { journalistId: String(j.id) } }); close(); }}
                    className="flex cursor-pointer items-center justify-between gap-2 rounded-md px-3 py-2 text-sm aria-selected:bg-slate-100 dark:aria-selected:bg-slate-700"
                  >
                    <span>{[j.first_name, j.last_name].filter(Boolean).join(' ')}</span>
                    {j.media && <span className="text-xs text-slate-500">{j.media}</span>}
                  </Command.Item>
                ))}
              </Command.Group>
            )}

            {data?.medias && data.medias.length > 0 && (
              <Command.Group heading="Médias" className="mt-2 text-xs uppercase text-slate-500">
                {data.medias.map((m) => (
                  <Command.Item
                    key={m.id}
                    value={`me-${m.id}`}
                    onSelect={() => { void navigate({ to: '/media/$mediaId', params: { mediaId: String(m.id) } }); close(); }}
                    className="flex cursor-pointer items-center justify-between rounded-md px-3 py-2 text-sm aria-selected:bg-slate-100 dark:aria-selected:bg-slate-700"
                  >
                    <span>{m.name}</span>
                  </Command.Item>
                ))}
              </Command.Group>
            )}

            {data?.prospects_apporteurs && data.prospects_apporteurs.length > 0 && (
              <Command.Group heading="Prospects apporteurs d’affaires" className="mt-2 text-xs uppercase text-slate-500">
                {data.prospects_apporteurs.map((p) => (
                  <Command.Item
                    key={p.id}
                    value={`pa-${p.id}`}
                    onSelect={() => { void navigate({ to: '/prospects-apporteurs' }); close(); }}
                    className="flex cursor-pointer items-center justify-between rounded-md px-3 py-2 text-sm aria-selected:bg-slate-100 dark:aria-selected:bg-slate-700"
                  >
                    <span>{p.nom}</span>
                    {/* Sans le droit contacts.view_pii : aucun téléphone, quoi que le serveur envoie. */}
                    {voirCoordonnees && p.telephone && <span className="text-xs text-slate-500">{p.telephone}</span>}
                  </Command.Item>
                ))}
              </Command.Group>
            )}

            {data?.apporteurs && data.apporteurs.length > 0 && (
              <Command.Group heading="Apporteurs" className="mt-2 text-xs uppercase text-slate-500">
                {data.apporteurs.map((a) => (
                  <Command.Item
                    key={a.id}
                    value={`ap-${a.id}`}
                    onSelect={() => { void navigate({ to: '/apporteurs/$apporteurId', params: { apporteurId: a.id } }); close(); }}
                    className="flex cursor-pointer items-center justify-between rounded-md px-3 py-2 text-sm aria-selected:bg-slate-100 dark:aria-selected:bg-slate-700"
                  >
                    <span className="font-mono">{a.reference_externe}</span>
                    {a.etape && <span className="text-xs text-slate-500">{LIBELLE_ETAPE[a.etape]}</span>}
                  </Command.Item>
                ))}
              </Command.Group>
            )}

            {data?.tags && data.tags.length > 0 && (
              <Command.Group heading="Étiquettes" className="mt-2 text-xs uppercase text-slate-500">
                {data.tags.map((t) => (
                  <Command.Item
                    key={t.id}
                    value={`tg-${t.id}`}
                    onSelect={() => close()}
                    className="cursor-pointer rounded-md px-3 py-2 text-sm aria-selected:bg-slate-100"
                  >
                    {nomEtiquette(t.slug, t.name)}
                  </Command.Item>
                ))}
              </Command.Group>
            )}
          </Command.List>

          <div className="flex items-center justify-between border-t border-slate-200 px-3 py-2 text-xs text-slate-500 dark:border-slate-700">
            <span className="hidden md:inline">{raccourci} pour ouvrir / fermer</span>
            <span>↑↓ naviguer · ↵ ouvrir</span>
          </div>
        </Command>
      </div>
    </div>
  );
}

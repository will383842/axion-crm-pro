import { Link } from '@tanstack/react-router';
import { Avatar, DropdownMenu, IconButton, QualityBadge, SizeCategoryBadge, cn } from '@/components/ui';
import { effectifLabel } from '../effectif';
import { libelleActivite } from '@/lib/naf-divisions';
import { dateFermeture, libelleFermeture } from '../fermees';
import { CelluleDernierMessage, type DernierMessage } from '@/features/sollicitations/DernierMessage';

export interface CompanyRowData {
  id: number;
  siren: string;
  denomination?: string | null;
  naf?: string | null;
  /** Libellé INSEE de la sous-classe (lot N7), `null` si le code est inconnu. */
  naf_label?: string | null;
  size_category?: string | null;
  effectif_range?: string | null;
  city?: string | null;
  postcode?: string | null;
  department_code?: string | null;
  quality_score?: number | null;
  priority?: string | null;
  enriched_at?: string | null;
  /** Fermeture INSEE : présente seulement quand les fermées sont affichées. */
  insee_ferme_le?: string | null;
  dernier_message?: DernierMessage | null;
}

export interface CompanyRowProps {
  company: CompanyRowData;
  /** Sélection multiple — absente si l'écran n'en propose pas. */
  selectionnee?: boolean;
  onBasculerSelection?: ((id: number) => void) | undefined;
  onEnrich?: (id: number) => void;
  onExport?: (id: number) => void;
  onDelete?: (id: number) => void;
  className?: string;
  /** Envoi ouvert : la colonne « Dernier message » (grille `COMPANY_ROW_GRID_ENVOI`). */
  avecDernierMessage?: boolean;
  dernierMessageIllisible?: boolean;
  /** Rang de la ligne pour les lecteurs d'écran (`aria-rowindex`, l'en-tête vaut 1). */
  rangAria?: number;
}

// Colonne de sélection EN TÊTE : l'en-tête collant de la liste partage cette
// même grille — la modifier d'un seul côté désaligne tout le tableau.
// Audit UX lot 14 (2026-10-03) : la colonne SIREN a quitté la liste (elle
// reste sur la fiche) et « NAF » est devenue « Activité », en clair.
// DM1-ENT : les pistes souples ont un minimum (`minmax`) pour rester lisibles
// à 360 px (le tableau défile alors dans son cadre) : largeur minimale 874 px.
const GRID = '32px minmax(184px, 2fr) minmax(100px, 1.4fr) 110px 140px minmax(80px, 1.1fr) 100px 36px';

// Colonnes voisines resserrées : le nom de l'entreprise garde sa place avec la colonne en plus.
const GRID_ENVOI = '32px minmax(200px, 2fr) minmax(90px, 1.2fr) 100px 124px minmax(80px, 1fr) 90px minmax(150px, 1.2fr) 36px';

/**
 * Single virtualised row in the companies list.
 * Layout is grid-based so the sticky header in CompaniesListPage stays aligned.
 */
export function CompanyRow({
  company,
  selectionnee = false,
  onBasculerSelection,
  onEnrich,
  onExport,
  onDelete,
  className,
  rangAria,
  avecDernierMessage = false,
  dernierMessageIllisible = false,
}: CompanyRowProps) {
  const c = company;
  const name = c.denomination ?? c.siren;
  // Un code NAF vide (« ») se lit comme une absence : « — », jamais une case blanche.
  const naf = c.naf?.trim() ?? '';
  const fermeeLe = dateFermeture(c.insee_ferme_le);

  return (
    <div
      role="row"
      aria-rowindex={rangAria}
      className={cn(
        'grid items-center gap-3 border-b border-slate-100 px-4 py-2.5 text-sm transition-colors hover:bg-slate-50',
        'dark:border-slate-800 dark:hover:bg-slate-800/60',
        className,
      )}
      // TABLEAU-DEFILABLE: enferme par CompaniesListPage.tsx — D30-002. Le
      // conteneur a defilement ne peut PAS vivre ici : cette ligne est montee
      // en position absolue par le virtualiseur, une par une. C'est la liste
      // qui enferme l'en-tete ET le corps virtualise dans un meme
      // <TableScroll>, faute de quoi ils defileraient separement.
      style={{ gridTemplateColumns: avecDernierMessage ? GRID_ENVOI : GRID }}
    >
      {/* Case de sélection. Rendue même sans gestionnaire (désactivée) : la
          grille est PARTAGÉE avec l'en-tête collant, une colonne qui
          apparaîtrait par intermittence désalignerait le tableau entier. */}
      <div role="cell" className="flex items-center justify-center">
        <input
          type="checkbox"
          checked={selectionnee}
          disabled={onBasculerSelection === undefined}
          onChange={() => onBasculerSelection?.(c.id)}
          aria-label={`Sélectionner ${name}`}
          className="h-4 w-4 rounded border-slate-300 text-brand-600 focus:ring-brand-500 disabled:opacity-30 dark:border-slate-600"
        />
      </div>
      <div role="cell" className="flex min-w-0 items-center gap-3">
        <Avatar name={name} size="sm" />
        <div className="min-w-0">
          {/* La pastille tient sur la ligne du nom : la hauteur de ligne est
              fixe (virtualiseur), une troisième ligne déborderait. */}
          <div className="flex min-w-0 items-center gap-2">
            <Link
              to="/companies/$companyId"
              params={{ companyId: String(c.id) }}
              className="block truncate font-medium text-slate-900 hover:text-brand-700 hover:underline dark:text-white"
            >
              {c.denomination ?? '—'}
            </Link>
            {c.insee_ferme_le ? (
              <span
                className="shrink-0 rounded-full bg-amber-50 px-2 py-0.5 text-xs font-medium text-amber-800 ring-1 ring-amber-200"
                title={libelleFermeture(c.insee_ferme_le) ?? undefined}
              >
                {fermeeLe ? `Fermée le ${fermeeLe}` : 'Fermée'}
              </span>
            ) : null}
          </div>
          <div className="truncate text-xs text-slate-500 dark:text-slate-400">
            {c.city ?? '—'}
            {c.postcode ? <span className="ml-1 text-slate-500">({c.postcode})</span> : null}
            {c.effectif_range && effectifLabel(c.effectif_range) !== '—' ? (
              <span className="ml-2 font-medium text-brand-600 dark:text-brand-400">
                · {effectifLabel(c.effectif_range)}
              </span>
            ) : null}
          </div>
        </div>
      </div>

      {/* Le libellé d'activité en clair (sous-classe si l'API le fournit,
          sinon division) ; le code complet en infobulle. Un code sans libellé
          connu reste affiché tel quel plutôt que vide. */}
      <div
        role="cell"
        className="truncate text-xs text-slate-700 dark:text-slate-300"
        title={naf === '' ? undefined : `Code d’activité : ${naf}`}
      >
        {libelleActivite(c.naf_label, c.naf) ?? (naf === '' ? '—' : naf)}
      </div>

      <div role="cell"><SizeCategoryBadge size={c.size_category} /></div>

      <div role="cell"><QualityBadge score={c.quality_score} /></div>

      <div role="cell" className="truncate text-slate-600 dark:text-slate-400">
        {c.city ? <span>{c.city}</span> : <span className="text-slate-500">—</span>}
        {c.department_code ? <span className="ml-1 text-xs text-slate-500">{c.department_code}</span> : null}
      </div>

      <div role="cell" className="text-xs tabular-nums text-slate-500 dark:text-slate-400">
        {c.enriched_at ? new Date(c.enriched_at).toLocaleDateString('fr-FR') : '—'}
      </div>

      {avecDernierMessage ? (
        <div role="cell" className="min-w-0 text-sm">
          <CelluleDernierMessage message={c.dernier_message} illisible={dernierMessageIllisible} />
        </div>
      ) : null}

      <div role="cell" className="flex justify-end">
        <DropdownMenu
          horsCadre
          align="right"
          trigger={
            <IconButton
              label="Actions"
              size="sm"
              variant="ghost"
              onClick={(e) => e.stopPropagation()}
            >
              <svg viewBox="0 0 20 20" className="h-4 w-4" fill="currentColor" aria-hidden>
                <circle cx="4" cy="10" r="1.5" />
                <circle cx="10" cy="10" r="1.5" />
                <circle cx="16" cy="10" r="1.5" />
              </svg>
            </IconButton>
          }
          items={[
            {
              id: 'view',
              label: 'Voir la fiche',
              onSelect: () => {
                window.location.assign(`/companies/${c.id}`);
              },
            },
            // Un geste que la page ne branche pas n'est pas montré (il resterait grisé pour toujours).
            ...(onEnrich ? [{ id: 'enrich', label: 'Enrichir maintenant', onSelect: () => onEnrich(c.id) }] : []),
            ...(onExport ? [{ id: 'export', label: 'Exporter (vCard)', onSelect: () => onExport(c.id) }] : []),
            ...(onDelete
              ? [{ id: 'sep', label: '', divider: true }, { id: 'delete', label: 'Supprimer', destructive: true, onSelect: () => onDelete(c.id) }]
              : []),
          ]}
        />
      </div>
    </div>
  );
}

export const COMPANY_ROW_GRID = GRID;
export const COMPANY_ROW_GRID_ENVOI = GRID_ENVOI;

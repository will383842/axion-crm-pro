/**
 * LOT 2 — tableau de l'écran Contacts (maquette validée, PR #960).
 *
 * Présentation seule : les données viennent du hub existant
 * (`/crm/contacts-hub`), aucune route ni migration. Les colonnes « Dernier
 * échange », « Propriétaire » et « Envoi » de la maquette n'ont pas de donnée
 * côté API : elles ne sont pas affichées (jamais de valeur inventée).
 * LOT PARTIEL : la ville reste sous le nom (aucune colonne de la maquette ne la porte).
 */
import { Link } from '@tanstack/react-router';
import { StatusPill, type StatusTone } from '@/components/ui';
import {
  LIFECYCLE_LABELS,
  RELATION_TYPE_LABELS,
  tagLabel,
  type HubCompany,
  type LifecycleStage,
} from '@/features/crm-console/types';
import { TELEPHONE_COMPACT, useMedia } from '@/hooks/useMedia';
import { CelluleDernierMessage } from '@/features/sollicitations/DernierMessage';

export function joignable(c: HubCompany): string {
  const contacts = c.contacts ?? [];
  // Le verdict du serveur sur les oppositions d'adresse ; absent, ancienne API : la présence d'une adresse.
  const mail = c.etat_email === undefined ? c.email_generic !== null || contacts.some((p) => p.email !== null && p.email !== '') : c.etat_email === 'ouvert';
  const tel = contacts.some((p) => p.phone !== null && p.phone !== '' && (p.etat_telephone ?? 'ouvert') === 'ouvert');
  if (mail && tel) return 'E-mail et téléphone';
  if (mail) return 'E-mail';
  if (tel) return c.etat_email === 'inconnu' ? 'Téléphone ; oppositions e-mail illisibles' : 'Téléphone';
  if (c.etat_email === 'oppose') return 'E-mail interdit';
  if (c.etat_email === 'inconnu') return 'Oppositions illisibles';
  return 'Aucune coordonnée';
}

const TON_ETAPE: Record<LifecycleStage, StatusTone> = {
  nouveau: 'neutral',
  qualifie: 'info',
  opportunite: 'info',
  client: 'success',
  dormant: 'neutral',
  perdu: 'danger',
};

const jour = (iso: string | null): string =>
  iso === null ? '—' : new Date(iso).toLocaleDateString('fr-FR', { day: '2-digit', month: '2-digit' });

/** La case fait 13 px : c'est la zone autour, de 24 px, qui se touche du doigt. */
const CLS_CASE = 'grid h-6 w-6 shrink-0 cursor-pointer place-items-center';

interface Props {
  lignes: HubCompany[];
  orgsCochees: Set<number>;
  personnesCochees: Set<number>;
  onBasculerOrg: (id: number) => void;
  onBasculerPersonne: (id: number) => void;
  /** Faux si le compte ne peut rien faire d'une sélection : cases grisées. */
  cochable?: boolean;
  /** Envoi ouvert : la colonne « Dernier message » (celui de l'organisation). */
  avecDernierMessage?: boolean;
  dernierMessageIllisible?: boolean;
}

export function TableContacts({ lignes, orgsCochees, personnesCochees, onBasculerOrg, onBasculerPersonne, cochable = true, avecDernierMessage = false, dernierMessageIllisible = false }: Props) {
  const telephone = useMedia(TELEPHONE_COMPACT, false);
  const nomDe = (c: HubCompany) => c.denomination ?? c.siren ?? `Fiche ${c.id}`;
  const identite = (c: HubCompany) => {
    const nom = nomDe(c);
    return (
      <>
        <div className="flex items-center gap-1 font-semibold text-slate-900 dark:text-white">
          <label className={CLS_CASE}>
          <input
            type="checkbox"
            aria-label={`Cocher l’organisation ${nom}`}
            disabled={!cochable}
            checked={orgsCochees.has(c.id)}
            onChange={() => onBasculerOrg(c.id)}
          />
          </label>
          <Link to="/companies/$companyId" params={{ companyId: String(c.id) }} className="underline-offset-2 hover:text-brand-600 hover:underline">
            {nom}
          </Link>
        </div>
        {c.city_name !== null && c.city_name !== '' ? (
          <span className="block pl-7 text-xs text-slate-500 dark:text-slate-400">{c.city_name}</span>
        ) : null}
        {(c.contacts ?? []).slice(0, 3).map((p) => {
          const nomPersonne = `${p.first_name ?? ''} ${p.last_name}`.trim();
          return (
            <span key={p.id} className="mt-1 flex items-center gap-1 pl-7 text-xs text-slate-600 dark:text-slate-300">
              <label className={CLS_CASE}>
                <input type="checkbox" disabled={!cochable} checked={personnesCochees.has(p.id)} onChange={() => onBasculerPersonne(p.id)} />
                <span className="sr-only">{`Cocher ${nomPersonne}`}</span>
              </label>
              {p.person_key !== null ? (
                <Link
                  to="/console/personnes/$personKey"
                  params={{ personKey: p.person_key }}
                  className="underline decoration-dotted underline-offset-2 hover:text-brand-600"
                >
                  {nomPersonne}
                </Link>
              ) : (
                <span>{nomPersonne}</span>
              )}
            </span>
          );
        })}
        {(c.contacts ?? []).length > 3 ? (
          <Link
            to="/companies/$companyId"
            params={{ companyId: String(c.id) }}
            className="ml-7 mt-1 inline-flex min-h-6 items-center text-xs text-slate-600 underline decoration-dotted underline-offset-2 hover:text-brand-600 dark:text-slate-300"
          >
            {`+${(c.contacts ?? []).length - 3} ${(c.contacts ?? []).length - 3 > 1 ? 'autres' : 'autre'}`}
          </Link>
        ) : null}
      </>
    );
  };
  const pastilles = (c: HubCompany) => {
    const etiquettes = c.tags ?? [];
    return (
      <span className="flex flex-wrap gap-1">
        {etiquettes.slice(0, 3).map((slug) => (
          <span
            key={slug}
            className="rounded-full bg-slate-100 px-2 py-0.5 text-xs text-slate-600 dark:bg-slate-800 dark:text-slate-300"
          >
            {tagLabel(slug, c.etiquettes?.find((t) => t.slug === slug)?.name)}
          </span>
        ))}
        {etiquettes.length > 3 ? <span className="text-xs text-slate-500">+{etiquettes.length - 3}</span> : null}
      </span>
    );
  };

  if (telephone) {
    return (
      <ul aria-label="Contacts" className="divide-y divide-slate-100 dark:divide-slate-800">
        {lignes.map((c) => (
          <li key={c.id} className="space-y-2 px-4 py-3 text-sm">
            <div>{identite(c)}</div>
            <div className="flex flex-wrap items-center gap-2">
              <span>{RELATION_TYPE_LABELS[c.relation_type]}</span>
              <StatusPill tone={TON_ETAPE[c.lifecycle_stage]}>{LIFECYCLE_LABELS[c.lifecycle_stage]}</StatusPill>
              {pastilles(c)}
            </div>
            <p className="text-slate-600 dark:text-slate-300">Joignable : {joignable(c)}</p>
            {avecDernierMessage ? (
              <div>
                <span className="text-slate-500">Dernier message : </span>
                <CelluleDernierMessage message={c.dernier_message} illisible={dernierMessageIllisible} />
              </div>
            ) : null}
            <p className="text-xs text-slate-500 dark:text-slate-400">Mis à jour : {jour(c.updated_at)}</p>
          </li>
        ))}
      </ul>
    );
  }

  return (
    <div role="group" aria-label="Tableau des contacts" tabIndex={0} className="overflow-x-auto">
      <table className="w-full text-left text-sm">
        <thead className="border-b border-slate-200 text-xs text-slate-500 dark:border-slate-800 dark:text-slate-400">
          <tr>
            {['Nom', 'Type', 'Étape', 'Joignable', 'Étiquettes', 'Mis à jour', ...(avecDernierMessage ? ['Dernier message'] : [])].map((titre) => (
              <th key={titre} scope="col" className="px-4 py-2 font-medium">
                {titre}
              </th>
            ))}
          </tr>
        </thead>
        <tbody className="divide-y divide-slate-100 dark:divide-slate-800">
          {lignes.map((c) => (
              <tr key={c.id} className="align-top">
                <td className="px-4 py-3">{identite(c)}</td>
                <td className="px-4 py-3">{RELATION_TYPE_LABELS[c.relation_type]}</td>
                <td className="px-4 py-3">
                  <StatusPill tone={TON_ETAPE[c.lifecycle_stage]}>{LIFECYCLE_LABELS[c.lifecycle_stage]}</StatusPill>
                </td>
                <td className="px-4 py-3">{joignable(c)}</td>
                <td className="px-4 py-3">{pastilles(c)}</td>
                <td className="px-4 py-3 text-slate-500 dark:text-slate-400">{jour(c.updated_at)}</td>
                {avecDernierMessage ? (
                  <td className="max-w-[14rem] px-4 py-3">
                    <CelluleDernierMessage message={c.dernier_message} illisible={dernierMessageIllisible} />
                  </td>
                ) : null}
              </tr>
          ))}
        </tbody>
      </table>
    </div>
  );
}

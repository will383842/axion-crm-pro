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

interface Props {
  lignes: HubCompany[];
  orgsCochees: Set<number>;
  personnesCochees: Set<number>;
  onBasculerOrg: (id: number) => void;
  onBasculerPersonne: (id: number) => void;
  /** Faux si le compte ne peut rien faire d'une sélection : cases grisées. */
  cochable?: boolean;
}

export function TableContacts({ lignes, orgsCochees, personnesCochees, onBasculerOrg, onBasculerPersonne, cochable = true }: Props) {
  return (
    <div role="group" aria-label="Tableau des contacts" tabIndex={0} className="overflow-x-auto">
      <table className="w-full text-left text-sm">
        <thead className="border-b border-slate-200 text-xs text-slate-500 dark:border-slate-800 dark:text-slate-400">
          <tr>
            {['Nom', 'Type', 'Étape', 'Joignable', 'Étiquettes', 'Mis à jour'].map((titre) => (
              <th key={titre} scope="col" className="px-4 py-2 font-medium">
                {titre}
              </th>
            ))}
          </tr>
        </thead>
        <tbody className="divide-y divide-slate-100 dark:divide-slate-800">
          {lignes.map((c) => {
            const nom = c.denomination ?? c.siren ?? `Fiche ${c.id}`;
            const etiquettes = c.tags ?? [];
            return (
              <tr key={c.id} className="align-top">
                <td className="px-4 py-3">
                  <label className="flex items-center gap-2 font-semibold text-slate-900 dark:text-white">
                    <input
                      type="checkbox"
                      aria-label={`Cocher l’organisation ${nom}`}
                      disabled={!cochable}
                      checked={orgsCochees.has(c.id)}
                      onChange={() => onBasculerOrg(c.id)}
                    />
                    {nom}
                  </label>
                  {c.city_name !== null && c.city_name !== '' ? (
                    <span className="block pl-6 text-xs text-slate-500 dark:text-slate-400">{c.city_name}</span>
                  ) : null}
                  {(c.contacts ?? []).slice(0, 3).map((p) => {
                    const idCase = `cocher-personne-${p.id}`;
                    const nomPersonne = `${p.first_name ?? ''} ${p.last_name}`.trim();
                    return (
                      <span key={p.id} className="mt-1 flex items-center gap-1 pl-6 text-xs text-slate-600 dark:text-slate-300">
                        <input type="checkbox" disabled={!cochable} id={idCase} checked={personnesCochees.has(p.id)} onChange={() => onBasculerPersonne(p.id)} />
                        <label htmlFor={idCase} className="sr-only">
                          {`Cocher ${nomPersonne}`}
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
                    <span className="mt-1 block pl-6 text-xs text-slate-500">
                      {`+${(c.contacts ?? []).length - 3} ${(c.contacts ?? []).length - 3 > 1 ? 'autres' : 'autre'}`}
                    </span>
                  ) : null}
                </td>
                <td className="px-4 py-3">{RELATION_TYPE_LABELS[c.relation_type]}</td>
                <td className="px-4 py-3">
                  <StatusPill tone={TON_ETAPE[c.lifecycle_stage]}>{LIFECYCLE_LABELS[c.lifecycle_stage]}</StatusPill>
                </td>
                <td className="px-4 py-3">{joignable(c)}</td>
                <td className="px-4 py-3">
                  <span className="flex flex-wrap gap-1">
                    {etiquettes.slice(0, 3).map((slug) => (
                      <span
                        key={slug}
                        className="rounded-full bg-slate-100 px-2 py-0.5 text-xs text-slate-600 dark:bg-slate-800 dark:text-slate-300"
                      >
                        {tagLabel(slug)}
                      </span>
                    ))}
                    {etiquettes.length > 3 ? <span className="text-xs text-slate-500">+{etiquettes.length - 3}</span> : null}
                  </span>
                </td>
                <td className="px-4 py-3 text-slate-500 dark:text-slate-400">{jour(c.updated_at)}</td>
              </tr>
            );
          })}
        </tbody>
      </table>
    </div>
  );
}

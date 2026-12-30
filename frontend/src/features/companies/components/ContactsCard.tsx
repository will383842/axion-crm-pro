import { Link } from '@tanstack/react-router';
import { BadgeOpposee } from '@/features/crm-console/BadgeOpposee';
import { libelleFonction } from '@/features/contacts/ajout-rapide/types';
import { GestesSansFiche } from './GestesSansFiche';
import type { OppositionStatut } from '@/features/crm-console/types';
import { Avatar, Card, CardHeader, CardTitle, LinkedinMasque, StatusPill, mapStatusToTone } from '@/components/ui';

export interface ContactItem {
  id: number;
  person_key?: string | null;
  first_name?: string | null;
  last_name: string;
  role?: string | null;
  email?: string | null;
  email_status?: string | null;
  email_score?: number | null;
  phone?: string | null;
  linkedin_url?: string | null;
  /** Le profil existe, mais ce compte ne voit pas les coordonnées (le lien vaut alors `null`). */
  linkedin_masque?: boolean;
  discovery_source?: string | null;
  /** Lu par le serveur : une personne opposée reste visible, sans lien pour lui écrire. */
  opposition?: OppositionStatut;
  /** Le lien ne désigne pas un profil lisible : impossible de vérifier un refus, il n'est pas proposé. */
  linkedin_illisible?: boolean;
}

function translateEmailStatus(status?: string | null): string {
  if (!status) return 'Inconnu';
  const map: Record<string, string> = {
    valid: 'Valide',
    catchall: 'Non vérifiable',
    unknown: 'Inconnu',
    invalid: 'Invalide',
    role: 'Rôle',
    disposable: 'Jetable',
  };
  return map[status.toLowerCase()] ?? status;
}

export function ContactsCard({ contacts, companyId }: { contacts: ContactItem[]; companyId?: number }) {
  return (
    <Card padding="md">
      <CardHeader>
        <CardTitle>Contacts ({contacts.length})</CardTitle>
      </CardHeader>
      {contacts.length === 0 ? (
        <p className="text-sm text-slate-500 dark:text-slate-400">Aucun contact identifié.</p>
      ) : (
        <ul className="divide-y divide-slate-100 dark:divide-slate-800">
          {contacts.map((ct) => {
            const fullName = [ct.first_name, ct.last_name].filter(Boolean).join(' ') || '—';
            const tone = ct.email_status ? mapStatusToTone(ct.email_status) : ct.email_score != null && ct.email_score >= 70 ? 'success' : 'warning';
            return (
              <li key={ct.id} className="flex items-start gap-3 py-3 first:pt-0 last:pb-0">
                <Avatar name={fullName} size="sm" />
                <div className="min-w-0 flex-1">
                  <div className="flex items-center gap-2">
                    <div className="truncate text-sm font-medium text-slate-900 dark:text-white">
                      {ct.person_key ? <Link to="/console/personnes/$personKey" params={{ personKey: ct.person_key }} className="hover:underline">{fullName}</Link> : fullName}
                    </div>
                    {ct.email_score != null ? (
                      <span className="rounded-full bg-slate-100 px-1.5 py-0.5 text-xs font-semibold tabular-nums text-slate-700 dark:bg-slate-800 dark:text-slate-300">
                        {ct.email_score}
                      </span>
                    ) : null}
                    <BadgeOpposee opposition={ct.opposition} />
                  </div>
                  <div className="truncate text-xs text-slate-500 dark:text-slate-400">
                    {ct.role ? libelleFonction(ct.role) : '—'}
                  </div>
                  {ct.email ? (
                    <div className="mt-1 flex flex-wrap items-center gap-x-2 gap-y-1">
                      {ct.opposition?.opposee === true ? (
                        <span className="max-w-full truncate text-xs text-slate-600 dark:text-slate-300">{ct.email}</span>
                      ) : (
                        <a
                          href={`mailto:${ct.email}`}
                          className="max-w-full truncate text-xs text-brand-700 hover:underline dark:text-sky-300"
                        >
                          {ct.email}
                        </a>
                      )}
                      <StatusPill tone={tone}>{translateEmailStatus(ct.email_status)}</StatusPill>
                    </div>
                  ) : null}
                  {/* Sans adresse, pas de clé de personne, donc pas de fiche : la corriger ou la retirer se fait d'ici. */}
                  {ct.person_key || companyId === undefined ? null : <GestesSansFiche contact={ct} companyId={companyId} />}
                  {ct.linkedin_masque === true ? (
                    <p className="mt-0.5"><LinkedinMasque /></p>
                  ) : ct.linkedin_illisible === true && ct.opposition?.opposee !== true ? (
                    <p className="mt-0.5 text-xs text-slate-600 dark:text-slate-300">Lien LinkedIn non vérifiable</p>
                  ) : ct.linkedin_url && ct.opposition?.opposee !== true ? (
                    <a
                      href={ct.linkedin_url}
                      target="_blank"
                      rel="noopener noreferrer"
                      className="mt-0.5 inline-block text-xs text-brand-600 hover:underline dark:text-sky-400"
                    >
                      LinkedIn →
                    </a>
                  ) : null}
                </div>
              </li>
            );
          })}
        </ul>
      )}
    </Card>
  );
}

/**
 * V4-13 — carte « Historique des apporteurs » de la fiche entreprise : qui a eu cette entreprise, dans quel état et
 * de quand à quand. Rôle owner SEULEMENT : pour tout autre rôle, ni carte ni requête (le serveur répond 403).
 * V3-09 : le lien vers la console du site vient du serveur ; sans lui, rien ne s'affiche.
 * Une entreprise à la fois : aucun compte, aucun total, aucun classement par apporteur.
 */
import { useQuery } from '@tanstack/react-query';
import { Link } from '@tanstack/react-router';
import { ExternalLink } from 'lucide-react';

import { Card, CardEyebrow, CardHeader, CardTitle, QueryErrorState, Spinner } from '@/components/ui';
import { useEstOwner } from '@/features/propositions/useEstOwner';
import { api } from '@/lib/api';

export type EtatAttribution = 'declaree' | 'reservee' | 'validee' | 'echue' | 'reprise' | 'etendue' | 'affectee' | 'forcee';

export interface PeriodeApporteur {
  etat: EtatAttribution;
  du: string;
  /** Date de l'état suivant du même apporteur ; `null` si aucun n'est connu. */
  au: string | null;
  siret: string | null;
  /** `id` nul : aucune fiche ne porte cette référence (« apporteur inconnu »). `reference` : reçue, forme libre. */
  apporteur: { id: string | null; nom: string; reference: string };
}

/** `GET /companies/{id}/historique-apporteurs` (contrat : backend/openapi/crm/historique-apporteurs.yaml). */
export interface HistoriqueApporteurs {
  data: PeriodeApporteur[];
  /** Adresse complète dans la console du site ; absente si le serveur n'en a pas. */
  lien_console?: string;
}

const LIBELLES: Record<EtatAttribution, string> = {
  declaree: 'Déclarée',
  reservee: 'Réservée',
  validee: 'Validée',
  echue: 'Échue',
  reprise: 'Reprise',
  etendue: 'Étendue',
  affectee: 'Affectée',
  forcee: 'Forcée',
};

/** États qui terminent une attribution : une date, jamais « depuis le ». */
const FINALS: readonly EtatAttribution[] = ['echue', 'reprise'];

function jour(iso: string): string {
  return new Date(iso).toLocaleDateString('fr-FR', { day: 'numeric', month: 'long', year: 'numeric', timeZone: 'Europe/Paris' });
}

function periode({ etat, du, au }: PeriodeApporteur): string {
  if (au !== null) return `Du ${jour(du)} au ${jour(au)}`;
  return FINALS.includes(etat) ? `Le ${jour(du)}` : `Depuis le ${jour(du)}`;
}

export function ApporteursEchangesCard({ companyId }: { companyId: number }) {
  return useEstOwner() ? <Contenu companyId={companyId} /> : null;
}

function Contenu({ companyId }: { companyId: number }) {
  const { data: reponse, error, refetch } = useQuery({
    queryKey: ['historique-apporteurs', companyId],
    queryFn: async () =>
      (await api.get<HistoriqueApporteurs>(`/companies/${companyId}/historique-apporteurs`)).data,
    retry: false,
  });
  const data = reponse?.data;
  const lien = reponse?.lien_console;

  return (
    <Card padding="md">
      <CardHeader>
        <div>
          <CardEyebrow>Visible par le propriétaire seul</CardEyebrow>
          <CardTitle>Historique des apporteurs</CardTitle>
        </div>
      </CardHeader>
      {data === undefined && error !== null ? (
        <QueryErrorState error={error} contexte="l’historique des apporteurs" onRetry={() => void refetch()} />
      ) : data === undefined ? (
        <p role="status" className="flex items-center gap-2 text-sm text-slate-500 dark:text-slate-400">
          <Spinner /> Chargement de l’historique…
        </p>
      ) : data.length === 0 ? (
        <p className="text-sm text-slate-500 dark:text-slate-400">Aucun apporteur connu pour cette entreprise.</p>
      ) : (
        <ol className="divide-y divide-slate-100 dark:divide-slate-800">
          {data.map((p, i) => (
            <li key={`${p.du}-${i}`} className="flex flex-col gap-1 py-2 text-sm sm:flex-row sm:justify-between sm:gap-4">
              <div>
                <span className="font-medium text-slate-900 dark:text-white">{LIBELLES[p.etat]}</span>
                <div className="text-xs text-slate-500 dark:text-slate-400">{periode(p)}</div>
              </div>
              <div className="min-w-0 break-words sm:text-right">
                {p.apporteur.id === null ? (
                  <div className="text-slate-500 dark:text-slate-400">
                    <div>{p.apporteur.nom}</div>
                    <div className="font-mono text-xs break-all">{p.apporteur.reference}</div>
                  </div>
                ) : (
                  <Link
                    to="/apporteurs/$apporteurId"
                    params={{ apporteurId: p.apporteur.id }}
                    className="text-brand-600 hover:underline dark:text-sky-400"
                  >
                    {p.apporteur.nom}
                  </Link>
                )}
                {p.siret !== null ? <div className="text-xs text-slate-500 dark:text-slate-400">SIRET {p.siret}</div> : null}
              </div>
            </li>
          ))}
        </ol>
      )}
      {lien !== undefined ? (
        <a
          href={lien}
          target="_blank"
          rel="noopener noreferrer"
          className="mt-3 inline-flex items-center gap-1 text-sm text-brand-600 hover:underline dark:text-sky-400"
        >
          Voir l’historique des apporteurs
          <span className="sr-only"> (console du site, nouvel onglet)</span>
          <ExternalLink className="h-3.5 w-3.5" aria-hidden />
        </a>
      ) : null}
    </Card>
  );
}

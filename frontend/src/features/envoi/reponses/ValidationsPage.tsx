/**
 * « À valider à la main » : des filtres anti-spam retiennent notre message tant que l'expéditeur n'a pas cliqué.
 *
 * INTERDIT : rien n'ouvre ce lien à la place de l'opérateur (ni préchargement, ni aperçu, ni code rempli). Il s'ouvre dans un nouvel onglet, son
 * nom de domaine écrit en clair, et seulement en https. Le message est montré en texte simple, jamais en HTML.
 */
import { useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { ExternalLink, MailCheck } from 'lucide-react';
import { Button, Card, EmptyState, PageHeader, QueryErrorState, Skeleton } from '@/components/ui';
import { api, GESTE_PERDU, messageApiLisible, reponsePerdue } from '@/lib/api';
import type { components } from '../api/reponses';
import { formaterDateHeure } from '../pilotage/composants/formats';
import { OngletsReponses } from './OngletsReponses';

export type Validation = components['schemas']['ValidationDemandee'];
const CLE = ['envoi', 'validations'] as const;
type Geste = 'valider' | 'abandonner' | 'reponse';
const fait = (quoi: Geste, reprises: boolean) => quoi === 'abandonner' ? 'C’est noté : cette personne sort de la séquence. Rien n’est effacé.'
  : quoi === 'reponse' ? 'C’est noté : la séquence est arrêtée. Le message est dans « À traiter » : classez-le.'
  : reprises ? 'C’est noté : les relances reprennent.' : 'C’est noté. Aucune relance ne repart : la personne est arrêtée, ou sa séquence est finie.';

/** Recontrôlé ici : le domaine montré est celui que le navigateur ouvrira. */
export function lienSur(lien: string | null): { href: string; domaine: string } | null {
  try {
    const u = new URL(lien ?? '');
    return u.protocol === 'https:' && u.username === '' && u.password === '' ? { href: u.href, domaine: u.hostname } : null;
  } catch {
    return null;
  }
}

export function ValidationsPage() {
  const client = useQueryClient();
  const [message, setMessage] = useState<string | null>(null);
  const liste = useQuery({ queryKey: CLE, queryFn: async () => (await api.get<{ data: Validation[] }>('/envoi/validations')).data.data });
  const geste = useMutation({
    mutationFn: ({ id, quoi }: { id: number; quoi: Geste }) => quoi === 'reponse' ? api.post<{ relances_reprises: boolean }>(`/envoi/validations/${id}/reponse`) : quoi === 'valider' ? api.post<{ relances_reprises: boolean }>(`/envoi/validations/${id}/valider`) : api.post<{ relances_reprises: boolean }>(`/envoi/validations/${id}/abandonner`),
    onMutate: () => { setMessage(null); },
    onSuccess: (r, { quoi }) => { setMessage(fait(quoi, r.data.relances_reprises)); },
    onError: (e) => { setMessage(reponsePerdue(e) ? `${GESTE_PERDU} Regardez si la ligne est encore dans la liste.` : messageApiLisible(e) ?? 'Rien n’a changé. Réessayez dans un instant.'); },
    onSettled: () => client.invalidateQueries({ queryKey: ['envoi'] }),
  });

  return (
    <div>
      <PageHeader title="À valider à la main" surTitre="Envoi" subtitle="Un filtre anti-spam retient votre message tant que vous n’avez pas cliqué sur son lien. Les relances attendent." />
      <OngletsReponses />
      <div className="mt-4 space-y-4">
        <p role="status" className={message === null ? 'sr-only' : 'rounded-xl border border-slate-200 bg-slate-50 p-4 text-sm text-slate-900'}>{message}</p>
        {liste.isPending ? <div role="status" aria-label="Chargement en cours"><Skeleton className="h-40 w-full" /></div>
          : liste.isError ? <QueryErrorState error={liste.error} contexte="les messages à valider" onRetry={() => void liste.refetch()} />
          : liste.data.length === 0 ? <EmptyState icon={<MailCheck />} title="Rien à valider" description="Aucun filtre anti-spam ne retient vos messages." />
          : liste.data.map((v) => {
            const lien = lienSur(v.lien);
            const nom = v.entreprise ?? v.adresse ?? 'Entreprise inconnue';
            return (
              <Card key={v.id}>
                <article aria-label={nom} className="space-y-3 text-sm text-slate-700">
                  <h2 className="text-base font-semibold text-slate-900">{nom}</h2>
                  <p className="break-words">Adresse visée : <strong>{v.adresse ?? 'inconnue'}</strong> · Boîte d’envoi : {v.boite} · Reçu le {formaterDateHeure(v.recue_le)} · Filtre : {v.filtre}</p>
                  {v.texte === null ? <p>Le texte du message n’a pas été gardé : lisez-le dans la boîte d’envoi avant de choisir.</p> : (
                    <div>
                      <p>Message reçu. Si une personne l’a écrit, choisissez « C’est une réponse de la personne ».</p>
                      <blockquote className="mt-1 max-h-60 overflow-y-auto whitespace-pre-wrap break-words rounded-lg bg-slate-50 p-3 text-slate-900">{v.texte}</blockquote>
                    </div>
                  )}
                  {lien === null ? <p>Aucun lien sûr dans ce message : ouvrez la boîte d’envoi pour le lire.</p> : (
                    <p>
                      <a href={lien.href} target="_blank" rel="noopener noreferrer" className="inline-flex min-h-11 items-center gap-1 text-brand-700 underline md:min-h-9">
                        <ExternalLink className="h-4 w-4" aria-hidden />Ouvrir le lien de validation (nouvel onglet)
                      </a>
                      <span className="block break-all">Ce lien mène à : <strong>{lien.domaine}</strong>. Si ce nom ne vous dit rien, ne l’ouvrez pas.</span>
                    </p>
                  )}
                  <div className="flex flex-wrap gap-2">
                    <Button droit="gererEspace" disabled={geste.isPending} onClick={() => geste.mutate({ id: v.id, quoi: 'valider' })}>C’est validé</Button>
                    <Button droit="gererEspace" variant="secondary" disabled={geste.isPending} onClick={() => geste.mutate({ id: v.id, quoi: 'abandonner' })}>Abandonner</Button>
                    <Button droit="gererEspace" variant="secondary" disabled={geste.isPending} onClick={() => geste.mutate({ id: v.id, quoi: 'reponse' })}>C’est une réponse de la personne</Button>
                  </div>
                </article>
              </Card>
            );
          })}
      </div>
    </div>
  );
}

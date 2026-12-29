/**
 * Hôtes de liens surveillés : ceux dont les messages partent, et ceux qu'une liste noire a suspendus. Une suspension retient les campagnes et ne
 * se lève qu'à la main, avec un motif et un code de confirmation. Le serveur décide seul si la reprise est possible.
 */
import { useId, useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Button, Modal, StatusPill } from '@/components/ui';
import { api, GESTE_PERDU, reponsePerdue } from '@/lib/api';
import type { components } from '@/features/envoi/api/liens';
import { LienDoubleAuth } from '../../composants/LienDoubleAuth';
import { NoteProprietaire } from '../../composants/NoteProprietaire';
import { messageErreur } from '../../infrastructure/composants/format';
import { formaterDateHeure } from './formats';

type Hote = components['schemas']['HoteLien'];
/** `peut_reprendre` : absent d'un serveur plus ancien, qui reste alors seul juge au clic. */
interface Lecture { surveillance_active: boolean; sonde_active: boolean; peut_reprendre?: boolean; data: Hote[] }

function Reprise({ hote, fermer }: { hote: Hote; fermer: () => void }) {
  const id = useId();
  const client = useQueryClient();
  const [motif, setMotif] = useState('');
  const court = motif.trim().length < 10;
  const reprise = useMutation({
    mutationFn: async () => (await api.post<unknown>(`/envoi/liens/hotes/${encodeURIComponent(String(hote.id))}/reprise`, { motif: motif.trim() })).data,
    onSuccess: () => { void client.invalidateQueries({ queryKey: ['envoi'] }); fermer(); },
    onError: (e) => { if (reponsePerdue(e)) void client.invalidateQueries({ queryKey: ['envoi', 'liens', 'hotes'] }); },
  });
  return (
    <Modal
      open
      onClose={fermer}
      size="sm"
      title={`Reprendre ${hote.hote} ?`}
      footer={
        <>
          <Button variant="secondary" onClick={fermer}>Annuler</Button>
          <Button loading={reprise.isPending} disabled={court} onClick={() => { reprise.mutate(); }}>Reprendre cet hôte</Button>
        </>
      }
    >
      <p className="text-sm text-slate-700">Les messages qui portent un lien vers cet hôte pourront de nouveau partir. Les autres contrôles restent en place. Un code de confirmation est demandé.</p>
      <label htmlFor={id} className="mb-1 mt-3 block text-xs font-medium text-slate-600">Pourquoi (10 à 500 caractères, gardé au journal)</label>
      <textarea id={id} rows={3} maxLength={500} value={motif} onChange={(e) => { setMotif(e.target.value); }} className="w-full rounded-lg bg-white px-3 py-2 text-base md:text-sm text-slate-900 ring-1 ring-slate-300 focus:outline-none focus:ring-2 focus:ring-produit" />
      {reprise.isError ? (
        <div role="alert" className="mt-3 rounded-lg bg-rose-50 px-3 py-2 text-sm text-rose-800">
          {reponsePerdue(reprise.error) ? `${GESTE_PERDU} Regardez l’état de l’hôte avant de recommencer.` : messageErreur(reprise.error)}
          <LienDoubleAuth erreur={reprise.error} />
        </div>
      ) : null}
    </Modal>
  );
}

export function HotesSurveilles() {
  const [aReprendre, setAReprendre] = useState<Hote | null>(null);
  const requete = useQuery({ queryKey: ['envoi', 'liens', 'hotes'], queryFn: async () => (await api.get<Lecture>('/envoi/liens/hotes')).data, retry: false });
  const d = requete.data;
  return (
    <section aria-labelledby="h-hotes">
      <h2 id="h-hotes" className="mb-3 text-lg font-bold text-slate-900">Hôtes surveillés</h2>
      <p className="mb-2 text-sm text-slate-600">Les sites vers lesquels pointent les liens de vos messages. Sur une liste noire, un hôte est suspendu : les campagnes qui le citent attendent.</p>
      {requete.isPending ? <p role="status" className="text-sm text-slate-600">Lecture des hôtes…</p> : d === undefined ? (
        <p role="alert" className="text-sm text-rose-800">Hôtes surveillés non lus. <button type="button" className="font-medium underline" onClick={() => void requete.refetch()}>Réessayer</button></p>
      ) : (
        <>
          {d.surveillance_active ? null : <p role="note" className="mb-2 text-sm text-slate-700">La surveillance des listes noires est éteinte : aucun contrôle ne passe.</p>}
          {d.data.length === 0 ? <p className="text-sm text-slate-600">Aucun hôte suivi pour l’instant.</p> : (
            <ul aria-label="Hôtes surveillés" className="divide-y divide-slate-100 rounded-xl border border-slate-200 bg-white">
              {d.data.map((h) => (
                <li key={h.id} className="flex flex-wrap items-center gap-x-3 gap-y-2 px-4 py-3 text-sm">
                  <strong className="min-w-0 break-all text-slate-900">{h.hote}</strong>
                  <StatusPill tone={h.suspendu_le !== null ? 'danger' : h.liste_statut === 'non_liste' ? 'success' : 'neutral'}>
                    {h.suspendu_le !== null ? 'Suspendu' : h.liste_statut === 'non_liste' ? 'Propre' : 'Pas de contrôle sûr'}
                  </StatusPill>
                  <span className="min-w-0 basis-full text-sm text-slate-600 sm:flex-1 sm:basis-0">
                    {h.suspendu_le !== null ? `Depuis le ${formaterDateHeure(h.suspendu_le)}. ` : ''}
                    {h.liste_controle_le === null ? 'Jamais contrôlé.' : `Contrôlé le ${formaterDateHeure(h.liste_controle_le)}.`}
                    {h.suspendu_le !== null && !h.reprise_possible ? ' La reprise s’ouvrira après un contrôle favorable récent.' : ''}
                  </span>
                  {h.suspendu_le !== null && d.peut_reprendre !== false ? (
                    <Button droit="gererEspace" variant="secondary" className="max-md:h-11" disabled={!h.reprise_possible} aria-label={`Reprendre ${h.hote}`} onClick={() => { setAReprendre(h); }}>Reprendre</Button>
                  ) : null}
                </li>
              ))}
            </ul>
          )}
          {!d.data.some((h) => h.suspendu_le !== null) ? null : d.peut_reprendre === false
            ? <p role="note" className="mt-2 text-sm text-slate-700">La reprise d’un hôte suspendu est réservée à l’opérateur de la plateforme.</p>
            : <div className="mt-2"><NoteProprietaire quoi="Seul le propriétaire de l’espace peut reprendre un hôte suspendu." /></div>}
        </>
      )}
      {aReprendre !== null ? <Reprise hote={aReprendre} fermer={() => { setAReprendre(null); }} /> : null}
    </section>
  );
}

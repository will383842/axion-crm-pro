/** Annuler un lot : l'aperçu d'abord, l'annulation au second geste. Les noms viennent du serveur, masqués si la personne a été effacée. */
import type { ReactNode } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { toast } from 'sonner';
import { Button, Modal, useFermetureRetenue } from '@/components/ui';
import { GESTE_PERDU, reponsePerdue } from '@/lib/api';
import { CLE, annulerLot, messageDuRefus } from './api';
import { Avis, Chargement, LectureManquee } from './Cadre';
import { libelleColonne, nomDeFiche, pluriel } from './types';

export function AnnulerLotModale({ lot, onFermer }: { lot: string; onFermer: () => void }) {
  const qc = useQueryClient();
  const apercu = useQuery({ queryKey: [...CLE, 'annulation', lot], queryFn: () => annulerLot(lot, true), retry: false, gcTime: 0, staleTime: Infinity, refetchOnWindowFocus: false });
  const annuler = useMutation({
    mutationFn: () => annulerLot(lot, false),
    onSuccess: () => { toast.success('Lot annulé.'); onFermer(); },
    onSettled: () => { void qc.invalidateQueries({ queryKey: CLE, predicate: (q) => q.queryKey[3] !== 'annulation' }); },
  });
  const fermeture = useFermetureRetenue(annuler.isPending, onFermer, annuler.isPaused);
  const r = apercu.data;

  return (
    <Modal
      open
      size="lg"
      onClose={fermeture.fermer}
      title="Annuler ce lot ?"
      footer={(
        <>
          <Button variant="secondary" className="max-md:h-11" onClick={fermeture.fermer}>Garder le lot</Button>
          <Button variant="destructive" className="max-md:h-11" disabled={r === undefined || annuler.isError} loading={annuler.isPending} onClick={() => { annuler.mutate(); }}>Annuler le lot</Button>
        </>
      )}
    >
      {annuler.isError ? <Avis ton="rouge" role="alert">{reponsePerdue(annuler.error) ? `${GESTE_PERDU} Fermez, puis regardez le journal.` : messageDuRefus(annuler.error)}</Avis> : null}
      {r === undefined ? (
        apercu.isPending ? <Chargement quoi="de l’aperçu" /> : <ApercuManque error={apercu.error} onRetry={() => { void apercu.refetch(); }} />
      ) : (
        <div className="max-h-[55vh] overflow-y-auto text-sm" role="group" aria-label="Ce que l’annulation ferait" tabIndex={0}>
          <p>Rien n’est encore changé. Voici ce que l’annulation ferait.</p>
          <Bloc titre="Valeurs remises" lignes={r.remises.map((x) => <>{nomDeFiche(x.entite, x.entite_id, x.nom)} · {libelleColonne(x.entite, x.champ)} : {x.valeur_actuelle ?? 'vide'} → <strong>{x.valeur_remise ?? 'vide'}</strong></>)} />
          <Bloc titre="Fiches mises à la corbeille" lignes={r.corbeille.map((x) => nomDeFiche(x.entite, x.entite_id, x.nom))} />
          <Bloc titre="Laissé tel quel" lignes={r.laissees.map((x) => <><span>{nomDeFiche(x.entite, x.entite_id, x.nom)}</span>{x.champ !== null ? ` · ${libelleColonne(x.entite, x.champ)}` : ''} : {x.message}</>)} />
          {r.propositions_refermees > 0 ? <p className="mt-3">{pluriel(r.propositions_refermees, 'proposition refermée', 'propositions refermées')}.</p> : null}
        </div>
      )}
      {fermeture.avis}
    </Modal>
  );
}

/** Un refus du serveur (déjà annulé, plus de 90 jours) se dit avec ses mots ; le reste, comme partout. */
function ApercuManque({ error, onRetry }: { error: unknown; onRetry: () => void }) {
  const refuse = /^(lot_deja_annule|lot_trop_ancien|introuvable)$/.test(String((error as { response?: { data?: { erreur?: unknown } } } | null)?.response?.data?.erreur));
  return refuse ? <Avis ton="ambre" role="alert">{messageDuRefus(error)}</Avis> : <LectureManquee error={error} contexte="l’aperçu de l’annulation" onRetry={onRetry} />;
}

function Bloc({ titre, lignes }: { titre: string; lignes: ReactNode[] }) {
  if (lignes.length === 0) return null;
  return (
    <section className="mt-3">
      <h3 className="font-semibold">{titre} ({lignes.length})</h3>
      <ul className="divide-y divide-slate-100 dark:divide-slate-800">{lignes.map((l, i) => <li key={i} className="py-1.5 break-words">{l}</li>)}</ul>
    </section>
  );
}

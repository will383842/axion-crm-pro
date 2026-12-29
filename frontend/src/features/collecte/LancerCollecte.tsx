/**
 * V3-12 — lancer depuis l'écran une collecte de la liste blanche du serveur, avec confirmation.
 * L'écran n'envoie qu'un identifiant ; le serveur garde la commande, la durée maximale et les interrupteurs.
 */
import { useState } from 'react';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { Button, Card, Modal } from '@/components/ui';
import { api, ensureCsrf, messageApiLisible } from '@/lib/api';
import type { Lancement, PassageJournal } from './types';

const LIBELLE_MOTIF: Record<string, string> = {
  duree_max_depassee: 'durée maximale dépassée',
  interrupteur_ferme: 'collecte éteinte par son interrupteur',
  job_interrompu: 'passage interrompu',
  arret_demande: 'arrêtée à la main',
};

/** Le serveur écrit un code : jamais montré tel quel. */
function motifLisible(motif: string | null): string {
  if (motif?.startsWith('code de sortie')) return 'la collecte s’est arrêtée sur une erreur';
  if (motif?.startsWith('exception')) return 'erreur technique';
  return LIBELLE_MOTIF[motif ?? ''] ?? 'motif inconnu';
}

function etatDuDernier(enCours: boolean, dernier: PassageJournal | undefined): string | null {
  if (enCours) return 'Passage en cours…';
  if (dernier === undefined) return null;
  if (dernier.issue === 'reussi') return 'Dernier lancement terminé.';
  if (dernier.issue === 'en_cours') return 'Dernier lancement sans réponse : il peut être relancé.';
  return `Échec du dernier lancement : ${motifLisible(dernier.motif_arret)}.`;
}

export function LancerCollecte({ cle, lancements, enCours, passages }: { cle: string; lancements: Lancement[]; enCours: boolean; passages: PassageJournal[] }) {
  const [choix, setChoix] = useState<Lancement | null>(null);
  const client = useQueryClient();
  const lancer = useMutation({
    mutationFn: async (collecte: string) => {
      await ensureCsrf();
      await api.post(`/collecte/systemes/${encodeURIComponent(cle)}/lancer`, { collecte });
    },
    onSettled: () => client.invalidateQueries({ queryKey: ['collecte'] }),
  });
  const etat = etatDuDernier(enCours, passages.find((p) => p.declencheur === 'ecran'));

  return (
    <Card className="mb-6 p-4" data-testid="lancer-collecte">
      <h2 className="text-lg font-semibold">Lancer une collecte</h2>
      {etat ? <p role="status" className="mt-1 text-sm">{etat}</p> : null}
      {lancer.error ? (
        <p role="alert" className="mt-1 text-sm text-rose-700">{messageApiLisible(lancer.error) ?? 'Le lancement a échoué.'}</p>
      ) : null}
      <ul className="mt-2 divide-y">
        {lancements.map((l) => (
          <li key={l.id} className="flex flex-col gap-2 py-2 sm:flex-row sm:items-center sm:justify-between">
            <div className="text-sm">
              <p>{l.libelle}</p>
              <p className="text-sm md:text-xs text-slate-500">
                Durée maximale : {Math.round(l.duree_max_s / 60)} minutes.
                {l.refus !== null ? ' Éteinte par son interrupteur : elle ne peut pas être lancée.' : ''}
              </p>
            </div>
            <Button
              variant="secondary"
              size="sm"
              className="w-full sm:w-auto"
              disabled={l.refus !== null || enCours || lancer.isPending}
              aria-label={`Lancer : ${l.libelle}`}
              onClick={() => setChoix(l)}
            >
              Lancer
            </Button>
          </li>
        ))}
      </ul>
      <Modal
        open={choix !== null}
        onClose={() => setChoix(null)}
        title="Lancer cette collecte ?"
        description={choix?.libelle}
        size="sm"
        footer={
          <>
            <Button variant="secondary" size="sm" onClick={() => setChoix(null)}>Annuler</Button>
            <Button
              size="sm"
              onClick={() => {
                if (choix !== null) lancer.mutate(choix.id);
                setChoix(null);
              }}
            >
              Confirmer le lancement
            </Button>
          </>
        }
      >
        <p className="text-sm">
          Import d’un registre public dans cet espace, sans envoi ni dépense. Arrêt automatique après {Math.round((choix?.duree_max_s ?? 0) / 60)} minutes.
        </p>
      </Modal>
    </Card>
  );
}

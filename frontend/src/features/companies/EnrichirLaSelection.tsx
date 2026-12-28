/** « Enrichir la sélection » : la même recherche que « Enrichir maintenant », pour les fiches cochées, l'une après l'autre en arrière-plan. */
import { useState } from 'react';
import { useMutation } from '@tanstack/react-query';
import { toast } from 'sonner';
import { Button, Confirmation } from '@/components/ui';
import { api, GESTE_PERDU, messageApiLisible, reponsePerdue } from '@/lib/api';

export function EnrichirLaSelection({ ids, onLance }: { ids: readonly number[]; onLance: () => void }) {
  const [ouverte, setOuverte] = useState(false);
  const n = `${ids.length} fiche${ids.length > 1 ? 's' : ''}`;
  const lancer = useMutation({
    mutationFn: async () => (await api.post<{ queued: number }>('/companies/bulk-enrich', { ids })).data,
    onSuccess: ({ queued }) => { toast.success(`Enrichissement demandé pour ${queued} fiche${queued > 1 ? 's' : ''}. Les résultats arrivent au fil de l’eau.`); onLance(); },
    onError: (e) => toast.error(reponsePerdue(e) ? GESTE_PERDU : (messageApiLisible(e) ?? 'L’enrichissement n’a pas pu démarrer. Réessayez dans un instant.')),
    onSettled: () => setOuverte(false),
  });
  return (
    <>
      <Button size="sm" variant="secondary" onClick={() => setOuverte(true)}>Enrichir la sélection</Button>
      {ouverte ? (
        <Confirmation titre={`Enrichir ${n} ?`} libelle="Enrichir" destructif={false} enCours={lancer.isPending} horsLigne={lancer.isPaused} onConfirmer={() => lancer.mutate()} onFermer={() => setOuverte(false)}>
          <p>Chaque fiche interroge les sources extérieures, dont certaines sont payantes à l’appel. Les fiches protégées sont laissées telles quelles.</p>
        </Confirmation>
      ) : null}
    </>
  );
}

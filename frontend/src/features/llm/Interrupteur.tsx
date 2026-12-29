/** Arrêter (avec confirmation) ou remettre en service une ligne (relais, rotation). Le droit est celui que le serveur exige sur la route. */
import { useState } from 'react';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { Button, Modal } from '@/components/ui';
import { api, messageApiLisible, qualifierErreur } from '@/lib/api';
import { useMesPermissions } from '@/lib/permissions';

const CONFLIT = 'Cette ligne a changé depuis votre lecture. Regardez son état, puis recommencez.';

export function Interrupteur({ url, nom, actif, droit, cle, version }: { url: string; nom: string; actif: boolean; droit: 'proxies.config' | 'llm.config'; cle: string; version?: string | undefined }) {
  const qc = useQueryClient();
  const { permissions } = useMesPermissions();
  const [confirmer, setConfirmer] = useState(false);
  const changer = useMutation({
    // `If-Match` : la version lue avec la ligne ; changée entre-temps, le serveur refuse (409) et la liste est relue.
    mutationFn: async (enabled: boolean) => { await api.put<unknown>(url, { enabled }, version === undefined ? undefined : { headers: { 'If-Match': version } }); },
    onSettled: () => { setConfirmer(false); return qc.invalidateQueries({ queryKey: [cle] }); },
  });
  if (!permissions.has(droit)) return null;
  const geste = actif ? 'Arrêter' : 'Activer';
  return (
    <>
      <Button variant="secondary" size="sm" className="min-h-6 max-md:h-11" loading={changer.isPending} aria-label={`${geste} ${nom}`} onClick={() => (actif ? setConfirmer(true) : changer.mutate(true))}>{geste}</Button>
      {changer.isError ? <span role="alert" className="block text-sm md:text-xs text-rose-700">{qualifierErreur(changer.error).status === 409 ? CONFLIT : messageApiLisible(changer.error) ?? 'Le changement n’a pas été enregistré.'}</span> : null}
      {confirmer ? (
        <Modal
          open
          onClose={() => setConfirmer(false)}
          size="sm"
          title={`Arrêter ${nom} ?`}
          footer={
            <>
              <Button variant="ghost" onClick={() => setConfirmer(false)}>Annuler</Button>
              <Button loading={changer.isPending} onClick={() => changer.mutate(false)}>Arrêter</Button>
            </>
          }
        >
          <p className="text-sm text-slate-700 dark:text-slate-200">Il ne sera plus utilisé tant que vous ne l’aurez pas activé de nouveau.</p>
        </Modal>
      ) : null}
    </>
  );
}

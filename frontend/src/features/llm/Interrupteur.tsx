/** Arrêter (avec confirmation) ou remettre en service une ligne (relais, rotation). Le droit est celui que le serveur exige sur la route. */
import { useState } from 'react';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { Button, Modal } from '@/components/ui';
import { api, messageApiLisible } from '@/lib/api';
import { useMesPermissions } from '@/lib/permissions';

export function Interrupteur({ url, nom, actif, droit, cle }: { url: string; nom: string; actif: boolean; droit: 'proxies.config' | 'llm.config'; cle: string }) {
  const qc = useQueryClient();
  const { permissions } = useMesPermissions();
  const [confirmer, setConfirmer] = useState(false);
  const changer = useMutation({
    mutationFn: async (enabled: boolean) => { await api.put<unknown>(url, { enabled }); },
    onSettled: () => { setConfirmer(false); return qc.invalidateQueries({ queryKey: [cle] }); },
  });
  if (!permissions.has(droit)) return null;
  const geste = actif ? 'Arrêter' : 'Activer';
  return (
    <>
      <Button variant="secondary" size="sm" className="min-h-6 max-md:h-11" loading={changer.isPending} aria-label={`${geste} ${nom}`} onClick={() => (actif ? setConfirmer(true) : changer.mutate(true))}>{geste}</Button>
      {changer.isError ? <span role="alert" className="block text-sm md:text-xs text-rose-700">{messageApiLisible(changer.error) ?? 'Le changement n’a pas été enregistré.'}</span> : null}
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

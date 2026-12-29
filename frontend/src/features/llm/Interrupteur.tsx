/** Arrêter ou remettre en service une ligne (relais, rotation). Le droit est celui que le serveur exige sur la route. */
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { Button } from '@/components/ui';
import { api, messageApiLisible } from '@/lib/api';
import { useMesPermissions } from '@/lib/permissions';

export function Interrupteur({ url, nom, actif, droit, cle }: { url: string; nom: string; actif: boolean; droit: 'proxies.config' | 'llm.config'; cle: string }) {
  const qc = useQueryClient();
  const { permissions } = useMesPermissions();
  const changer = useMutation({
    mutationFn: async () => { await api.put<unknown>(url, { enabled: !actif }); },
    onSettled: () => qc.invalidateQueries({ queryKey: [cle] }),
  });
  if (!permissions.has(droit)) return null;
  const geste = actif ? 'Arrêter' : 'Activer';
  return (
    <>
      <Button variant="secondary" size="sm" className="min-h-6 max-md:h-11" loading={changer.isPending} aria-label={`${geste} ${nom}`} onClick={() => changer.mutate()}>{geste}</Button>
      {changer.isError ? <span role="alert" className="block text-sm md:text-xs text-rose-700">{messageApiLisible(changer.error) ?? 'Le changement n’a pas été enregistré.'}</span> : null}
    </>
  );
}

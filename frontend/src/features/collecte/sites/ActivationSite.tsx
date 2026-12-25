/** Rendre un site actif ou le remettre en pause. « Actif » n'allume rien : les interrupteurs du serveur gardent la main, et c'est écrit. */
import { useRef } from 'react';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { Button, Card } from '@/components/ui';
import { messageApiLisible } from '@/lib/api';
import { changerReglages, useDroitsSites } from './api';
import type { SiteReglages } from './types';

const sansCode = (m: string) => m.replace(/ \([A-Z0-9_]+\)/g, '');

export function ActivationSite({ site }: { site: SiteReglages }) {
  const qc = useQueryClient();
  const droits = useDroitsSites();
  const parti = useRef(false);
  const actif = site.statut === 'actif';
  const changer = useMutation({
    mutationFn: (statut: 'actif' | 'en_pause') => changerReglages(site.id, { statut }),
    onSettled: () => {
      parti.current = false;
      void qc.invalidateQueries({ queryKey: ['collecte-sites'] });
      return qc.invalidateQueries({ queryKey: ['collecte-site', site.id] });
    },
  });
  if (site.statut === 'archive') return null;
  const refus = (droits.panne ? 'Vos droits ne sont pas connus pour l’instant : rechargez la page.' : droits.motif('scraping.config', droits.regler))
    ?? (actif || site.activation_refus === null ? null
      : site.activation_refus === undefined ? 'Le serveur ne dit pas si ce site peut devenir actif : rechargez la page.'
        : `Ce site ne peut pas encore devenir actif : ${site.activation_refus}.`);
  const bloque = !droits.regler || refus !== null;
  const erreurs = (changer.error as { response?: { data?: { erreurs?: Record<string, string> } } } | null)?.response?.data?.erreurs;
  return (
    <Card padding="md" role="group" aria-label="Activation du site">
      <div className="flex flex-wrap items-center gap-3">
        <Button
          variant={actif ? 'secondary' : 'primary'} disabled={bloque} loading={changer.isPending}
          aria-describedby={refus ? 'motif-activation regle-activation' : 'regle-activation'}
          onClick={() => { if (!parti.current) { parti.current = true; changer.mutate(actif ? 'en_pause' : 'actif'); } }}
        >
          {actif ? 'Mettre le site en pause' : 'Rendre le site actif'}
        </Button>
        {refus ? <p id="motif-activation" className="min-w-0 flex-1 basis-60 text-sm text-slate-700">{refus}</p> : null}
      </div>
      <p id="regle-activation" className="mt-2 text-sm text-slate-600">
        « Actif » n’allume rien : le site devient seulement lisible par une collecte réelle.{' '}
        {site.reel_ouvert ? 'L’interrupteur général est ouvert sur le serveur : un site actif peut être lu, dans ses heures et ses plafonds.' : 'L’interrupteur général est fermé sur le serveur : aucun site n’est lu, même actif.'}
        {actif ? ' La pause vaut pour les prochains passages ; un passage déjà en cours s’arrête dans « Passages ».' : ''}
      </p>
      {changer.isError ? <p role="alert" className="mt-2 text-sm text-rose-700">{erreurs ? sansCode(Object.values(erreurs).join(' ')) : messageApiLisible(changer.error) ?? 'Le site n’a pas changé d’état.'}</p> : null}
      {changer.isSuccess ? <p role="status" className="mt-2 text-sm text-emerald-800">{changer.variables === 'actif' ? 'Le site est actif.' : 'Le site est en pause.'}</p> : null}
    </Card>
  );
}

/**
 * Carte « Étiquettes (propres au CRM, non synchronisées) » de la fiche
 * entreprise. Ajout et retrait passent par l'action de masse existante
 * (`/companies/tags/bulk`) à un seul élément. Retirer une étiquette retire le
 * LIEN avec cette entreprise, jamais l'étiquette elle-même.
 */
import { useState } from 'react';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { toast } from 'sonner';

import { Button, Card, CardEyebrow, CardHeader, CardTitle, SiDroit } from '@/components/ui';
import { api, messageApiLisible } from '@/lib/api';
import { useMesPermissions } from '@/lib/permissions';
import { nomEtiquette } from '@/lib/etiquettes';
import { ChoixEtiquette, type EtiquetteProposee } from './ChoixEtiquette';

export interface EtiquetteFiche {
  id: number;
  slug: string;
  name: string;
  is_locked?: boolean;
}

export function EtiquettesCard({
  companyId,
  etiquettes,
}: {
  companyId: number;
  etiquettes: EtiquetteFiche[];
}) {
  const queryClient = useQueryClient();
  const lectureSeule = useMesPermissions().refuse('modifier');
  const [choix, setChoix] = useState<EtiquetteProposee | null>(null);

  const modifier = useMutation({
    mutationFn: async ({ slug, action }: { slug: string; action: 'add' | 'remove' }) =>
      (await api.post<{ modifiees: number }>('/companies/tags/bulk', { ids: [companyId], tag: slug, action })).data,
    onSuccess: (resultat, { action }) => {
      setChoix(null);
      if (resultat.modifiees === 0) toast.error('Rien n’a changé. Rechargez la fiche.');
      else toast.success(action === 'add' ? 'Étiquette ajoutée.' : 'Étiquette retirée.');
      void queryClient.invalidateQueries({ queryKey: ['company', String(companyId)] });
      void queryClient.invalidateQueries({ queryKey: ['company', companyId] });
      void queryClient.invalidateQueries({ queryKey: ['companies'] });
    },
    onError: (e: unknown) => {
      toast.error(messageApiLisible(e) ?? 'L’opération a échoué.');
    },
  });

  const posees = new Set(etiquettes.map((t) => t.slug));

  return (
    <Card padding="md">
      <CardHeader>
        <div>
          <CardEyebrow>Propres au CRM</CardEyebrow>
          <CardTitle>Étiquettes (propres au CRM, non synchronisées)</CardTitle>
        </div>
      </CardHeader>

      {etiquettes.length === 0 ? (
        <p className="text-sm text-slate-500 dark:text-slate-400">Aucune étiquette.</p>
      ) : (
        <ul className="flex flex-wrap gap-1.5">
          {etiquettes.map((t) => (
            <li
              key={t.id}
              className="inline-flex items-center gap-1 rounded-full bg-slate-100 px-2 py-0.5 text-xs text-slate-700 dark:bg-slate-800 dark:text-slate-200"
            >
              {nomEtiquette(t.slug, t.name)}
              {t.is_locked || lectureSeule ? null : (
                <button
                  type="button"
                  aria-label={`Retirer l'étiquette ${nomEtiquette(t.slug, t.name)}`}
                  className="rounded-full text-slate-500 hover:text-rose-600 focus-visible:ring-2 focus-visible:ring-slate-400 dark:hover:text-rose-400"
                  disabled={modifier.isPending}
                  onClick={() => modifier.mutate({ slug: t.slug, action: 'remove' })}
                >
                  ×
                </button>
              )}
            </li>
          ))}
        </ul>
      )}

      <SiDroit droit="modifier">
      <div className="mt-3 flex items-start gap-2">
        <ChoixEtiquette valeur={choix} onChange={setChoix} posees={posees} />
        <Button
          variant="secondary"
          size="md"
          disabled={choix === null}
          loading={modifier.isPending}
          onClick={() => { if (choix !== null) modifier.mutate({ slug: choix.slug, action: 'add' }); }}
        >
          Ajouter
        </Button>
      </div>
      </SiDroit>
    </Card>
  );
}

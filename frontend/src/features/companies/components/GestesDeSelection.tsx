/**
 * Deux gestes sur les fiches cochées : changer l'étape (`/crm/bulk`, console ouverte) et enrichir
 * (`/companies/bulk-enrich`). Chacun se confirme avec le nombre de fiches, puis dit ce qui a été fait.
 */
import { useState } from 'react';
import { useMutation, useQueryClient } from '@tanstack/react-query';

import { Button, Confirmation, SiDroit } from '@/components/ui';
import { LIFECYCLE_LABELS } from '@/features/crm-console/types';
import { useConsoleFeatures } from '@/features/crm-console/useConsoleFeatures';
import { api, messageApiLisible } from '@/lib/api';

interface BilanEtape {
  updated: number;
  matched: number;
  unchanged: number[];
  refused_regressions: unknown[];
}

const fiches = (n: number) => `${n} fiche${n > 1 ? 's' : ''}`;

function phraseEtape(b: BilanEtape, demandees: number, etape: string): string {
  const absentes = demandees - b.matched;
  const gardees = b.refused_regressions.length;
  return [
    b.updated === 0 ? 'Aucune fiche modifiée.' : `${fiches(b.updated)} passée${b.updated > 1 ? 's' : ''} à « ${etape} ».`,
    b.unchanged.length > 0 ? `${b.unchanged.length} déjà à cette étape.` : '',
    gardees > 0 ? `${gardees} gardée${gardees > 1 ? 's' : ''} : en groupe, une étape ne recule pas.` : '',
    absentes > 0 ? `${absentes} introuvable${absentes > 1 ? 's' : ''}.` : '',
  ].filter(Boolean).join(' ');
}

export function GestesDeSelection({ ids, onFait, onRefus }: { ids: number[]; onFait: (message: string) => void; onRefus: (message: string) => void }) {
  const queryClient = useQueryClient();
  const console2 = useConsoleFeatures().console_v2;
  const [etape, setEtape] = useState<keyof typeof LIFECYCLE_LABELS | ''>('');
  const [aConfirmer, setAConfirmer] = useState<'etape' | 'enrichir' | null>(null);

  const geste = useMutation({
    mutationFn: async (quoi: 'etape' | 'enrichir') => {
      if (quoi === 'enrichir') {
        const { data } = await api.post<{ queued: number; recentes?: number }>('/companies/bulk-enrich', { ids });
        const recentes = data.recentes ?? 0;
        const ecartees = ids.length - data.queued - recentes;
        return [
          data.queued === 0 ? 'Aucun enrichissement demandé.' : `Enrichissement demandé pour ${fiches(data.queued)}.`,
          ecartees > 0 ? `${ecartees} écartée${ecartees > 1 ? 's' : ''} : introuvable${ecartees > 1 ? 's' : ''} ou protégée${ecartees > 1 ? 's' : ''}.` : '',
          recentes > 0 ? `${recentes} non relancée${recentes > 1 ? 's' : ''} : enrichie${recentes > 1 ? 's' : ''} il y a moins d’une heure.` : '',
        ].filter(Boolean).join(' ');
      }
      const { data } = await api.post<BilanEtape>('/crm/bulk', { entity: 'company', ids, action: 'set_lifecycle', params: { stage: etape } });
      return phraseEtape(data, ids.length, etape === '' ? '' : LIFECYCLE_LABELS[etape]);
    },
    onSuccess: (message) => {
      onFait(message);
      void queryClient.invalidateQueries({ queryKey: ['companies'] });
    },
    onError: (e: unknown) => onRefus(messageApiLisible(e) ?? 'L’opération a échoué.'),
    onSettled: () => setAConfirmer(null),
  });

  return (
    <SiDroit droit="modifier">
      {console2 ? (
        <>
          <select
            aria-label="Nouvelle étape"
            value={etape}
            onChange={(e) => setEtape(e.target.value as keyof typeof LIFECYCLE_LABELS | '')}
            className="h-8 rounded-lg bg-white px-2 text-sm max-md:text-base text-slate-900 ring-1 ring-slate-200"
          >
            <option value="">Étape…</option>
            {Object.entries(LIFECYCLE_LABELS).map(([code, libelle]) => <option key={code} value={code}>{libelle}</option>)}
          </select>
          <Button size="sm" variant="secondary" disabled={etape === '' || geste.isPending} onClick={() => setAConfirmer('etape')}>
            Changer l’étape
          </Button>
        </>
      ) : null}
      <Button size="sm" variant="secondary" disabled={geste.isPending} onClick={() => setAConfirmer('enrichir')}>
        Enrichir
      </Button>
      {aConfirmer !== null ? (
        <Confirmation
          titre={aConfirmer === 'etape' ? 'Changer l’étape ?' : 'Enrichir ces fiches ?'}
          libelle={aConfirmer === 'etape' ? 'Changer l’étape' : 'Enrichir'}
          destructif={false}
          enCours={geste.isPending}
          horsLigne={geste.isPaused}
          onFermer={() => setAConfirmer(null)}
          onConfirmer={() => geste.mutate(aConfirmer)}
        >
          <p>
            {aConfirmer === 'etape' && etape !== ''
              ? `${fiches(ids.length)} passeront à « ${LIFECYCLE_LABELS[etape]} ». Une fiche plus avancée garde son étape.`
              : `Une recherche d’informations sera lancée sur ${fiches(ids.length)}. Des services payants peuvent être appelés.`}
          </p>
        </Confirmation>
      ) : null}
    </SiDroit>
  );
}

/**
 * Bloc « Relation » de la fiche entreprise (chantier B, 2026-10-01) : le type
 * de relation et l'étape, modifiables À LA MAIN (`PUT /companies/{id}/relation`,
 * droit `companies.update`, tracé côté serveur), et la joignabilité calculée
 * (chantier D).
 *
 * Une saisie manuelle marque la fiche : l'import du statut de relation
 * (`crm:relations:importer`) ne la touchera plus.
 *
 * La saisie garde la version de la fiche au PREMIER changement (t3) : une fiche relue entre-temps ne l'efface pas et ne la rajeunit pas ;
 * le serveur la refuse alors (409) et l'écran propose de recharger.
 */
import { useState } from 'react';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { toast } from 'sonner';

import { Button, Card, CardEyebrow, CardHeader, CardTitle, FicheModifieeAilleurs, useAvantDePerdre } from '@/components/ui';
import { api } from '@/lib/api';
import { enteteVersion, estConflitDeVersion } from '@/lib/version';
import { JOIGNABILITES } from '@/lib/referentiels.generated';
import {
  LIFECYCLE_LABELS,
  RELATION_TYPE_LABELS,
  type LifecycleStage,
  type RelationType,
} from '@/features/crm-console/types';
import { useMesPermissions } from '@/lib/permissions';

const SELECT_CLASSES =
  'w-full rounded-lg bg-white px-3 py-2 text-sm max-md:text-base text-slate-900 ring-1 ring-slate-200 focus:outline-none focus:ring-2 focus:ring-slate-300 dark:bg-slate-900 dark:text-white dark:ring-slate-700';

export interface RelationCardProps {
  companyId: number;
  relationType: RelationType;
  lifecycleStage: LifecycleStage;
  saisieManuelleLe: string | null | undefined;
  joignabilite: string | null | undefined;
  version: string | null | undefined;
}

function statutErreur(err: unknown): number | undefined {
  return (err as { response?: { status?: number } }).response?.status;
}

export function RelationCard({ companyId, relationType, lifecycleStage, saisieManuelleLe, joignabilite, version }: RelationCardProps) {
  const qc = useQueryClient();
  const lectureSeule = useMesPermissions().refuse('modifier');
  const lue = { type: relationType, etape: lifecycleStage, version };
  const [saisie, setSaisie] = useState<typeof lue | null>(null);
  const { type, etape } = saisie ?? lue;

  useAvantDePerdre(saisie !== null && (saisie.type !== lue.type || saisie.etape !== lue.etape));

  const relireFiche = async () => {
    await qc.invalidateQueries({ queryKey: ['company', String(companyId)] });
    setSaisie(null);
  };
  const recharger = useMutation({ mutationFn: relireFiche, onSuccess: () => enregistrer.reset() });
  const enregistrer = useMutation({
    mutationFn: async (): Promise<void> => {
      await api.put(`/companies/${companyId}/relation`, { relation_type: type, lifecycle_stage: etape }, enteteVersion((saisie ?? lue).version));
    },
    // La fiche relue d'abord, la saisie rendue ensuite : le bouton reste occupé, un second clic n'enverrait pas l'ancienne version.
    onSuccess: async () => {
      toast.success('Relation enregistrée');
      await relireFiche();
    },
    onError: (err: unknown) => {
      if (estConflitDeVersion(err)) return;
      if (statutErreur(err) === 403) {
        toast.error('Droit insuffisant (lecture seule)');
        return;
      }
      toast.error('Enregistrement impossible');
    },
  });

  const modifie = type !== relationType || etape !== lifecycleStage;
  const libelleJoignabilite = JOIGNABILITES.find((j) => j.code === joignabilite)?.libelle ?? 'Non calculée';

  return (
    <Card padding="md">
      <CardHeader>
        <div>
          <CardEyebrow>Relation</CardEyebrow>
          <CardTitle>Type et étape</CardTitle>
        </div>
      </CardHeader>
      <div className="space-y-3 text-sm">
        <label className="block">
          <span className="mb-1 inline-block text-xs font-semibold uppercase tracking-wider text-slate-500 dark:text-slate-400">
            Type de relation
          </span>
          <select
            aria-label="Type de relation"
            className={SELECT_CLASSES}
            disabled={lectureSeule || enregistrer.isPending}
            value={type}
            onChange={(e) => setSaisie({ ...(saisie ?? lue), type: e.target.value as RelationType })}
          >
            {(Object.keys(RELATION_TYPE_LABELS) as RelationType[]).map((code) => (
              <option key={code} value={code}>{RELATION_TYPE_LABELS[code]}</option>
            ))}
          </select>
        </label>
        <label className="block">
          <span className="mb-1 inline-block text-xs font-semibold uppercase tracking-wider text-slate-500 dark:text-slate-400">
            Étape
          </span>
          <select
            aria-label="Étape"
            className={SELECT_CLASSES}
            disabled={lectureSeule || enregistrer.isPending}
            value={etape}
            onChange={(e) => setSaisie({ ...(saisie ?? lue), etape: e.target.value as LifecycleStage })}
          >
            {(Object.keys(LIFECYCLE_LABELS) as LifecycleStage[]).map((code) => (
              <option key={code} value={code}>{LIFECYCLE_LABELS[code]}</option>
            ))}
          </select>
        </label>
        <p className="text-sm text-slate-500 dark:text-slate-400">
          {saisieManuelleLe
            ? `Posée à la main le ${new Date(saisieManuelleLe).toLocaleString('fr-FR')} : l’import ne la modifiera plus.`
            : 'Jamais posée à la main : l’import du site peut la faire progresser, jamais reculer.'}
        </p>
        {estConflitDeVersion(enregistrer.error) ? <FicheModifieeAilleurs enCours={recharger.isPending} onRecharger={() => recharger.mutate()} /> : null}
        <Button
          droit="modifier"
          variant="secondary"
          size="md"
          full
          disabled={!modifie}
          loading={enregistrer.isPending}
          onClick={() => enregistrer.mutate()}
        >
          Enregistrer
        </Button>
        <div className="border-t border-slate-100 pt-3 dark:border-slate-800">
          <span className="text-xs font-semibold uppercase tracking-wider text-slate-500 dark:text-slate-400">
            Joignabilité
          </span>
          <div className="mt-1 text-slate-900 dark:text-white">{libelleJoignabilite}</div>
        </div>
      </div>
    </Card>
  );
}

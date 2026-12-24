import { useMutation } from '@tanstack/react-query';
import { toast } from 'sonner';
import { Button } from '@/components/ui';
import { messageExport } from '@/lib/api';
import { telechargerBlob } from '@/features/listes/listes';
import { SELECTION_MAX, exporterSelection } from './exporterSelection';

/** « Exporter la sélection » : un CSV des seules fiches cochées. */
export function ExporterLaSelection({ ids }: { ids: readonly number[] }) {
  const export_ = useMutation({
    mutationFn: () => exporterSelection(ids),
    onSuccess: (fichier) => {
      telechargerBlob(`entreprises-selection-${ids.length}.csv`, fichier);
      toast.success(`Export prêt : ${ids.length} fiche${ids.length > 1 ? 's' : ''}.`);
    },
    onError: (e) => toast.error(messageExport(e, 'L’export a échoué. Réessayez dans un instant.')),
  });
  return (
    <Button
      size="sm"
      variant="secondary"
      loading={export_.isPending}
      disabled={ids.length === 0 || ids.length > SELECTION_MAX}
      onClick={() => export_.mutate()}
    >
      Exporter la sélection
    </Button>
  );
}

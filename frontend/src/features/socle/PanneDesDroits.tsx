/** Recette V3-V4, R8 — la lecture des droits a échoué : la page reste fermée, l'écran dit la panne et permet de réessayer. */
import { useRouter } from '@tanstack/react-router';
import { PageHeader, QueryErrorState } from '@/components/ui';
import type { DroitsIllisibles } from './exigerProduit';

export function PanneDesDroits({ erreur }: { erreur: DroitsIllisibles }) {
  const router = useRouter();
  return (
    <div>
      <PageHeader title="Page indisponible pour l’instant" />
      {/* `invalidate` rejoue la garde de la route : la page ne s'ouvre que si le serveur répond « oui ». */}
      <QueryErrorState error={erreur.origine} contexte="les droits de votre espace" onRetry={() => void router.invalidate()} />
    </div>
  );
}

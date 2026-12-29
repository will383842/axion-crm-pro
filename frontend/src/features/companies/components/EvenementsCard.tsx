/**
 * Bloc « Événements et démarche » de la fiche entreprise : les événements
 * qu'organise cette fiche et l'état de la démarche du responsable sur chacun.
 * Invisible pour une fiche qui n'organise rien — la quasi-totalité.
 */
import { useQuery } from "@tanstack/react-query";
import { Link } from "@tanstack/react-router";

import { Card, CardEyebrow, CardHeader, CardTitle, QueryErrorState } from "@/components/ui";
import { api, qualifierErreur } from "@/lib/api";
import type { EvenementResume } from "@/features/evenements/EvenementsPage";
import { Pastille } from "@/features/evenements/Pastille";
import {
  INTERVENTIONS,
  PARTICIPATIONS,
  libelle,
  quand,
  tonIntervention,
} from "@/features/evenements/libelles";

export function EvenementsCard({ companyId }: { companyId: number }) {
  const { data, error, refetch } = useQuery({
    queryKey: ["evenements-entreprise", companyId],
    queryFn: async () =>
      (await api.get<{ data: EvenementResume[] }>(`/companies/${companyId}/evenements`)).data.data,
  });

  // Une panne n'est pas « cette fiche n'organise rien » : on la dit (V1-11).
  if (error !== null && data === undefined) {
    // Un 403 n'est pas une panne : ce bloc est facultatif, pas d'alarme sur chaque
    // fiche, une ligne discrète suffit (la route n'a en pratique que les droits
    // de lecture de la fiche, donc ce cas reste exceptionnel).
    if (qualifierErreur(error).status === 403) {
      return (
        <p className="px-1 text-sm text-slate-500" data-testid="evenements-droits-limites">
          Événements : droits limités sur cette fiche.
        </p>
      );
    }
    return (
      <Card padding="md">
        <QueryErrorState error={error} contexte="les événements de cette fiche" onRetry={() => void refetch()} />
      </Card>
    );
  }

  if (!data || data.length === 0) return null;

  return (
    <Card padding="md">
      <CardHeader>
        <div>
          <CardEyebrow>Organisateur</CardEyebrow>
          <CardTitle>Événements et démarche</CardTitle>
        </div>
      </CardHeader>
      <ul className="mt-2 divide-y divide-slate-100">
        {data.map((e) => (
          <li key={e.id} className="py-2 text-sm">
            <Link
              to="/evenements/$eventId"
              params={{ eventId: String(e.id) }}
              className="font-medium text-brand-600 hover:underline"
            >
              {e.nom}
            </Link>
            <div className="text-xs text-slate-500">{quand(e)}</div>
            <div className="mt-1 flex flex-wrap gap-1">
              <Pastille ton="gris">{libelle(PARTICIPATIONS, e.participation)}</Pastille>
              <Pastille ton={tonIntervention(e.intervention)}>
                {libelle(INTERVENTIONS, e.intervention)}
              </Pastille>
            </div>
          </li>
        ))}
      </ul>
    </Card>
  );
}

/**
 * LOT 4 — « Campagnes en cours » et « Réponses sur 30 jours » de l'Accueil (maquette validée, PR #960).
 * Mêmes appels que l'écran Campagnes (`useCampagnes`) et que les Résultats (`/envoi/resultats/courbe`).
 * Aucun montant ; la carte mène à la fiche de la campagne.
 */
import { Link } from '@tanstack/react-router';
import { useQuery } from '@tanstack/react-query';
import { Card, EmptyState, QueryErrorState, Skeleton } from '@/components/ui';
import { api } from '@/lib/api';
import { personnesTouchees } from '@/features/envoi/campagnes/composants/libelles';
import { useCampagnes } from '@/features/envoi/campagnes/api';
import type { components } from '@/features/envoi/api/pilotage';

type Courbe = components['schemas']['CourbeResultats'];

const nb = (n: number): string => n.toLocaleString('fr-FR');

export function CourbeReponses() {
  const { data, isPending, isError } = useQuery({
    queryKey: ['envoi', 'resultats', 'courbe', 'accueil'],
    queryFn: async ({ signal }) => (await api.get<Courbe>('/envoi/resultats/courbe', { signal })).data,
    retry: false,
  });
  if (isPending) return <Skeleton className="h-24 w-full" />;
  if (isError) return <p className="text-sm text-slate-500">Courbe indisponible pour le moment.</p>;
  const points = data.data;
  const total = points.reduce((s, p) => s + p.reponses, 0);
  const max = Math.max(1, ...points.map((p) => p.reponses));
  const largeur = 100 / Math.max(1, points.length);
  return (
    <svg role="img" aria-label={`Réponses sur 30 jours : ${nb(total)} au total`} viewBox="0 0 100 40" preserveAspectRatio="none" className="h-24 w-full">
      {points.map((p, i) => {
        const h = (p.reponses / max) * 38;
        return <rect key={p.jour} x={i * largeur + largeur * 0.15} y={40 - h} width={largeur * 0.7} height={h} className="fill-brand-600" />;
      })}
    </svg>
  );
}

export function CampagnesEnCours() {
  const { data, isPending, isError, error, refetch } = useCampagnes('');
  const enCours = data?.data.filter((c) => c.statut === 'en_cours') ?? [];
  return (
    <section aria-labelledby="titre-campagnes-en-cours" className="flex flex-col gap-3.5">
      <h2 id="titre-campagnes-en-cours" className="text-lg font-bold text-slate-900">
        Campagnes en cours
      </h2>
      {isPending ? (
        <Skeleton className="h-20 w-full" />
      ) : isError ? (
        <QueryErrorState error={error} contexte="les campagnes" onRetry={() => void refetch()} />
      ) : enCours.length === 0 ? (
        <Card padding="lg">
          <EmptyState title="Aucune campagne en cours." description="Lancez une campagne pour la suivre ici." />
        </Card>
      ) : (
        <div className="grille-auto gap-4 [--grille-min:18rem]">
          {enCours.map((c) => (
            <Link key={c.id} to="/envoi/campagnes/$campagneId" params={{ campagneId: c.id }} className="rounded-2xl bg-white p-5 ring-1 ring-slate-200/70 hover:ring-brand-600">
              <span className="block font-semibold text-slate-900">{c.nom}</span>
              <span className="text-sm text-slate-500">
                {`${personnesTouchees(c.touches, c.total)} · ${nb(c.reponses)} ${c.reponses > 1 ? 'réponses' : 'réponse'} · ${nb(c.reponses_interessees)} ${c.reponses_interessees > 1 ? 'intéressés' : 'intéressé'}`}
              </span>
            </Link>
          ))}
        </div>
      )}
      <Card padding="lg">
        <h3 className="mb-2 text-sm font-medium text-slate-500">Réponses sur 30 jours</h3>
        <CourbeReponses />
      </Card>
    </section>
  );
}

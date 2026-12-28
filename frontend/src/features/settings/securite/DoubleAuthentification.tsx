/** L'entrée de « Mon compte » vers la double authentification : son état, et le geste pour l'activer (écran `/2fa`). */
import { useQuery } from '@tanstack/react-query';
import { Link } from '@tanstack/react-router';
import { ShieldCheck } from 'lucide-react';
import { Card, CardEyebrow, CardHeader, CardTitle, QueryErrorState, Skeleton, StatusPill } from '@/components/ui';
import { api } from '@/lib/api';
import { ConsignePerte } from '@/features/auth/ConsignePerte';

interface ReponseMoi {
  two_factor_method?: 'email' | 'totp' | null;
  roles?: string[];
  /** La démo l'annonce ici. */
  user?: { two_factor_method?: 'email' | 'totp' | null; totp_enabled_at?: string | null };
}

export function DoubleAuthentification() {
  const moi = useQuery({
    queryKey: ['compte', 'double-authentification'],
    queryFn: async () => (await api.get<ReponseMoi>('/auth/me')).data,
    retry: false,
    // Toujours relue : on revient ici juste après l'avoir activée.
    refetchOnMount: 'always',
  });
  const methode = moi.data?.two_factor_method ?? moi.data?.user?.two_factor_method ?? (moi.data?.user?.totp_enabled_at ? 'totp' : null);

  return (
    <Card>
      <CardHeader className="flex-wrap">
        <div>
          <CardEyebrow>Sécurité</CardEyebrow>
          <CardTitle className="mt-1 text-lg font-bold">Double authentification</CardTitle>
        </div>
        {moi.data === undefined ? null : <StatusPill tone={methode === null ? 'neutral' : 'success'}>{methode === null ? 'Non activée' : 'Activée'}</StatusPill>}
      </CardHeader>
      {moi.error !== null && moi.data === undefined ? (
        <QueryErrorState error={moi.error} contexte="l’état de la double authentification" onRetry={() => void moi.refetch()} />
      ) : moi.data === undefined ? (
        <Skeleton className="h-12 w-full" />
      ) : methode === 'email' ? (
        <p className="text-sm text-slate-600">À chaque connexion, un code vous est envoyé par e-mail.</p>
      ) : methode === 'totp' ? (
        <>
          <p className="mb-2 text-sm text-slate-600">À chaque connexion, vous saisissez le code affiché par votre application d’authentification.</p>
          <ConsignePerte proprietaire={moi.data.roles?.includes('owner') === true} />
        </>
      ) : (
        <>
          <p className="mb-4 text-sm text-slate-600">
            En plus du mot de passe, un code à 6 chiffres affiché par une application sur votre téléphone. Même avec votre mot de passe, personne d’autre ne peut alors entrer.
          </p>
          <Link to="/2fa" className="inline-flex min-h-11 items-center gap-2 rounded-lg bg-produit px-4 text-sm font-medium text-white shadow-produit hover:bg-produit-fonce md:min-h-9">
            <ShieldCheck className="h-4 w-4" aria-hidden /> Activer la double authentification
          </Link>
        </>
      )}
    </Card>
  );
}

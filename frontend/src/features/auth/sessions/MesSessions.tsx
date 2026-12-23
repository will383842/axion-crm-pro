/** CRM v2 · L8-08 — mes dernières connexions et « Déconnecter mes autres appareils ». Aucune adresse IP. */
import { useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { Button, Card, CardEyebrow, CardHeader, CardTitle, QueryErrorState, Skeleton } from '@/components/ui';
import { api } from '@/lib/api';
import { dateFr } from '@/features/origines/libelles';
import { ConfirmerDeconnexion } from './ConfirmerDeconnexion';

interface Connexion { id: number; le: string; methode: string | null; appareil: string | null }

const METHODES: Record<string, string> = { mot_de_passe: 'mot de passe', lien_magique: 'lien reçu par e-mail' };

export function MesSessions() {
  const [confirmer, setConfirmer] = useState(false);
  const q = useQuery({
    queryKey: ['auth', 'connexions'],
    queryFn: async () => (await api.get<{ data: Connexion[] }>('/auth/connexions')).data.data,
    retry: false,
  });

  return (
    <Card>
      <CardHeader className="flex-wrap">
        <div>
          <CardEyebrow>Sécurité</CardEyebrow>
          <CardTitle className="mt-1 text-lg font-bold">Mes connexions</CardTitle>
        </div>
        <Button variant="secondary" onClick={() => setConfirmer(true)}>Déconnecter mes autres appareils</Button>
      </CardHeader>
      <p className="mb-4 text-sm text-slate-600">
        Vos 30 dernières connexions au plus. Une tentative arrêtée au code de vérification y figure aussi. Si vous n’en reconnaissez pas une, déconnectez vos autres appareils et changez votre mot de passe.
      </p>
      {q.error !== null && q.data === undefined ? (
        <QueryErrorState error={q.error} contexte="vos connexions" onRetry={() => void q.refetch()} />
      ) : q.isPending ? (
        <Skeleton className="h-24 w-full" />
      ) : q.data.length === 0 ? (
        <p className="text-sm text-slate-600">Aucune connexion enregistrée pour l’instant.</p>
      ) : (
        <ul className="max-h-80 divide-y divide-slate-100 overflow-y-auto" aria-label="Mes connexions" tabIndex={0}>
          {q.data.map((c) => (
            <li key={c.id} className="py-3">
              <p className="text-sm font-medium text-slate-900">{c.appareil ?? 'Appareil inconnu'}</p>
              <p className="text-xs text-slate-600">{dateFr(c.le, true)}{c.methode === null ? '' : ` · ${METHODES[c.methode] ?? c.methode}`}</p>
            </li>
          ))}
        </ul>
      )}
      {confirmer ? (
        <ConfirmerDeconnexion
          titre="Déconnecter vos autres appareils ?"
          description="Toutes vos autres sessions seront fermées. Celle-ci reste ouverte."
          succes="Vos autres sessions sont fermées."
          geste={() => api.post('/auth/sessions/fermer-toutes')}
          onClose={() => setConfirmer(false)}
        />
      ) : null}
    </Card>
  );
}

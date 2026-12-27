/**
 * La session ouverte a-t-elle tout franchi ? `/auth/me` répond aussi quand la double authentification est attendue :
 * on lit donc ensuite une route qui l'exige. `validateStatus` : un 401 ou un 403 revient comme une réponse, sans
 * passer par l'intercepteur qui renverrait vers `/2fa` — le lien « retour à la connexion » doit rester utilisable.
 */
import { api } from '@/lib/api';

export async function sessionComplete(signal?: AbortSignal): Promise<boolean> {
  const options = { validateStatus: () => true, timeout: 5_000, ...(signal ? { signal } : {}) };
  try {
    const moi = await api.get<{ user?: { id?: unknown } }>('/auth/me', options);
    if (moi.status !== 200 || !moi.data?.user?.id) return false;
    return (await api.get('/config/features', options)).status === 200;
  } catch {
    return false;
  }
}

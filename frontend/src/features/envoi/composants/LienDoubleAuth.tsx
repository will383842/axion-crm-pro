/** Refus « activez la double authentification » : le lien qui permet de le faire, à côté du message. Rien pour toute autre erreur. */
import { isAxiosError } from 'axios';
import { Link } from '@tanstack/react-router';

export function LienDoubleAuth({ erreur }: { erreur: unknown }) {
  if (!isAxiosError(erreur) || (erreur.response?.data as { error?: string } | undefined)?.error !== 'double_auth_requise') return null;
  return <Link to="/2fa" className="mt-1 block font-medium underline">Activer la double authentification</Link>;
}

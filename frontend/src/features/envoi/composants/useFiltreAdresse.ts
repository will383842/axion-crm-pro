/** Un filtre gardé dans l'adresse : le retour arrière et le rechargement le retrouvent. Une valeur inconnue vaut le défaut. */
import { useNavigate, useSearch } from '@tanstack/react-router';

export function useFiltreAdresse<T extends string>(cle: string, valeurs: readonly T[], defaut: T): [T, (v: T) => void] {
  const recherche: Record<string, unknown> = useSearch({ strict: false });
  const navigate = useNavigate();
  const brute = recherche[cle];
  const lue = valeurs.find((v) => v === String(brute)) ?? defaut;
  const poser = (v: T) => {
    void navigate({ to: '.', search: ((p: Record<string, unknown>) => ({ ...p, [cle]: v === defaut ? undefined : v })) as never, replace: true });
  };
  return [lue, poser];
}

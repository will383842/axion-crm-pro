/**
 * V1-31 — le filtre « Pays » n'a plus de liste codée : les pays proposés sont
 * ceux que l'espace possède réellement (`GET /companies/pays`, cloisonné par
 * espace). Un pays apparaît dès qu'une fiche le porte, sans changer le code.
 * Les noms viennent du navigateur (`Intl.DisplayNames`), pas d'un tableau.
 */
import { useQuery } from '@tanstack/react-query';
import { api } from '@/lib/api';
import { relireSiInconnu } from '@/lib/lecture';
import type { OptionReferentiel } from '@/lib/prospection-referentiels';

export interface PaysPresent {
  code: string;
  count: number;
}

export const CLE_PAYS = ['companies', 'pays'] as const;

/** Le serveur compte encore : la liste n'est pas vide, elle est à redemander. */
class CalculEnCours extends Error {}

export async function chargerPays(): Promise<PaysPresent[]> {
  const { data } = await api.get<{ data?: unknown; calcul_en_cours?: boolean }>('/companies/pays');
  if (data.calcul_en_cours === true) throw new CalculEnCours();
  // Une réponse mal formée ne casse pas l'écran : elle ne propose simplement aucun pays.
  if (!Array.isArray(data.data)) return [];
  return (data.data as Partial<PaysPresent>[]).filter(
    (p): p is PaysPresent => typeof p.code === 'string' && /^[A-Z]{2}$/.test(p.code) && typeof p.count === 'number',
  );
}

/** Nom du pays dans la langue de l'écran ; le code lui-même si le navigateur l'ignore. */
export function nomDuPays(code: string, langue = 'fr'): string {
  try {
    return new Intl.DisplayNames([langue], { type: 'region' }).of(code) ?? code;
  } catch {
    return code;
  }
}

/** Les options d'un menu : « Tous pays », puis les pays présents (le pays déjà choisi y reste). */
export function optionsPays(pays: readonly PaysPresent[], choisi = ''): OptionReferentiel[] {
  const options = pays.map((p) => ({ value: p.code, label: `${nomDuPays(p.code)} (${p.count.toLocaleString('fr-FR')})` }));
  if (choisi !== '' && !options.some((o) => o.value === choisi)) {
    options.push({ value: choisi, label: nomDuPays(choisi) });
  }
  return [{ value: '', label: 'Tous pays' }, ...options];
}

export function usePaysOptions(choisi = ''): OptionReferentiel[] {
  const pays = useQuery({ queryKey: CLE_PAYS, queryFn: chargerPays, staleTime: 5 * 60_000, refetchInterval: (q) => relireSiInconnu(q.state.error instanceof CalculEnCours, q.state.errorUpdateCount) });
  return optionsPays(pays.data ?? [], choisi);
}

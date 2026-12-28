/** Département d'un code postal français, faute de mieux : la règle du serveur (`Classement::departementDuCodePostal`). Corse et outre-mer compris. */
export function departementDuCodePostal(codePostal: string | null | undefined): string | null {
  const cp = (codePostal ?? '').replace(/\s/g, '');
  if (!/^\d{5}$/.test(cp)) return null;
  if (cp.startsWith('20')) return Number(cp[2]) <= 1 ? '2A' : '2B';
  return /^9[78]/.test(cp) ? cp.slice(0, 3) : cp.slice(0, 2);
}

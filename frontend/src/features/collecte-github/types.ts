/** V4-18 — formes de `GET /collecte/github` (contrat : backend/openapi/crm/collecte-github.yaml). */
export interface ParametreGithub {
  type: 'departement' | 'departements' | 'entier' | 'booleen' | 'choix' | 'empreinte' | 'categories';
  libelle: string;
  defaut: string | null;
  min?: number;
  max?: number;
  choix?: string[];
}

export interface RunGithub {
  statut: string;
  conclusion: string | null;
  cree_le: string | null;
  branche: string | null;
}

export interface CollecteGithubFiche {
  cle: string;
  libelle: string;
  description: string;
  duree_max_minutes: number;
  cout_estime: string | null;
  parametres: Record<string, ParametreGithub>;
  runs: RunGithub[];
  erreur: { code: string; message: string } | null;
}

export interface CollectesGithubReponse {
  disponible: boolean;
  motif: 'eteint' | 'jeton_absent' | null;
  explication: string | null;
  data: CollecteGithubFiche[];
}

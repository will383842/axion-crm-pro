/**
 * Après un effacement ou une opposition : les fiches ENTREPRISE qui portent encore un numéro de la personne. Rien n'y est retiré ; un humain décide, sur la
 * fiche, avec la modification habituelle. Le numéro lui-même n'est ni reçu ni montré.
 */
import { Link } from '@tanstack/react-router';
import { Avis } from '@/features/contacts-a-valider/Cadre';

export interface FichesEntreprise { total: number; lignes: { id: number; nom: string | null }[] }

const AUCUNE: FichesEntreprise = { total: 0, lignes: [] };

/** Le bilan d'une demande traitée, tel que le serveur le rend et le garde avec elle. */
export function fichesDuBilan(brut: unknown): FichesEntreprise {
  const f = (brut as { fiches_entreprise?: Partial<FichesEntreprise> } | null | undefined)?.fiches_entreprise;
  if (!Array.isArray(f?.lignes)) return AUCUNE;
  const lignes = f.lignes.filter((l) => Number.isInteger(l?.id));
  return { lignes, total: Math.max(lignes.length, typeof f.total === 'number' ? f.total : 0) };
}

const Fiche = ({ id, nom }: { id: number; nom: string | null }) => (
  <Link to="/companies/$companyId" params={{ companyId: String(id) }} className="inline-flex min-h-8 items-center break-words underline">{nom ?? `Fiche n° ${id}`}</Link>
);

export function NumeroSurFiches({ total, lignes }: FichesEntreprise) {
  if (total === 0) return null;
  const reste = total - lignes.length;
  return (
    <Avis ton="ambre">
      <p className="font-semibold">{total > 1 ? `${total} fiches entreprise portent encore un numéro de cette personne` : '1 fiche entreprise porte encore un numéro de cette personne'}</p>
      <p>Le numéro est gardé : c’est à vous de décider de le retirer, en modifiant la fiche. Un numéro fixe peut être le standard de l’entreprise.</p>
      <ul className="mt-1 flex flex-wrap gap-x-4">{lignes.map((l) => <li key={l.id}><Fiche {...l} /></li>)}</ul>
      {reste > 0 ? <p>Et {reste} de plus, non {reste > 1 ? 'listées' : 'listée'} ici.</p> : null}
    </Avis>
  );
}

/** Dans la liste des demandes déjà traitées : ce qui a été relevé CE JOUR-LÀ, la fiche a pu changer depuis. */
export function LiensFichesEntreprise({ lignes }: FichesEntreprise) {
  if (lignes.length === 0) return null;
  return <div className="mt-1 text-xs">Numéro présent au traitement sur : <span className="inline-flex flex-wrap gap-x-2">{lignes.map((l) => <Fiche key={l.id} {...l} />)}</span></div>;
}

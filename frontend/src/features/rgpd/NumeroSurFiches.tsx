/**
 * Après un effacement ou une opposition : les fiches ENTREPRISE qui portent encore un numéro de la personne. Rien n'y est retiré ; un humain décide, sur la
 * fiche, avec la modification habituelle. Le numéro lui-même n'est ni reçu ni montré.
 */
import { Link } from '@tanstack/react-router';
import { Avis } from '@/features/contacts-a-valider/Cadre';

export interface FichesEntreprise { total: number; lignes: { id: number; nom: string | null }[]; coupee?: boolean; /** La recherche n'a pas abouti : ce n'est pas « aucune ». */ nonFaite?: boolean }

const AUCUNE: FichesEntreprise = { total: 0, lignes: [] };
const NON_FAITE = 'Fiches entreprise qui portent son numéro : recherche non faite, à vérifier à la main.';

/** Le bilan d'une demande traitée, tel que le serveur le rend et le garde avec elle. */
export function fichesDuBilan(brut: unknown): FichesEntreprise {
  const f = (brut as { fiches_entreprise?: Partial<FichesEntreprise> | null } | null | undefined)?.fiches_entreprise;
  if (f === null) return { ...AUCUNE, nonFaite: true };
  if (!Array.isArray(f?.lignes)) return AUCUNE;
  const lignes = f.lignes.filter((l) => Number.isInteger(l?.id));
  return { lignes, total: Math.max(lignes.length, typeof f.total === 'number' ? f.total : 0), coupee: f.coupee === true };
}

const Fiche = ({ id, nom }: { id: number; nom: string | null }) => (
  <Link to="/companies/$companyId" params={{ companyId: String(id) }} className="inline-flex min-h-8 items-center break-words underline">{nom ?? `Fiche n° ${id}`}</Link>
);

export function NumeroSurFiches({ total, lignes, coupee, nonFaite }: FichesEntreprise) {
  if (nonFaite) return <Avis ton="ambre"><p className="font-semibold">{NON_FAITE}</p></Avis>;
  if (total === 0) return coupee ? <Avis ton="ambre"><p className="font-semibold">{NON_FAITE}</p></Avis> : null;
  return (
    <Avis ton="ambre">
      <p className="font-semibold">{coupee ? 'Beaucoup de fiches entreprise portent encore un numéro de cette personne' : total > 1 ? `${total} fiches entreprise portent encore un numéro de cette personne` : '1 fiche entreprise porte encore un numéro de cette personne'}</p>
      <p>Le numéro est gardé : c’est à vous de décider de le retirer, en modifiant la fiche. Un numéro fixe peut être le standard de l’entreprise.</p>
      <ul className="mt-1 flex flex-wrap gap-x-4">{lignes.map((l) => <li key={l.id}><Fiche {...l} /></li>)}</ul>
      {coupee ? <p>Il y en a d’autres, non listées ici : ce numéro est sans doute un standard.</p> : null}
    </Avis>
  );
}

/** Dans la liste des demandes déjà traitées : ce qui a été relevé CE JOUR-LÀ, la fiche a pu changer depuis. */
export function LiensFichesEntreprise({ lignes, nonFaite }: FichesEntreprise) {
  if (nonFaite) return <p className="mt-1 text-xs">{NON_FAITE}</p>;
  if (lignes.length === 0) return null;
  return <div className="mt-1 text-xs">Numéro présent au traitement sur : <span className="inline-flex flex-wrap gap-x-2">{lignes.map((l) => <Fiche key={l.id} {...l} />)}</span></div>;
}

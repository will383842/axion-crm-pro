/**
 * Après un effacement : des contacts transmis sont PEUT-ÊTRE à cette personne. Le CRM n'y a rien masqué ; un humain regarde, d'où le lien direct.
 * Module éteint ou droit absent : le nombre reste dit, sans lien qui mènerait à un refus.
 */
import { Link } from '@tanstack/react-router';
import { useConsoleFeaturesQuery } from '@/features/crm-console/useConsoleFeatures';
import { Avis } from './Cadre';

/** Le bilan d'un effacement traité, tel que le serveur le rend et le garde avec la demande. */
export interface BilanEffacement { deleted?: { transmissions_a_verifier?: number }; transmissions_a_verifier_ids?: number[] }

export function lignesDuBilan(brut: unknown): { total: number; ids: number[] } {
  const b = (typeof brut === 'object' && brut !== null ? brut : {}) as BilanEffacement;
  const ids = Array.isArray(b.transmissions_a_verifier_ids) ? b.transmissions_a_verifier_ids.filter((i) => Number.isInteger(i)) : [];
  return { ids, total: Math.max(ids.length, typeof b.deleted?.transmissions_a_verifier === 'number' ? b.deleted.transmissions_a_verifier : 0) };
}

export function LignesAVerifier({ total, ids }: { total: number; ids: number[] }) {
  const { data } = useConsoleFeaturesQuery();
  if (total === 0) return null;
  const ouvert = data?.console_v2 === true && data.lectures?.a_valider === true;
  const ailleurs = total - ids.length;
  return (
    <Avis ton="ambre">
      <p className="font-semibold">{total > 1 ? `${total} contacts transmis à vérifier` : '1 contact transmis à vérifier'}</p>
      <p>{total > 1 ? 'Ils sont peut-être à quelqu’un d’autre' : 'Il est peut-être à quelqu’un d’autre'} : rien n’y a été masqué.</p>
      {ouvert ? (
        <ul className="mt-1 flex flex-wrap gap-x-4">
          {ids.map((id) => <li key={id}><Link to="/contacts-a-valider/$transmissionId" params={{ transmissionId: String(id) }} className="inline-flex min-h-8 items-center underline">Voir la transmission n° {id}</Link></li>)}
        </ul>
      ) : data !== undefined ? <p>L’écran « Contacts à valider » n’est pas ouvert : {ids.length > 0 ? `gardez ${ids.length > 1 ? 'les numéros' : 'le numéro'} ${ids.join(', ')}.` : 'ouvrez-le pour les retrouver.'}</p> : null}
      {ailleurs > 0 ? <p>{ailleurs > 1 ? `${ailleurs} ne sont pas` : '1 n’est pas'} dans cet espace.</p> : null}
    </Avis>
  );
}

/** Dans la liste des demandes déjà traitées : les mêmes liens, sur une ligne. */
export function LiensAVerifier({ ids }: { total: number; ids: number[] }) {
  const { data } = useConsoleFeaturesQuery();
  if (ids.length === 0 || data?.console_v2 !== true || data.lectures?.a_valider !== true) return null;
  return (
    <p className="mt-1 text-xs">
      À vérifier : {ids.map((id) => <Link key={id} to="/contacts-a-valider/$transmissionId" params={{ transmissionId: String(id) }} className="mr-2 inline-flex min-h-6 items-center underline" aria-label={`Voir la transmission n° ${id}`}>n° {id}</Link>)}
    </p>
  );
}

/**
 * Adresses écartées (ENV-ECARTEES) : les adresses auxquelles Envoi n'écrit plus, avec le motif (rebond définitif,
 * plainte, STOP, opposition) et le lien vers la fiche. Lecture seule : rien n'est supprimé ni réactivé ici.
 * Serveur : `GET /envoi/adresses-ecartees` (permission `users.manage`, espace courant seulement).
 */
import { useQuery } from '@tanstack/react-query';
import { Link } from '@tanstack/react-router';
import { useState } from 'react';
import { KpiCard, PageHeader } from '@/components/ui';
import { api } from '@/lib/api';
import { Chargement, Panne, Vide } from '../pilotage/composants/Etats';

type Motif = 'rebond_definitif' | 'plainte' | 'stop' | 'opposition';
interface Ligne {
  id: string;
  contact_id: number;
  company_id: number;
  entreprise: string | null;
  adresse: string | null;
  adresse_masquee: string;
  motif: Motif;
  survenue_le: string;
}
interface Reponse {
  data: Ligne[];
  meta: { page: number; par_page: number; total: number; pages: number };
  resume: Record<Motif, number>;
}

const MOTIFS: Record<Motif, string> = { rebond_definitif: 'Rebond définitif', plainte: 'Plainte', stop: 'STOP', opposition: 'Opposition' };
const CLASSE_CHAMP = 'mt-1 block min-h-11 rounded-lg border border-slate-300 px-2 md:min-h-9 text-base md:text-sm';

export function AdressesEcarteesPage() {
  const [motif, setMotif] = useState<Motif | ''>('');
  const [recherche, setRecherche] = useState('');
  const [page, setPage] = useState(1);
  const requete = useQuery({
    queryKey: ['envoi', 'adresses-ecartees', motif, recherche, page],
    queryFn: async () => (await api.get<Reponse>('/envoi/adresses-ecartees', { params: { motif: motif || undefined, q: recherche.trim() || undefined, page, par_page: 25 } })).data,
  });
  const r = requete.data;

  return (
    <div>
      <PageHeader title="Adresses écartées" surTitre="Envoi" subtitle="Rebonds définitifs, plaintes, STOP et oppositions. Lecture seule : rien n’est supprimé." />
      <div className="mt-4 space-y-4">
        <div className="grid grid-cols-2 gap-4 sm:grid-cols-4">
          {(Object.keys(MOTIFS) as Motif[]).map((m) => <KpiCard key={m} label={MOTIFS[m]} value={r?.resume[m] ?? '—'} tone="slate" />)}
        </div>
        <div className="flex flex-wrap items-end gap-3">
          <label className="text-sm">Motif
            <select className={CLASSE_CHAMP} value={motif} onChange={(e) => { setMotif(e.target.value as Motif | ''); setPage(1); }}>
              <option value="">Tous les motifs</option>
              {(Object.keys(MOTIFS) as Motif[]).map((m) => <option key={m} value={m}>{MOTIFS[m]}</option>)}
            </select>
          </label>
          <label className="text-sm">Rechercher une adresse
            <input className={CLASSE_CHAMP} value={recherche} maxLength={200} onChange={(e) => { setRecherche(e.target.value); setPage(1); }} />
          </label>
        </div>
        {requete.isLoading ? <Chargement libelle="Chargement des adresses écartées" /> : requete.isError || r === undefined ? (
          <Panne erreur={requete.error} contexte="les adresses écartées" titre="Adresses écartées illisibles" description="La liste n’a pas pu être lue. Rien n’est perdu." onReessayer={() => void requete.refetch()} />
        ) : r.data.length === 0 ? (
          <Vide titre="Aucune adresse écartée" description="Aucune adresse ne correspond à ce filtre." />
        ) : (
          <>
            <div className="overflow-x-auto">
              <table className="w-full min-w-[560px] text-left text-sm">
                <caption className="sr-only">Adresses écartées de l’envoi</caption>
                <thead className="text-xs text-slate-600"><tr>
                  <th scope="col" className="py-2 pr-3">Adresse</th><th scope="col" className="py-2 pr-3">Entreprise</th>
                  <th scope="col" className="py-2 pr-3">Motif</th><th scope="col" className="py-2 pr-3">Le</th><th scope="col" className="py-2">Fiche</th>
                </tr></thead>
                <tbody>{r.data.map((l) => (
                  <tr key={l.id} className="border-t border-slate-100">
                    <td className="py-2 pr-3 font-medium">{l.adresse ?? l.adresse_masquee}</td>
                    <td className="py-2 pr-3">{l.entreprise ?? '—'}</td>
                    <td className="py-2 pr-3">{MOTIFS[l.motif]}</td>
                    <td className="py-2 pr-3 text-slate-600">{l.survenue_le.slice(0, 10)}</td>
                    <td className="py-2"><Link to="/companies/$companyId" params={{ companyId: String(l.company_id) }} className="text-brand-700 underline" aria-label={`Ouvrir la fiche (contact ${l.contact_id})`}>Voir la fiche</Link></td>
                  </tr>
                ))}</tbody>
              </table>
            </div>
            <p className="text-sm text-slate-600">{r.meta.total} {r.meta.total > 1 ? 'adresses' : 'adresse'} · page {r.meta.page} sur {r.meta.pages}</p>
            {r.meta.pages > 1 ? (
              <div className="flex gap-2">
                <button type="button" className="min-h-11 rounded-lg border border-slate-300 px-3 md:min-h-9" disabled={page <= 1} onClick={() => setPage(page - 1)}>Précédente</button>
                <button type="button" className="min-h-11 rounded-lg border border-slate-300 px-3 md:min-h-9" disabled={page >= r.meta.pages} onClick={() => setPage(page + 1)}>Suivante</button>
              </div>
            ) : null}
          </>
        )}
      </div>
    </div>
  );
}

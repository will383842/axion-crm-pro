/** Écran 3 : les relations en trois onglets, avec les gestes de chaque ligne. */
import { useId, useState } from 'react';
import { Link } from '@tanstack/react-router';
import { Button, Card, EmptyState, QueryErrorState, SearchInput, Skeleton, Tabs } from '@/components/ui';
import { dateFr } from '@/features/contacts/ajout-rapide/types';
import type { Etat, PageRelations, Relation, Tri } from './api';
import { Comparer, NePlusGarder, Rattacher } from './Gestes';
import { AUCUN_EMAIL, nombre } from './textes';

const ONGLETS: Array<{ id: Etat; label: string; explication: string; vide: string }> = [
  { id: 'a_rattacher', label: 'À rattacher', explication: `Leur entreprise n’est pas encore connue du CRM. ${AUCUN_EMAIL}`, vide: 'Aucune relation à rattacher' },
  { id: 'a_trancher', label: 'À vérifier', explication: `Une fiche du CRM porte le même nom : rien n’a été fusionné. ${AUCUN_EMAIL}`, vide: 'Aucune relation à vérifier' },
  { id: 'rattachee', label: 'Rattachées', explication: 'Ces relations ont une fiche de contact dans le CRM.', vide: 'Aucune relation rattachée' },
];

export interface Vue {
  etat: Etat;
  q: string;
  tri: Tri;
  page: number;
}

interface Props {
  vue: Vue;
  changer: (v: Partial<Vue>) => void;
  donnees: PageRelations | undefined;
  erreur: unknown;
  recharger: () => void;
}

export function ListeRelations({ vue, changer, donnees, erreur, recharger }: Props) {
  const idTri = useId();
  // Un seul geste ouvert à la fois.
  const [ouvert, setOuvert] = useState<{ id: number; geste: 'rattacher' | 'comparer' | 'retirer' } | null>(null);
  const fermer = () => setOuvert(null);
  const onglet = ONGLETS.find((o) => o.id === vue.etat)!;
  const pages = donnees ? Math.max(1, Math.ceil(donnees.total / donnees.per_page)) : 1;

  return (
    <div className="flex flex-col gap-4">
      <Tabs items={ONGLETS.map((o) => ({ id: o.id, label: o.label, ...(donnees ? { count: donnees.compteurs[o.id] } : {}) }))} value={vue.etat} onChange={(etat) => changer({ etat, page: 1 })} />
      <p className="text-sm text-slate-700">{onglet.explication}</p>
      <div className="flex flex-wrap items-center gap-3">
        <SearchInput label="Chercher une relation par son nom" placeholder="Chercher un nom…" value={vue.q} onChange={(q) => changer({ q: q.slice(0, 120), page: 1 })} />
        <label htmlFor={idTri} className="text-sm text-slate-700">Trier</label>
        <select id={idTri} value={vue.tri} onChange={(e) => changer({ tri: e.target.value as Tri, page: 1 })}
          className="h-9 rounded-lg bg-white px-3 text-sm max-md:text-base text-slate-900 ring-1 ring-slate-200 focus:outline-none focus:ring-2 focus:ring-slate-300">
          <option value="recent">Les plus récentes d’abord</option>
          <option value="ancien">Les plus anciennes d’abord</option>
        </select>
      </div>

      {donnees === undefined ? (
        erreur ? <QueryErrorState error={erreur} contexte="vos relations" onRetry={recharger} /> : <div role="status" aria-label="Chargement des relations"><Skeleton className="h-40 w-full" /></div>
      ) : donnees.data.length === 0 ? (
        <EmptyState title={vue.q === '' ? onglet.vide : 'Aucun nom ne correspond'} description={vue.q === '' ? 'Rien dans cet onglet pour le moment.' : 'Essayez une autre partie du nom.'} />
      ) : (
        <Card className="overflow-hidden p-0">
          <ul className="divide-y divide-slate-100">
            {donnees.data.map((r) => (
              <Ligne key={r.id} relation={r} ouvert={ouvert?.id === r.id ? ouvert.geste : null} ouvrir={(g) => setOuvert({ id: r.id, geste: g })} fermer={fermer} />
            ))}
          </ul>
        </Card>
      )}

      {donnees !== undefined && pages > 1 ? (
        <div className="flex flex-wrap items-center justify-center gap-3 text-sm text-slate-700">
          <Button variant="secondary" disabled={vue.page <= 1} onClick={() => changer({ page: vue.page - 1 })}>Précédentes</Button>
          <span role="status">Page {nombre(vue.page)} sur {nombre(pages)}</span>
          <Button variant="secondary" disabled={vue.page >= pages} onClick={() => changer({ page: vue.page + 1 })}>Suivantes</Button>
        </div>
      ) : null}
    </div>
  );
}

type Geste = 'rattacher' | 'comparer' | 'retirer';

function Ligne({ relation: r, ouvert, ouvrir, fermer }: { relation: Relation; ouvert: Geste | null; ouvrir: (g: Geste) => void; fermer: () => void }) {
  const nom = `${r.prenom} ${r.nom}`.trim() || 'Nom non indiqué';

  return (
    <li className="flex flex-wrap items-center gap-x-4 gap-y-2 px-4 py-3 text-sm">
      <span className="min-w-0 flex-1 basis-48 break-words font-medium text-slate-900">{nom}</span>
      {r.company_id !== null && r.organisation !== null ? (
        <Link to="/companies/$companyId" params={{ companyId: String(r.company_id) }} className="break-words font-medium text-produit underline">{r.organisation}</Link>
      ) : null}
      <span className="text-slate-600">{r.relation_le === null ? 'Date de relation inconnue' : `En relation depuis le ${dateFr(r.relation_le)}`}</span>
      {r.lien !== null ? (
        <a href={r.lien} target="_blank" rel="noopener noreferrer" aria-label={`Voir le profil de ${nom}`} className="font-medium text-produit underline">Voir le profil</a>
      ) : <span className="text-slate-600">Pas de lien de profil</span>}
      <span className="flex flex-wrap gap-2">
        {r.etat === 'a_rattacher' ? <Button size="sm" variant="secondary" aria-expanded={ouvert === 'rattacher'} aria-label={`Rattacher ${nom}`} onClick={() => ouvrir('rattacher')}>Rattacher</Button> : null}
        {r.etat === 'a_trancher' ? <Button size="sm" variant="secondary" aria-expanded={ouvert === 'comparer'} aria-label={`Comparer ${nom}`} onClick={() => ouvrir('comparer')}>Comparer</Button> : null}
        <Button size="sm" variant="ghost" aria-label={`Ne plus garder ${nom}`} onClick={() => ouvrir('retirer')}>Ne plus garder</Button>
      </span>
      {ouvert === 'rattacher' ? <Rattacher relation={r} onFermer={fermer} /> : null}
      {ouvert === 'comparer' ? <Comparer relation={r} onFermer={fermer} /> : null}
      {ouvert === 'retirer' ? <NePlusGarder relation={r} onFermer={fermer} /> : null}
    </li>
  );
}

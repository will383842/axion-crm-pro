/**
 * CRM v2 · L8-08 — journal du CRM (`GET /crm/journal`, droit `audit.view`), en lecture seule.
 *
 * Suite par curseur, jamais de total : le serveur ne compte pas. Aucune adresse IP ni empreinte n'est
 * affichée, même si une ancienne ligne en contient : elles sont retirées ici en plus du masquage serveur.
 */
import { useId, useState } from 'react';
import { useInfiniteQuery, useQuery } from '@tanstack/react-query';
import { Button, Card, Champ, EmptyState, Input, PageHeader, QueryErrorState, Toolbar } from '@/components/ui';
import { api } from '@/lib/api';
import { P, useMesPermissions } from '@/lib/permissions';
import { dateFr } from '@/features/origines/libelles';
import { ConsoleGate, ConsoleListSkeleton } from '../ConsoleGate';

interface Ligne {
  id: number;
  le: string;
  acteur: { id: string; nom: string | null } | null;
  action: string;
  ressource: { type: string; id: string | null } | null;
  details: Record<string, unknown>;
}
interface PageJournal { data: Ligne[]; suivant: string | null }

/** Les actions les plus utiles ; une action inconnue s'affiche avec son nom technique. */
const ACTIONS: Record<string, string> = {
  connexion: 'Connexion',
  'sessions.fermees': 'Sessions fermées',
  'compte.invite': 'Compte invité',
  'compte.ferme': 'Compte fermé',
  'role.change': 'Rôle changé',
  'contact.ajoute': 'Contact ajouté',
  'contact.modifie': 'Contact modifié',
  'contact.retire': 'Contact retiré',
  'contact.restaure': 'Contact restauré',
  'contacts.import': 'Contacts importés',
  'contacts.export': 'Contacts exportés',
  'media.entreprise.rattachee': 'Médias rattachés à leur entreprise',
};
const RESSOURCES: Record<string, string> = { user: 'Compte', contact: 'Contact', company: 'Entreprise', media: 'Média' };

const CLE_CACHEE = /(^|_)ip(_|$)|adresse|empreinte|user_agent/i;
const VALEUR_IP = /\b\d{1,3}(\.\d{1,3}){3}\b|([0-9a-f]{1,4}:){3,}|::[0-9a-f]/i;

/** « clé : valeur » à plat, sans adresse IP ni empreinte. */
function lireDetails(valeurs: unknown, prefixe = ''): string[] {
  if (valeurs === null || typeof valeurs !== 'object') return [];
  return Object.entries(valeurs).flatMap(([cle, v]: [string, unknown]) => {
    if (CLE_CACHEE.test(cle) || v === null) return [];
    if (typeof v === 'object') return lireDetails(v, `${prefixe}${cle} › `);
    const texte = typeof v === 'string' ? v : JSON.stringify(v);
    return VALEUR_IP.test(texte) ? [] : [`${prefixe}${cle} : ${texte}`];
  });
}

interface Lien { media: number; entreprise: number }
const METHODES: Record<string, string> = { siren: 'par numéro SIREN', nom: 'par nom exact' };

/** Les liens d'une ligne « médias rattachés » (200 au plus) ; `null` si les détails n'ont pas cette forme. */
function lireLiens({ liens }: Record<string, unknown>): Lien[] | null {
  const estLien = (l: unknown): l is Lien =>
    typeof l === 'object' && l !== null && 'media' in l && typeof l.media === 'number' && 'entreprise' in l && typeof l.entreprise === 'number';
  return Array.isArray(liens) && liens.every(estLien) ? liens : null;
}

function Details({ ligne }: { ligne: Ligne }) {
  const liens = ligne.action === 'media.entreprise.rattachee' ? lireLiens(ligne.details) : null;
  if (liens === null) return <>{lireDetails(ligne.details).join(' · ') || '—'}</>;
  const { methode } = ligne.details;
  return <LiensPoses liens={liens} methode={typeof methode === 'string' ? methode : ''} />;
}

/** Nombre et méthode ; la liste n'est dans la page qu'une fois demandée. */
function LiensPoses({ liens, methode }: { liens: Lien[]; methode: string }) {
  const id = useId();
  const [ouvert, setOuvert] = useState(false);
  return (
    <>
      <p>{`${liens.length} lien${liens.length > 1 ? 's' : ''}, ${METHODES[methode] ?? `méthode ${methode === '' ? 'inconnue' : methode}`}`}</p>
      <button type="button" aria-expanded={ouvert} aria-controls={id} onClick={() => setOuvert(!ouvert)} className="mt-1 font-medium text-slate-900 underline underline-offset-2">
        {ouvert ? 'Masquer les liens' : 'Voir les liens'}
      </button>
      <ul id={id} hidden={!ouvert} className="mt-1 max-h-48 overflow-y-auto">
        {ouvert ? liens.map((l) => <li key={l.media}>{`Média ${l.media} → entreprise ${l.entreprise}`}</li>) : null}
      </ul>
    </>
  );
}

const CHAMP = 'h-9 rounded-lg bg-white px-3 text-sm text-slate-900 ring-1 ring-slate-200 transition focus:outline-none focus:ring-2 focus:ring-slate-300';
const SANS_FILTRE = { acteur: '', action: '', du: '', au: '' };

export function JournalPage() {
  return (
    <div>
      <PageHeader surTitre="CRM Pro" title="Journal du CRM" subtitle="Connexions, comptes, rôles et fiches : qui a fait quoi, du plus récent au plus ancien." />
      <ConsoleGate><Journal /></ConsoleGate>
    </div>
  );
}

function Journal() {
  const id = useId();
  const [filtres, setFiltres] = useState(SANS_FILTRE);
  const choisir = (cle: keyof typeof SANS_FILTRE) => (e: { target: { value: string } }) => setFiltres((f) => ({ ...f, [cle]: e.target.value }));
  const filtre = Object.values(filtres).some(Boolean);

  const { a } = useMesPermissions();
  const equipe = useQuery({
    queryKey: ['users'],
    queryFn: async () => (await api.get<{ data: Array<{ id: string; name: string }> }>('/users')).data,
    enabled: a(P.gererUtilisateurs),
  });
  const q = useInfiniteQuery({
    queryKey: ['crm', 'journal', filtres],
    queryFn: async ({ pageParam }) =>
      (await api.get<PageJournal>('/crm/journal', { params: { ...Object.fromEntries(Object.entries(filtres).filter(([, v]) => v !== '')), ...(pageParam ? { avant: pageParam } : {}) } })).data,
    initialPageParam: '',
    getNextPageParam: (derniere) => derniere.suivant,
    retry: false,
  });
  const lignes = q.data?.pages.flatMap((p) => p.data) ?? [];

  return (
    <>
      <Toolbar
        left={
          <>
            <Champ label="Auteur" htmlFor={`${id}-acteur`}>
              <select id={`${id}-acteur`} value={filtres.acteur} onChange={choisir('acteur')} className={CHAMP}>
                <option value="">Tous</option>
                {(equipe.data?.data ?? []).map((u) => <option key={u.id} value={u.id}>{u.name}</option>)}
              </select>
            </Champ>
            <Champ label="Action" htmlFor={`${id}-action`}>
              <select id={`${id}-action`} value={filtres.action} onChange={choisir('action')} className={CHAMP}>
                <option value="">Toutes</option>
                {Object.entries(ACTIONS).map(([cle, nom]) => <option key={cle} value={cle}>{nom}</option>)}
              </select>
            </Champ>
            <Champ label="Du" htmlFor={`${id}-du`}><Input id={`${id}-du`} type="date" value={filtres.du} onChange={choisir('du')} /></Champ>
            <Champ label="Au" htmlFor={`${id}-au`}><Input id={`${id}-au`} type="date" value={filtres.au} onChange={choisir('au')} /></Champ>
            {filtre ? <Button variant="secondary" className="self-end" onClick={() => setFiltres(SANS_FILTRE)}>Effacer les filtres</Button> : null}
          </>
        }
      />
      {q.error !== null && q.data === undefined ? (
        <QueryErrorState error={q.error} contexte="le journal du CRM" onRetry={() => void q.refetch()} />
      ) : q.isPending ? (
        <ConsoleListSkeleton />
      ) : lignes.length === 0 ? (
        <EmptyState title="Aucune ligne dans le journal" description={filtre ? 'Aucune action ne correspond à ces filtres.' : 'Les prochaines actions s’inscriront ici.'} />
      ) : (
        <Card padding="none" className="overflow-hidden">
          {/* Défilement horizontal atteignable au clavier. */}
          <div className="overflow-x-auto" role="region" aria-label="Lignes du journal" tabIndex={0}>
            <table aria-label="Journal du CRM" className="w-full min-w-[760px] text-left text-sm">
              <thead className="border-b border-slate-200 bg-slate-50 text-xs font-semibold uppercase tracking-wider text-slate-600">
                <tr>{['Quand', 'Auteur', 'Action', 'Concerne', 'Détails'].map((t) => <th key={t} scope="col" className="px-4 py-3">{t}</th>)}</tr>
              </thead>
              <tbody className="divide-y divide-slate-100 text-slate-600">
                {lignes.map((l) => (
                  <tr key={l.id} className="align-top">
                    <td className="whitespace-nowrap px-4 py-3 text-xs">{dateFr(l.le, true)}</td>
                    <td className="px-4 py-3">{l.acteur === null ? 'Système' : (l.acteur.nom ?? 'Compte sans nom')}</td>
                    <td className="px-4 py-3 font-medium text-slate-900">{ACTIONS[l.action] ?? l.action}</td>
                    <td className="px-4 py-3">{l.ressource === null ? '—' : `${RESSOURCES[l.ressource.type] ?? l.ressource.type} ${l.ressource.id?.slice(0, 8) ?? ''}`}</td>
                    <td className="break-words px-4 py-3 text-xs"><Details ligne={l} /></td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
          <div className="flex flex-wrap items-center gap-3 border-t border-slate-100 px-4 py-3">
            <p role="status" className="text-xs text-slate-600">
              {lignes.length} ligne{lignes.length > 1 ? 's' : ''} affichée{lignes.length > 1 ? 's' : ''}{q.hasNextPage ? '.' : ', fin du journal.'} Heures de Paris ; les dates des filtres sont en heure universelle (UTC).
            </p>
            {q.isFetchNextPageError ? <p role="alert" className="text-xs text-rose-700">La suite n’a pas pu être chargée. Réessayez.</p> : null}
            {q.hasNextPage ? <Button variant="secondary" loading={q.isFetchingNextPage} onClick={() => void q.fetchNextPage()}>Voir plus</Button> : null}
          </div>
        </Card>
      )}
    </>
  );
}

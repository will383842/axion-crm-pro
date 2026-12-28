/**
 * V2-55 — « Journalistes à rattacher », en trois piles, sur l'API EXISTANTE
 * (`GET/POST /journalists/rattachement`). Aucune route nouvelle.
 *
 *  - Pile A : la chaîne ne nomme aucun média → recherche à la main, rien n'est proposé.
 *  - Pile B : une évidence → un bouton « Rattacher ».
 *  - Pile C : plusieurs candidats, ou aucun → l'humain tranche.
 *
 * Une pile est une aide au tri, jamais un verdict : rien n'est rattaché sans un clic.
 */
import { useEffect, useState, type ReactNode } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { toast } from 'sonner';
import { Link } from '@tanstack/react-router';
import { Button, Card, Confirmation, EmptyState, Input, Spinner, Tabs, type TabItem } from '@/components/ui';
import { api, messageApiLisible } from '@/lib/api';
import { useMesPermissions } from '@/lib/permissions';

export type Pile = 'b' | 'c' | 'a';

export interface CandidatMedia {
  id: number;
  name: string;
  city: string | null;
  similarite: number | string;
}

export interface GroupeARattacher {
  media_raw: string;
  nb_contacts: number;
  pile: Pile;
  contacts: Array<{ id: number; first_name: string | null; last_name: string | null; role: string | null }>;
  candidats: CandidatMedia[];
}

/** Le classement des piles « évidence » et « à arbitrer », calculé en tâche de fond (le serveur le date). */
export interface Classement {
  date: string | null;
  a_jour: boolean;
  en_cours: boolean;
  a_classer: number;
}

/** 409 `fusion_requise` : une fois rattachées, ces fiches porteraient le même nom dans le même média. */
interface Collision { fiche_id: number; fiche_nom: string; existant_id: number; existant_nom: string }
interface Rattachement { media_raw: string; media_id: number; nom: string; force?: boolean }
function fusionRequise(e: unknown): { message: string; collisions: Collision[] } | null {
  const r = (e as { response?: { status?: number; data?: { error?: string; message?: string; collisions?: Collision[] } } } | null)?.response;
  return r?.status === 409 && r.data?.error === 'fusion_requise' ? { message: r.data.message ?? 'Ce rattachement rend certaines fiches identiques.', collisions: r.data.collisions ?? [] } : null;
}

interface Reponse {
  data: GroupeARattacher[];
  meta: { total: number; last_page?: number; current_page?: number; piles?: Record<Pile, number>; classement?: Classement };
}

const QUAND = new Intl.DateTimeFormat('fr-FR', { timeZone: 'Europe/Paris', day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit' });

function etatDuClassement(c: Classement): string {
  const [jour, heure] = c.date === null ? ['', ''] : QUAND.format(new Date(c.date)).split(' ');
  const reste = c.a_classer > 0 ? ` ${c.a_classer} groupe${c.a_classer > 1 ? 's' : ''} pas encore classé${c.a_classer > 1 ? 's' : ''} : les volumes des piles sont incomplets.` : '';
  if (c.date === null) return `Classement en cours de calcul.${reste}`;
  return `Classement calculé le ${jour ?? ''} à ${heure ?? ''}${c.a_jour ? '' : ', plus à jour : un nouveau calcul est demandé'}.${reste}`;
}

export const PILES: ReadonlyArray<{ id: Pile; label: string; aide: string }> = [
  { id: 'b', label: 'Une évidence', aide: 'Un seul média correspond : vérifiez puis rattachez.' },
  { id: 'c', label: 'À arbitrer', aide: 'Plusieurs médias possibles, ou aucun : choisissez.' },
  { id: 'a', label: 'Aucun média nommé', aide: 'La chaîne ne nomme pas de média : il s’agit de recherche, pas d’arbitrage.' },
];

/** Recherche d'un média à la main (API existante `GET /media?filter[name]=`), avec bouton Rattacher si permis. */
function RechercheMedia({ mediaRaw, peutRattacher, enCours, onRattacher }: {
  mediaRaw: string; peutRattacher: boolean; enCours: boolean; onRattacher: (mediaId: number, nom: string) => void;
}) {
  const [saisie, setSaisie] = useState('');
  const [terme, setTerme] = useState('');
  type ReponseMedia = { data: Array<{ id: number; name: string; city: string | null }> };
  const resultats = useQuery<ReponseMedia>({
    queryKey: ['journalistes', 'rattachement', 'recherche', terme],
    enabled: terme.length >= 2,
    queryFn: async () => (await api.get<ReponseMedia>('/media', { params: { 'filter[name]': terme, per_page: 10 } })).data,
  });
  return (
    <div className="mt-2 space-y-2" aria-label={`Recherche d’un média pour ${mediaRaw}`}>
      <form
        className="flex gap-2"
        onSubmit={(e) => { e.preventDefault(); setTerme(saisie.trim()); }}
      >
        <Input aria-label="Chercher un média" placeholder="Chercher un média…" value={saisie} onChange={(e) => setSaisie(e.target.value)} />
        <Button type="submit" size="sm" variant="secondary">Chercher</Button>
      </form>
      {terme.length >= 2 && resultats.data && resultats.data.data.length === 0 ? (
        <p className="text-sm text-slate-500">Aucun média trouvé.</p>
      ) : null}
      <ul className="space-y-1">
        {(resultats.data?.data ?? []).map((m) => (
          <li key={m.id} className="flex items-center justify-between gap-2 text-sm">
            <span>{m.name}{m.city ? ` — ${m.city}` : ''}</span>
            {peutRattacher ? (
              <Button size="sm" variant="secondary" disabled={enCours} onClick={() => onRattacher(m.id, m.name)}>Rattacher</Button>
            ) : null}
          </li>
        ))}
      </ul>
    </div>
  );
}

/** Les médias proposés peuvent être tous faux : la recherche libre reste à portée, repliée. */
function AutreMedia({ children }: { children: ReactNode }) {
  const [ouvert, setOuvert] = useState(false);
  return ouvert ? <>{children}</> : (
    <Button size="sm" variant="ghost" className="mt-2" onClick={() => setOuvert(true)}>Aucun ne convient : chercher un autre média</Button>
  );
}

export function JournalistesARattacherPage() {
  const [pile, setPile] = useState<Pile>('b');
  const [page, setPage] = useState(1);
  const peutRattacher = !useMesPermissions().refuse('modifier');
  const qc = useQueryClient();
  const requete = useQuery<Reponse>({
    queryKey: ['journalistes', 'rattachement', pile, page],
    queryFn: async () => (await api.get<Reponse>('/journalists/rattachement', { params: { pile, page } })).data,
  });
  const classement = requete.data?.meta.classement;
  const derniere = requete.data?.meta.last_page;
  useEffect(() => {
    if (derniere !== undefined && derniere >= 1 && page > derniere) setPage(derniere);
  }, [derniere, page]);
  /** Le dernier rattachement, tant qu'il peut être défait. */
  const [dernier, setDernier] = useState<{ media_raw: string; nom: string; annulation: string } | null>(null);
  const rattacher = useMutation({
    mutationFn: async ({ media_raw, media_id, force }: Rattachement) =>
      (await api.post<{ annulation?: string | null }>('/journalists/rattachement', { media_raw, media_id, ...(force ? { force } : {}) })).data,
    onSuccess: (rendu, v) => {
      toast.success('Rattaché.');
      setDernier(rendu.annulation ? { media_raw: v.media_raw, nom: v.nom, annulation: rendu.annulation } : null);
      void qc.invalidateQueries({ queryKey: ['journalistes', 'rattachement'] });
    },
    onError: (e, v) => {
      const fusion = fusionRequise(e);
      if (fusion !== null) setAConfirmer({ geste: v, ...fusion });
      else toast.error(messageApiLisible(e) ?? 'Le rattachement n’est pas confirmé. Relisez la liste avant de recommencer.');
    },
  });
  const [aConfirmer, setAConfirmer] = useState<{ geste: Rattachement; message: string; collisions: Collision[] } | null>(null);

  const annuler = useMutation({
    mutationFn: async (annulation: string) => api.post('/journalists/rattachement/annuler', { annulation }),
    onSuccess: () => {
      toast.success('Rattachement annulé.');
      setDernier(null);
      void qc.invalidateQueries({ queryKey: ['journalistes', 'rattachement'] });
    },
    onError: (e) => toast.error(messageApiLisible(e) ?? 'Le rattachement n’a pas pu être annulé.'),
  });

  const volumes = requete.data?.meta.piles;
  const rienNullePart = volumes !== undefined && volumes.a + volumes.b + volumes.c === 0;
  const items: Array<TabItem<Pile>> = PILES.map((p) => ({
    id: p.id,
    label: p.label,
    ...(volumes && volumes[p.id] > 0 ? { count: volumes[p.id] } : {}),
  }));
  const courante = PILES.find((p) => p.id === pile);

  return (
    <div>
      <Tabs items={items} value={pile} onChange={(p) => { setPile(p); setPage(1); }} variant="pills" className="mb-3" />
      <p className="mb-4 text-sm text-slate-500">{courante?.aide}</p>
      {classement ? <p role="status" className="mb-4 text-sm md:text-xs text-slate-600">{etatDuClassement(classement)}</p> : null}
      {dernier ? (
        <div role="status" className="mb-4 flex flex-wrap items-center justify-between gap-2 rounded-lg bg-emerald-50 px-4 py-2 text-sm text-emerald-900 ring-1 ring-emerald-200">
          <span>« {dernier.media_raw} » est rattaché à {dernier.nom}.</span>
          <Button size="sm" variant="secondary" loading={annuler.isPending} onClick={() => annuler.mutate(dernier.annulation)}>Annuler ce rattachement</Button>
        </div>
      ) : null}
      {aConfirmer ? (
        <Confirmation
          titre="Rattacher quand même ?"
          libelle="Rattacher quand même"
          destructif={false}
          enCours={rattacher.isPending}
          horsLigne={rattacher.isPaused}
          onFermer={() => setAConfirmer(null)}
          onConfirmer={() => rattacher.mutate({ ...aConfirmer.geste, force: true }, { onSettled: () => setAConfirmer(null) })}
        >
          <p>{aConfirmer.message}</p>
          <ul className="space-y-1">
            {aConfirmer.collisions.map((c) => (
              <li key={`${c.fiche_id}-${c.existant_id}`}>
                {c.fiche_nom} (<Link to="/journalists/$journalistId" params={{ journalistId: String(c.fiche_id) }} target="_blank" className="underline">fiche n° {c.fiche_id}</Link>) et{' '}
                {c.existant_nom} (<Link to="/journalists/$journalistId" params={{ journalistId: String(c.existant_id) }} target="_blank" className="underline">fiche n° {c.existant_id}</Link>)
              </li>
            ))}
          </ul>
          <p>Deux personnes différentes : rattachez quand même. La même personne deux fois : les deux fiches resteront, rien n’est fusionné ni effacé.</p>
        </Confirmation>
      ) : null}
      {requete.isPending ? (
        <div className="flex h-32 items-center justify-center"><Spinner /></div>
      ) : requete.isError ? (
        <div role="alert" className="text-sm text-red-600">Les journalistes à rattacher n’ont pas pu être lus.</div>
      ) : requete.data.data.length === 0 && pile !== 'a' && (classement?.a_classer ?? 0) > 0 ? null : requete.data.data.length === 0 ? (
        <EmptyState title="Rien à rattacher dans cette pile" description={rienNullePart ? 'Aucun journaliste n’attend de rattachement.' : 'Il en reste dans une autre pile.'} />
      ) : (
        <ul className="space-y-3">
          {requete.data.data.map((g) => (
            <li key={g.media_raw}>
              <Card>
                <div className="font-medium text-slate-900 dark:text-white">{g.media_raw}</div>
                <div className="mb-2 text-xs text-slate-500">
                  {g.nb_contacts} contact{g.nb_contacts > 1 ? 's' : ''}
                </div>
                {g.candidats.length === 0 ? (
                  <>
                    <p className="text-sm text-slate-500">Aucun média proposé.</p>
                    <RechercheMedia
                      mediaRaw={g.media_raw}
                      peutRattacher={peutRattacher}
                      enCours={rattacher.isPending}
                      onRattacher={(media_id, nom) => rattacher.mutate({ media_raw: g.media_raw, media_id, nom })}
                    />
                  </>
                ) : (
                  <>
                  <ul className="space-y-1">
                    {g.candidats.map((c) => (
                      <li key={c.id} className="flex items-center justify-between gap-2 text-sm">
                        <span>{c.name}{c.city ? ` — ${c.city}` : ''}</span>
                        {peutRattacher ? (
                          <Button
                            size="sm"
                            variant="secondary"
                            disabled={rattacher.isPending}
                            onClick={() => rattacher.mutate({ media_raw: g.media_raw, media_id: c.id, nom: c.name })}
                          >
                            Rattacher à ce média
                          </Button>
                        ) : null}
                      </li>
                    ))}
                  </ul>
                  <AutreMedia>
                    <RechercheMedia
                      mediaRaw={g.media_raw}
                      peutRattacher={peutRattacher}
                      enCours={rattacher.isPending}
                      onRattacher={(media_id, nom) => rattacher.mutate({ media_raw: g.media_raw, media_id, nom })}
                    />
                  </AutreMedia>
                  </>
                )}
              </Card>
            </li>
          ))}
        </ul>
      )}
      {(requete.data?.meta.last_page ?? 1) > 1 ? (
        <div className="mt-4 flex items-center justify-between text-sm text-slate-500">
          <span>Page {page} / {requete.data?.meta.last_page}</span>
          <div className="flex gap-2">
            <Button size="sm" variant="secondary" disabled={page <= 1} onClick={() => setPage((p) => Math.max(1, p - 1))}>← Précédent</Button>
            <Button size="sm" variant="secondary" disabled={page >= (requete.data?.meta.last_page ?? 1)} onClick={() => setPage((p) => p + 1)}>Suivant →</Button>
          </div>
        </div>
      ) : null}
    </div>
  );
}

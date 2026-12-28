/**
 * V2-04 — « Informations à vérifier » : la collecte a vu une information différente de celle de la fiche, ou deux fiches qui se ressemblent.
 * L'écran montre les deux côtés avec leur origine et leur date ; la personne décide : garder, remplacer, plus tard. Rien ne change sans elle.
 * « Garder », « Remplacer » et la fusion renvoient l'EMPREINTE de ce qui est affiché : si la fiche a changé, le serveur n'écrit rien (409) et la
 * liste est relue. Un compte en lecture seule ne voit aucun de ces gestes (`SiDroit`). Une fusion demande une confirmation : elle masque l'autre fiche (gardée entière en base).
 */
import { useEffect, useRef, useState, type ReactNode } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Link, useSearch } from '@tanstack/react-router';
import { Button, Card, EmptyState, PageHeader, QueryErrorState, SegmentedControl, SiDroit, Spinner } from '@/components/ui';
import { formaterDate } from '@/features/collecte/types';
import { useEtatListe } from '@/hooks/useEtatListe';
import { api, messageApiLisible } from '@/lib/api';
import { LIBELLES_CHAMPS, LigneOrigine, type ValeurVue } from './origines';

type ChampVerifie = 'nom' | 'telephone' | 'code_postal';
type Choix = 'garder' | 'remplacer' | 'fusionner' | 'distinctes' | 'plus_tard';
type Vue = 'a_decider' | 'plus_tard';

export interface FicheProposee {
  id: string;
  site: string;
  url: string | null;
  premiere_vue_le: string;
  champs: Record<ChampVerifie, ValeurVue | null>;
  /** Canaux fermés, y compris par le seul numéro (registres) : `appel`, `email`, `sms`. */
  oppositions: string[];
}
export interface PropositionProspect {
  id: number;
  type: 'conflit' | 'fusion';
  champ: ChampVerifie | null;
  motif: 'meme_telephone' | 'meme_nom_code_postal' | null;
  recue_le: string;
  reporte_le: string | null;
  empreinte: string;
  /** Faux : ce compte ne voit pas les numéros en entier, il ne peut pas trancher. */
  decidable: boolean;
  fiches: FicheProposee[];
  proposee?: ValeurVue;
}
export interface ReponsePropositions {
  data: PropositionProspect[];
  totaux: Record<Vue, number>;
  page: number;
  pages: number;
}
interface Decision { proposition: PropositionProspect; choix: Choix; principale?: string }

const FAIT: Record<Choix, string> = {
  garder: 'C’est noté : la fiche reste telle quelle.',
  remplacer: 'C’est fait : la fiche a été mise à jour. L’ancienne valeur est gardée dans son historique.',
  fusionner: 'C’est fait : les deux fiches n’en font plus qu’une. Rien n’a été effacé.',
  distinctes: 'C’est noté : ce sont deux personnes. La question ne sera plus posée.',
  plus_tard: 'Remis à plus tard : vous la retrouverez dans l’onglet « Plus tard ».',
};
const CANAUX: Record<string, string> = { appel: 'appel', email: 'e-mail', sms: 'SMS' };
const lireCanaux = (canaux: string[]) => canaux.map((c) => CANAUX[c] ?? c).join(', ').replace(/, ([^,]*)$/, ' et $1');
const MOTIFS = { meme_telephone: 'le même numéro de téléphone', meme_nom_code_postal: 'le même nom et le même code postal' };

function messageRefus(e: unknown): string {
  const message = messageApiLisible(e);
  if ((e as { response?: { status?: number } }).response?.status === 403 && !message?.startsWith('Votre compte')) return 'Votre compte peut lire cette page, mais pas décider.';
  return message ?? 'Cela n’a pas fonctionné. Réessayez dans un instant.';
}

export function PropositionsProspectsPage() {
  const { prospect } = useSearch({ strict: false });
  const qc = useQueryClient();
  const { etat, page, filtrer, allerPage } = useEtatListe({ vue: 'a_decider' }, { permis: { vue: ['a_decider', 'plus_tard'] } });
  const vue = etat.vue as Vue;
  const [message, setMessage] = useState<{ texte: string; erreur: boolean } | null>(null);
  const retour = useRef<HTMLParagraphElement>(null);

  const file = useQuery({
    queryKey: ['prospects-apporteurs', 'propositions', { vue, page, prospect }],
    queryFn: async () => (await api.get<ReponsePropositions>('/prospects-apporteurs/propositions', { params: { vue, page, prospect } })).data,
  });
  // Verrou synchrone : le bouton n'est grisé qu'au prochain affichage, trop tard pour un vrai double clic. Levé une fois la file relue.
  const enCours = useRef(false);
  const annoncer = async (texte: string, erreur: boolean) => {
    setMessage({ texte, erreur });
    // La carte tranchée disparaît : au clavier, on repart du message et non du haut de la page.
    window.setTimeout(() => retour.current?.focus(), 0);
    void qc.invalidateQueries({ queryKey: ['prospect-apporteur'] });
    await qc.invalidateQueries({ queryKey: ['prospects-apporteurs'] });
  };
  const decider = useMutation({
    mutationFn: async ({ proposition: p, choix, principale }: Decision) =>
      (await api.post<unknown>(`/prospects-apporteurs/propositions/${p.id}/decision`, { choix, ...(choix === 'plus_tard' ? {} : { empreinte: p.empreinte }), ...(principale ? { principale } : {}) })).data,
    onSuccess: (_r, d) => annoncer(FAIT[d.choix], false),
    onError: (e) => annoncer(messageRefus(e), true),
    onSettled: () => { enCours.current = false; },
  });
  const envoyer = (d: Decision) => {
    if (enCours.current) return;
    enCours.current = true;
    decider.mutate(d);
  };

  const totaux = file.data?.totaux;
  const lignes = file.data?.data ?? [];
  const pages = file.data?.pages ?? 1;
  const changerVue = (v: Vue) => { filtrer({ vue: v }); setMessage(null); };

  return (
    <div>
      <PageHeader title="Informations à vérifier" subtitle="La collecte a trouvé une information différente, ou deux fiches qui se ressemblent. Rien ne change sans votre accord." />
      <div className="mb-4 flex flex-wrap items-center gap-3">
        <SegmentedControl<Vue> value={vue} onChange={changerVue}
          options={[{ id: 'a_decider', label: `À décider${totaux ? ` (${totaux.a_decider})` : ''}` }, { id: 'plus_tard', label: `Plus tard${totaux ? ` (${totaux.plus_tard})` : ''}` }]} />
        {prospect !== undefined && <Link to="/prospects-apporteurs/a-verifier" search={{}} className="text-sm underline">Voir toutes les fiches</Link>}
      </div>
      <p ref={retour} tabIndex={-1} role={message?.erreur ? 'alert' : 'status'}
        className={message === null ? 'sr-only' : `mb-4 rounded border p-3 text-sm ${message.erreur ? 'border-red-300 bg-red-50 text-red-800' : 'border-green-300 bg-green-50 text-green-800'}`}>
        {message?.texte}
      </p>

      {file.isPending ? (
        <div className="flex justify-center py-12"><Spinner /></div>
      ) : file.data === undefined ? (
        <QueryErrorState error={file.error} contexte="les informations à vérifier" onRetry={() => void file.refetch()} />
      ) : lignes.length === 0 && page > 1 ? (
        <Button variant="secondary" onClick={() => allerPage(pages)}>Revenir à la dernière page</Button>
      ) : lignes.length === 0 ? (
        <EmptyState title={vue === 'a_decider' ? 'Rien à vérifier' : 'Rien de remis à plus tard'}
          description={vue === 'a_decider' ? 'Quand la collecte trouvera une information différente de celle d’une fiche, elle apparaîtra ici.' : 'Les questions que vous remettez à plus tard se rangent ici.'} />
      ) : (
        <>
          <ul className="flex flex-col gap-4" aria-label="Informations à vérifier">
            {lignes.map((p) => (
              <li key={p.id} data-testid={`proposition-${p.id}`}>
                <CarteProposition p={p} occupe={decider.isPending} onDecider={(choix, principale) => envoyer({ proposition: p, choix, ...(principale ? { principale } : {}) })} />
              </li>
            ))}
          </ul>
          {pages > 1 && (
            <nav aria-label="Pages" className="mt-4 flex items-center gap-3 text-sm">
              <Button variant="secondary" size="sm" className="max-md:h-11" disabled={page <= 1} onClick={() => allerPage(page - 1)}>Précédent</Button>
              <span>Page {page} sur {pages}</span>
              <Button variant="secondary" size="sm" className="max-md:h-11" disabled={page >= pages} onClick={() => allerPage(page + 1)}>Suivant</Button>
            </nav>
          )}
        </>
      )}
    </div>
  );
}

function Cote({ titre, children }: { titre: string; children: ReactNode }) {
  return (
    <section aria-label={titre} className="min-w-0 flex-1 rounded-lg border border-slate-200 p-3 dark:border-slate-700">
      <h3 className="mb-1 text-xs font-semibold text-slate-500 dark:text-slate-400">{titre}</h3>
      {children}
    </section>
  );
}

function Valeur({ v }: { v: ValeurVue | null }) {
  if (v === null) return <p className="text-sm text-slate-500">Non renseigné</p>;
  return (
    <>
      <p className="break-words text-sm font-semibold text-slate-900 dark:text-white">{v.valeur}</p>
      <p className="mt-0.5 text-xs text-slate-600 dark:text-slate-300"><LigneOrigine o={v} /></p>
    </>
  );
}

function Oppositions({ f }: { f: FicheProposee }) {
  if (f.oppositions.length === 0) return null;
  return <p className="mt-2 text-xs font-semibold text-red-800 dark:text-red-300">Opposition : {lireCanaux(f.oppositions)}</p>;
}

function CarteProposition({ p, occupe, onDecider }: { p: PropositionProspect; occupe: boolean; onDecider: (choix: Choix, principale?: string) => void }) {
  const [aConfirmer, setAConfirmer] = useState<'A' | 'B' | null>(null);
  // Les boutons changent sous le doigt : le focus suit la confirmation, puis revient au bouton d'origine si on annule.
  const confirmation = useRef<HTMLDivElement>(null);
  const choixFusion = useRef<HTMLDivElement>(null);
  const annulee = useRef<'A' | 'B' | null>(null);
  useEffect(() => {
    if (aConfirmer !== null) confirmation.current?.focus();
    else if (annulee.current !== null) choixFusion.current?.querySelectorAll('button')[annulee.current === 'A' ? 0 : 1]?.focus();
    annulee.current = aConfirmer;
  }, [aConfirmer]);
  const [a, b] = p.fiches;
  if (a === undefined) return null;
  const nom = a.champs.nom?.valeur ?? 'Prospect sans nom';
  const bouton = (texte: string, geste: () => void, principal = false, libelle?: string) => (
    <Button variant={principal ? 'primary' : 'secondary'} size="sm" className={p.type === 'fusion' ? 'max-md:h-11 max-md:w-full' : 'max-md:h-11 max-md:flex-1'} disabled={occupe} onClick={geste} aria-label={libelle}>{texte}</Button>
  );
  const plusTard = p.reporte_le === null ? bouton('Plus tard', () => onDecider('plus_tard'), false, `Plus tard : ${nom}`) : null;
  const date = p.reporte_le === null ? `Repéré le ${formaterDate(p.recue_le)}` : `Remis à plus tard le ${formaterDate(p.reporte_le)}`;

  if (p.type === 'conflit' && p.champ !== null && p.proposee !== undefined) {
    const libelle = LIBELLES_CHAMPS[p.champ];
    return (
      <Card>
        <h2 className="text-sm font-semibold">{libelle} différent pour <Link to="/prospects-apporteurs/$prospectId" params={{ prospectId: a.id }} className="underline">{nom}</Link></h2>
        <p className="mb-3 text-xs text-slate-500 dark:text-slate-400">{date}</p>
        <div className="flex flex-col gap-3 sm:flex-row">
          <Cote titre="Sur la fiche"><Valeur v={a.champs[p.champ]} /><Oppositions f={a} /></Cote>
          <Cote titre="Trouvé par la collecte"><Valeur v={p.proposee} /></Cote>
        </div>
        <SiDroit droit="modifier">
        <div className="mt-3 flex flex-wrap gap-2">
          {p.decidable ? (
            <>
              {bouton('Garder', () => onDecider('garder'), true, `Garder : ${libelle} de ${nom}`)}
              {bouton('Remplacer', () => onDecider('remplacer'), false, `Remplacer : ${libelle} de ${nom}`)}
            </>
          ) : <p className="self-center text-xs text-amber-700 dark:text-amber-300">Votre compte ne voit pas les numéros en entier : une autre personne doit décider.</p>}
          {plusTard}
        </div>
        </SiDroit>
      </Card>
    );
  }
  if (b === undefined || p.motif === null) return null;
  const gardee = aConfirmer === 'B' ? b : a;
  const autre = aConfirmer === 'B' ? a : b;
  return (
    <Card>
      <h2 className="text-sm font-semibold">Est-ce la même personne ?</h2>
      <p className="mb-3 text-xs text-slate-500 dark:text-slate-400">Ces deux fiches ont {MOTIFS[p.motif]}. {date}.</p>
      <div className="flex flex-col gap-3 sm:flex-row">
        {([['A', a], ['B', b]] as const).map(([lettre, f]) => (
          <Cote key={lettre} titre={`Fiche ${lettre}`}>
            <Link to="/prospects-apporteurs/$prospectId" params={{ prospectId: f.id }} className="text-xs underline">Ouvrir la fiche {lettre} ({f.site}, vue le {formaterDate(f.premiere_vue_le)})</Link>
            <dl className="mt-2 space-y-2">
              {(['nom', 'telephone', 'code_postal'] as const).map((c) => (
                <div key={c}><dt className="text-xs text-slate-500 dark:text-slate-400">{LIBELLES_CHAMPS[c]}</dt><dd><Valeur v={f.champs[c]} /></dd></div>
              ))}
            </dl>
            <Oppositions f={f} />
          </Cote>
        ))}
      </div>
      <SiDroit droit="modifier">
      {aConfirmer === null ? (
        <div ref={choixFusion} className="mt-3 flex flex-wrap gap-2">
          {bouton('Même personne : garder la fiche A', () => setAConfirmer('A'))}
          {bouton('Même personne : garder la fiche B', () => setAConfirmer('B'))}
          {bouton('Deux personnes différentes', () => onDecider('distinctes'))}
          {plusTard}
        </div>
      ) : (
        <div ref={confirmation} tabIndex={-1} role="group" aria-label="Confirmer la fusion" className="mt-3 rounded-lg bg-slate-50 p-3 text-sm dark:bg-slate-800">
          <p>
            La fiche {aConfirmer} reste, avec ses propres informations et les pages des deux. L’autre fiche est gardée entière mais disparaît des listes.
            {autre.champs.telephone !== null && autre.champs.telephone.valeur !== gardee.champs.telephone?.valeur ? ' Attention : le numéro de l’autre fiche ne passe pas sur celle-ci.' : ''}
            {autre.oppositions.length > 0 ? ` Ce qui est fermé sur l’autre fiche (${lireCanaux(autre.oppositions)}) sera aussi fermé sur celle-ci.` : ''}
          </p>
          <div className="mt-2 flex flex-wrap gap-2">
            {bouton('Confirmer', () => onDecider('fusionner', gardee.id), true)}
            {bouton('Annuler', () => setAConfirmer(null))}
          </div>
        </div>
      )}
      </SiDroit>
    </Card>
  );
}

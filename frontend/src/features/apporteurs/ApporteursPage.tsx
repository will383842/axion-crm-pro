/**
 * V2-31 — « Apporteurs » : liste en LECTURE, du premier contact à la fin du contrat (ADR V2-61). Deux groupes, « Sous contrat » et « Pas encore signé » ;
 * les « sans suite » attendent derrière leur filtre. Nom, étape, date : le reste est dans la fiche. Aucune coordonnée, aucune commission.
 */
import { useQuery } from '@tanstack/react-query';
import { Link } from '@tanstack/react-router';
import { Button, Card, EmptyState, PageHeader, QueryErrorState, SearchInput, Skeleton, StatusPill } from '@/components/ui';
import { api } from '@/lib/api';
import { useConsoleFeaturesQuery } from '@/features/crm-console/useConsoleFeatures';
import { useAntiRebond } from '@/hooks/useAntiRebond';
import { useEtatListe, usePageBornee } from '@/hooks/useEtatListe';
import { Pagination } from '@/features/companies/components/Pagination';
import { ApporteursNonProteges } from './ApporteursNonProteges';
import { FiltreEtapes, type ParEtape } from './FiltreEtapes';
import { nomDe, nomOuReference } from './nomApporteur';
import { dateEtape, etapeDe, ETAPES, formaterDate, GROUPES, LIBELLE_ETAPE, TON_ETAPE, type Apporteur, type Etape, type GroupeEtapes } from './types';

interface Reponse { data: Apporteur[]; meta: { total: number; lisible?: boolean; par_etape?: ParEtape; non_proteges?: number } }

const PAR_PAGE = 50;

export function ApporteursPage() {
  // La recherche peut porter un nom : elle n'entre jamais dans l'adresse.
  const { etat, page, filtrer, allerPage } = useEtatListe({ etape: '', recherche: '' }, { permis: { etape: ['', ...ETAPES, 'non_precisee'] }, prives: ['recherche'] });
  const etape = etat.etape as Etape | '';
  const differee = useAntiRebond(etat.recherche);
  // Sans le droit, le serveur rend une liste vide : ce n'est pas « aucun apporteur ».
  const { data: features, isPending: droitEnLecture } = useConsoleFeaturesQuery();
  const lisible = features?.universes?.apporteurs;

  // `lisible: false` : le serveur refuse cette liste, même si le droit était encore annoncé (gardé 5 min à l'écran).
  const liste = useQuery<Reponse>({
    queryKey: ['crm', 'reseau-apporteurs', etape, differee, page],
    queryFn: async () => {
      const params = new URLSearchParams({ per_page: String(PAR_PAGE), page: String(page) });
      if (etape === '') params.set('masquer_sans_suite', '1');
      else params.set('etape', etape);
      if (differee.trim() !== '') params.set('q', differee.trim());
      return (await api.get<Reponse>(`/crm/reseau-apporteurs?${params.toString()}`)).data;
    },
    placeholderData: (precedent) => precedent,
    enabled: lisible !== false,
  });

  const lignes = liste.data?.data ?? [];
  const parEtape = liste.data?.meta.par_etape;
  const dernierePage = Math.ceil((liste.data?.meta.total ?? 0) / PAR_PAGE);
  usePageBornee(page, liste.isSuccess && !liste.isPlaceholderData ? dernierePage : undefined, allerPage);

  const entete = <PageHeader title="Apporteurs" subtitle="Du premier contact à la fin du contrat." />;
  if (lisible === false || liste.data?.meta.lisible === false) {
    return (
      <div>
        {entete}
        <EmptyState title="La liste des apporteurs n’est pas accessible avec votre compte." description="Demandez à un administrateur de vous y donner accès." />
      </div>
    );
  }

  return (
    <div>
      {entete}
      <ApporteursNonProteges nombre={liste.data?.meta.non_proteges} />
      <div className="mb-4 space-y-3">
        <SearchInput value={etat.recherche} onChange={(v) => filtrer({ recherche: v })} label="Rechercher un nom ou une référence" placeholder="Nom ou référence" />
        <FiltreEtapes parEtape={parEtape} choisie={etape} onChoisir={(e) => filtrer({ etape: e })} />
      </div>

      {liste.error !== null && liste.data === undefined ? (
        <QueryErrorState error={liste.error} contexte="la liste des apporteurs" onRetry={() => void liste.refetch()} />
      ) : liste.isPending || (lignes.length === 0 && (droitEnLecture || liste.isPlaceholderData)) ? (
        <div role="status" aria-label="Chargement des apporteurs">
          <Skeleton className="h-40 w-full" />
        </div>
      ) : lignes.length === 0 ? (
        <Vide sure={lisible === true} filtree={etape !== '' || differee.trim() !== ''} sansSuite={etape === '' ? (parEtape?.sans_suite ?? 0) : 0} filtrer={filtrer} />
      ) : (
        <div className="space-y-6">
          {GROUPES.map((g) => <Groupe key={g.id} groupe={g} lignes={lignes} parEtape={parEtape} choisie={etape} />)}
        </div>
      )}
      <Pagination page={page} lastPage={dernierePage} total={liste.data?.meta.total} onChange={allerPage} />
    </div>
  );
}

function Groupe({ groupe, lignes, parEtape, choisie }: { groupe: GroupeEtapes; lignes: Apporteur[]; parEtape: ParEtape | undefined; choisie: Etape | '' }) {
  // Sur toute la page : deux homonymes peuvent être dans deux tableaux.
  const noms = lignes.map(nomDe);
  const de = (etapes: readonly Etape[]) => lignes.filter((a) => etapes.includes(etapeDe(a)));
  const [siennes, aPart] = [de(groupe.etapes), de(groupe.aPart?.etapes ?? [])];
  if (siennes.length + aPart.length === 0) return null;
  return (
    <section aria-label={groupe.titre} className="space-y-3">
      <h2 className="text-lg font-semibold">{groupe.titre}{siennes.length === 0 ? null : <Nombre etapes={groupe.etapes} parEtape={parEtape} choisie={choisie} />}</h2>
      {siennes.length === 0 ? null : <Tableau lignes={siennes} noms={noms} />}
      {groupe.aPart === undefined || aPart.length === 0 ? null : (
        <>
          <h3 className="pt-1 font-semibold text-slate-700 dark:text-slate-300">{groupe.aPart.titre}<Nombre etapes={groupe.aPart.etapes} parEtape={parEtape} choisie={choisie} /></h3>
          <Tableau lignes={aPart} noms={noms} />
        </>
      )}
    </section>
  );
}

/** Le nombre vient du serveur : il vaut pour toutes les pages, pas pour celle-ci. */
function Nombre({ etapes, parEtape, choisie }: { etapes: readonly Etape[]; parEtape: ParEtape | undefined; choisie: Etape | '' }) {
  if (parEtape === undefined) return null;
  const n = etapes.filter((e) => choisie === '' || e === choisie).reduce((total, e) => total + (parEtape[e] ?? 0), 0);
  return <>{' '}<span className="ml-1 text-base font-normal text-slate-600 dark:text-slate-400">{n}</span></>;
}

function Tableau({ lignes, noms }: { lignes: Apporteur[]; noms: ReadonlyArray<string | null> }) {
  return (
    <Card>
      <table className="w-full table-fixed text-sm">
        <thead>
          <tr className="text-left text-slate-600 dark:text-slate-400 [&>th]:pb-2 [&>th]:pr-2 [&>th]:font-medium">
            <th scope="col" className="w-[36%] md:w-1/2">Nom</th>
            <th scope="col">Étape</th>
            <th scope="col" className="w-[5.5rem] md:w-40">Date</th>
          </tr>
        </thead>
        <tbody>
          {lignes.map((a) => {
            const homonyme = nomDe(a) !== null && noms.filter((n) => n === nomDe(a)).length > 1;
            return (
              <tr key={a.id} className="border-t border-slate-200 dark:border-slate-700 [&>td]:py-3 [&>td]:pr-2">
                <td>
                  <Link to="/apporteurs/$apporteurId" params={{ apporteurId: a.id }} className="font-medium underline [overflow-wrap:anywhere]">{nomOuReference(a)}</Link>
                  {homonyme ? <span className="block text-xs text-slate-600 dark:text-slate-400 [overflow-wrap:anywhere]">{a.reference_externe}</span> : null}
                </td>
                <td><StatusPill tone={TON_ETAPE[etapeDe(a)]}>{LIBELLE_ETAPE[etapeDe(a)]}</StatusPill></td>
                <td className="whitespace-nowrap">{formaterDate(dateEtape(a))}</td>
              </tr>
            );
          })}
        </tbody>
      </table>
    </Card>
  );
}

function Vide({ sure, filtree, sansSuite, filtrer }: { sure: boolean; filtree: boolean; sansSuite: number; filtrer: (v: { etape?: string; recherche?: string }) => void }) {
  if (!sure) return <EmptyState title="Rien à afficher" description="Nous ne savons pas si votre compte peut lire cette liste : elle est peut-être vide, ou réservée." />;
  if (sansSuite > 0) {
    return <EmptyState title="Aucun apporteur en cours" action={<Button variant="secondary" onClick={() => filtrer({ etape: 'sans_suite' })}>Voir les sans suite ({sansSuite})</Button>} />;
  }
  if (filtree) return <EmptyState title="Aucun apporteur pour ce choix" action={<Button variant="secondary" onClick={() => filtrer({ etape: '', recherche: '' })}>Tout afficher</Button>} />;
  return <EmptyState title="Aucun apporteur" description="Aucun apporteur n'a encore été reçu. La liste se remplit quand le site les envoie. À faire : demander à la personne qui gère les réglages si cet envoi est allumé." />;
}

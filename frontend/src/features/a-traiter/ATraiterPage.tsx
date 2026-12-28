/**
 * V1-30 — L'ÉCRAN « À TRAITER » : tout ce qui attend une décision, au même endroit.
 *
 * Quatre onglets, qui REPRENNENT tels quels les écrans d'avant (mêmes appels au serveur, mêmes boutons, mêmes
 * protections) :
 *  - Doublons      → la file des doublons à vérifier ;
 *  - Propositions  → les valeurs venues d'un tiers, à accepter ou refuser (propriétaire seul) ;
 *  - Effacements   → les demandes d'effacement des personnes ;
 *  - Arbitrage     → les personnes à rattacher (ancienne adresse `/console/arbitrage`).
 *
 * L'onglet vient de l'adresse (`?onglet=…`) : un lien, un signet ou « page précédente » rouvrent le bon onglet.
 * L'ancien onglet « Personnes » (aucune décision à y prendre) mène à sa page, « Newsletter et guide ».
 * Les chiffres des onglets sont ceux de la pastille du menu (`/crm/a-traiter/compteurs`). Ils ne sont JAMAIS
 * inventés : inconnus ou en échec, on n'affiche rien et on le dit.
 */
import { useQueryClient } from '@tanstack/react-query';
import { Navigate, useNavigate, useSearch } from '@tanstack/react-router';
import { PageHeader, Tabs, TitreDansOngletContext, type TabItem } from '@/components/ui';
import { DoublonsPage } from '@/features/doublons/DoublonsPage';
import { PropositionsPage } from '@/features/propositions/PropositionsPage';
import { EffacementsDemandesPage } from '@/features/rgpd/EffacementsDemandesPage';
import { ArbitragePage } from '@/features/crm-console/ArbitragePage';
import { useConsoleFeatures } from '@/features/crm-console/useConsoleFeatures';
import { useEstOwnerEtat } from '@/features/propositions/useEstOwner';
import { AccesRefuse, Chargement, Erreur, Vide } from '@/features/origines/Etats';
import { avecTotalATraiter, CLES_ONGLETS_A_TRAITER, libelleTotalATraiter, useCompteursATraiter, type CleCompteur } from './compteurs';

export type OngletATraiter = 'doublons' | 'propositions' | 'effacements' | 'arbitrage';

export const ONGLETS_A_TRAITER: ReadonlyArray<{ id: OngletATraiter; label: string; compteur?: CleCompteur }> = [
  { id: 'doublons', label: 'Doublons', compteur: 'doublons' },
  { id: 'propositions', label: 'Propositions', compteur: 'propositions' },
  { id: 'effacements', label: 'Effacements', compteur: 'demandes_rgpd' },
  { id: 'arbitrage', label: 'Personnes à rattacher', compteur: 'a_rattacher' },
];

/** Files du propriétaire seul. */
const COMPTEURS_RESERVES: ReadonlySet<CleCompteur> = new Set<CleCompteur>(['propositions', 'demandes_rgpd']);

/** L'onglet demandé par l'adresse, vérifié : une adresse écrite à la main n'est pas sûre. */
export function ongletDeLAdresse(valeur: unknown): OngletATraiter {
  return ONGLETS_A_TRAITER.find((o) => o.id === valeur)?.id ?? 'doublons';
}

export function ATraiterPage() {
  const recherche: Record<string, unknown> = useSearch({ strict: false });
  return recherche['onglet'] === 'personnes' ? <Navigate to="/console/lettre-et-guide" replace /> : <Onglets recherche={recherche} />;
}

function Onglets({ recherche }: { recherche: Record<string, unknown> }) {
  const navigate = useNavigate();
  const onglet = ongletDeLAdresse(recherche['onglet']);

  const consoleOuverte = useConsoleFeatures().console_v2;
  const compteurs = useCompteursATraiter(consoleOuverte);
  const lus = avecTotalATraiter(compteurs.data);
  const owner = useEstOwnerEtat();
  const cache = useQueryClient();

  const items: Array<TabItem<OngletATraiter>> = ONGLETS_A_TRAITER.map((o) => {
    const n = o.compteur === undefined ? undefined : lus?.[o.compteur];
    return { id: o.id, label: o.label, ...(typeof n === 'number' && n > 0 ? { count: n } : {}) };
  });

  const total = lus?.a_traiter;
  // Un compteur illisible (`null`) ne vaut pas 0 : le total est alors partiel, et « Rien à traiter » serait faux.
  // Une file que le serveur dit sans objet dans cet univers n'est pas illisible : elle n'existe pas.
  const illisibles = lus === undefined ? [] : CLES_ONGLETS_A_TRAITER.filter((c) => lus[c] === null && compteurs.data?.sans_objet?.includes(c) !== true);
  // Compteurs réservés : le serveur rend `null` à tout autre rôle que propriétaire, ce n'est pas une panne. On ne
  // les ignore que si le rôle a été LU : un rôle illisible laisse le doute, donc l'alerte.
  const autreRole = owner.roleLu && !owner.estOwner;
  const partiel = illisibles.some((c) => !autreRole || !COMPTEURS_RESERVES.has(c));
  const enLecture = compteurs.isPending || (owner.enAttente && illisibles.some((c) => COMPTEURS_RESERVES.has(c)));
  let resume: string;
  if (!consoleOuverte) resume = 'Les chiffres ne sont pas affichés tant que la console n’est pas ouverte.';
  else if (enLecture) resume = 'Lecture des chiffres…';
  else if (compteurs.isError) resume = 'Les chiffres n’ont pas pu être lus pour le moment.';
  else if (typeof total !== 'number') resume = 'Les chiffres ne sont pas disponibles pour le moment.';
  else if (partiel) {
    resume = `Un compteur n’a pas pu être lu : ${total === 0 ? 'rien dans les files lues' : `${libelleTotalATraiter(total)} au moins`}, la pastille du menu est partielle.`;
  } else if (total === 0) resume = 'Rien à traiter pour le moment.';
  else resume = `${libelleTotalATraiter(total)}.`;

  return (
    <div>
      <PageHeader title="À traiter" subtitle="Ce qui attend une décision de votre part, onglet par onglet." />
      <p role="status" aria-live="polite" data-resume-a-traiter className="mb-3 text-sm text-slate-600 dark:text-slate-300">
        {resume}
      </p>
      {consoleOuverte && compteurs.isError ? (
        <div className="mb-4">
          {/* La panne touche souvent aussi le bloc de l'onglet : on relit tout ce qui est affiché. */}
          <Erreur onRetry={() => void cache.refetchQueries({ type: 'active' })} />
        </div>
      ) : null}
      {consoleOuverte && !enLecture && !compteurs.isError && partiel ? (
        <div role="alert" data-compteur-illisible className="mb-4 rounded-md border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900 dark:border-amber-700 dark:bg-amber-950/40 dark:text-amber-200">
          Un compteur n’a pas pu être lu, donc la pastille du menu est partielle. Les onglets restent ouverts : vérifiez-les un par un.
        </div>
      ) : null}
      {consoleOuverte && !enLecture && !compteurs.isError && !partiel && total === 0 ? (
        <div className="mb-4">
          <Vide titre="Rien à traiter" description="Aucun doublon, aucune proposition ni aucune demande n’attend. Les onglets restent ouverts si vous voulez tout revoir." />
        </div>
      ) : null}
      {consoleOuverte && enLecture ? <Chargement texte="Lecture des chiffres…" /> : null}

      <Tabs
        items={items}
        value={onglet}
        onChange={(suivant) => void navigate({ to: '/a-traiter', search: { onglet: suivant } as never })}
        className="mb-4"
      />

      <TitreDansOngletContext.Provider value>
      <div role="tabpanel" aria-label={ONGLETS_A_TRAITER.find((o) => o.id === onglet)?.label}>
        {onglet === 'doublons' ? <DoublonsPage /> : null}
        {onglet === 'effacements' ? <EffacementsDemandesPage /> : null}
        {onglet === 'arbitrage' ? <ArbitragePage /> : null}
        {onglet === 'propositions' ? (
          owner.enAttente ? (
            <Chargement texte="Vérification de vos droits…" />
          ) : owner.estOwner ? (
            <PropositionsPage />
          ) : (
            <AccesRefuse>
              Les propositions venues d’un tiers sont réservées au propriétaire. Il les voit et décide de les accepter ou de les refuser. Si vous pensez que c’est une erreur, parlez-en au propriétaire.
            </AccesRefuse>
          )
        ) : null}
      </div>
      </TitreDansOngletContext.Provider>
    </div>
  );
}

/** Étape 1 — Qui reçoit ? Public (V2-36e), puis cible du CRM avec ses exclusions, ou campagne au réseau. */
import { useMemo, useState } from 'react';
import { AlertTriangle } from 'lucide-react';
import { Skeleton } from '@/components/ui';
import { Bloc, BoutonRaisonne, CHAMP, Puces } from './composants';
import { NePasEcrireA } from './NePasEcrireA';
import { CaseDejaRecus } from '../campagnes/composants/CaseDejaRecus';
import { useEstimation, type CibleProposee } from './api';
import { messageErreur } from '../infrastructure/composants/format';
import { CIBLE_TOUS, cibleDeContrat, estReseau, type PublicVise, type Saisie } from './saisie';
import { PublicReseau } from './PublicReseau';
import { CriteresApporteurs } from '@/features/audiences/apporteurs/CriteresApporteurs';
import { FiltreReseau, MENTION_ESTIMATION } from './FiltreReseau';
import { cn } from '@/components/ui';

type TypeAffiche = CibleProposee['type'];

const PUBLICS: { id: PublicVise; libelle: string }[] = [
  { id: 'tout', libelle: 'Tout le monde' },
  { id: 'apporteurs', libelle: 'Tous les apporteurs' },
  { id: 'contacts', libelle: 'Tous les contacts du CRM' },
  { id: 'segment', libelle: 'Une partie de mes contacts' },
];

const LIBELLE_TYPE: Record<TypeAffiche, string> = { etiquette: 'Étiquette', audience: 'Segment', liste: 'Liste', carnet: 'Entreprise', tous: 'Tous les contacts' };

type EffetExclusion = NonNullable<NonNullable<ReturnType<typeof useEstimation>['data']>['exclusions_par_element']>[number];

/** À relire : l'élément n'écarte personne, ou l'entreprise reste contactée par une autre adresse. */
/** Les autres raisons du serveur (`SelectionDestinataires::MOTIFS`). Sans elles, le compte des joignables ne tombe pas juste. */
const RETRAITS: Record<string, string> = {
  ne_pas_demarcher: 'entreprises à ne pas démarcher', adresse_hors_prospection: 'apporteurs du réseau, jamais démarchés', rgpd_en_cours: 'demandes RGPD en cours', presse: 'presse', deja_en_sequence: 'déjà dans une campagne en cours', deja_repondu: 'réponse ou refus déjà reçu, d’eux ou d’un collègue',
  doublon: 'doublons', sans_contact: 'fiches sans contact', sans_adresse: 'sans adresse e-mail', sans_entreprise: 'sans entreprise', fiche_supprimee: 'fiches à la corbeille',
  ressemble_a_un_refus: 'ressemble à une personne qui a refusé, à vérifier',
  generique_cible: 'adresses génériques', entreprise_deja_couverte: 'autres personnes d’une entreprise déjà comptée', presentation_dementie: 'présentation démentie', hors_reseau: 'hors du réseau choisi', site_non_verifie: 'Adresse ou site non vérifié',
  non_verifiee: 'adresses construites à partir d’un nom, jamais lues ailleurs',
  deja_recu_campagne: 'ont déjà reçu cette campagne', campagne_exclue: 'ont reçu une campagne que vous excluez', sollicitee_recemment: 'sollicitées trop récemment par une autre campagne', fonction_non_retenue: 'fonction non demandée par le segment', personne_non_cochee: 'personnes non cochées dans la liste du segment',
  adresse_invalide: 'adresses invalides', adresse_risquee: 'adresses risquées', adresse_a_verifier: 'adresses jamais vérifiées (à vérifier avant l’envoi)',
  segment_ferme: 'entreprises (segment fermé : après ouverture, dupliquer la campagne)', hors_segment: 'fiches hors de tout segment',
  information_a_donner: 'fiches qui attendent une information (article 14) : informées depuis 15 jours, dupliquer la campagne',
};
/** Dites à part, ou sous-compte déjà inclus ailleurs. */
const DITES_A_PART = new Set(['opposition', 'clients', 'client', 'client_console', 'adresses_partagees', 'saisies', 'sans_contact_generique_disponible']);

function autresRetraits(exclusions: Record<string, number>): [string, number][] {
  return Object.entries(exclusions).filter(([cle, n]) => n > 0 && !DITES_A_PART.has(cle)).map(([cle, n]) => [RETRAITS[cle] ?? 'autres raisons', n]);
}

const aSignaler = (x: EffetExclusion) => x.ecartees === 0 || (x.restent_contactees ?? 0) > 0;

const resteContactee = (n: number) =>
  n === 0 ? '' : `, mais ${n.toLocaleString('fr-FR')} ${n > 1 ? 'entreprises restent contactées' : 'entreprise reste contactée'} par une autre adresse que celle exclue`;

export function EtapeCible({
  saisie,
  modifier,
  cibles,
  brouillonId,
  suite,
  rechoisir = false,
}: {
  saisie: Saisie;
  modifier: (patch: Partial<Saisie>) => void;
  cibles: readonly CibleProposee[];
  /** Brouillon dont l'étape 1 est enregistrée ; `null` : rien à estimer encore. */
  brouillonId: string | null;
  suite: () => void;
  /** Brouillon rouvert sans cible (copie sans ses destinataires) : on invite à la choisir de nouveau. */
  rechoisir?: boolean;
}) {
  const types = useMemo(() => (['etiquette', 'audience', 'liste', 'carnet'] as const).filter((t) => cibles.some((c) => c.type === t)), [cibles]);
  const [typeChoisi, setTypeChoisi] = useState<TypeAffiche>((saisie.cible?.type !== 'tous' ? saisie.cible?.type : undefined) ?? types[0] ?? 'etiquette');
  const visibles = cibles.filter((c) => c.type === typeChoisi);
  const estimation = useEstimation(brouillonId, cibleDeContrat(saisie));
  const e = estimation.data;
  const autres = autresRetraits(e?.exclusions ?? {});
  const clients = (e?.exclusions['clients'] ?? 0) + (e?.exclusions['client'] ?? 0) + (e?.exclusions['client_console'] ?? 0);
  const dOffice = (e?.exclusions['opposition'] ?? 0) + clients + (e?.exclusions['adresses_partagees'] ?? 0) + autres.reduce((n, [, v]) => n + v, 0);
  const saisies = e?.exclusions['saisies'] ?? 0;
  const evaluees = e?.exclusions_evaluees !== false;
  const parElement = e?.exclusions_par_element ?? [];
  const examinees = e?.complet === false ? ' parmi les personnes examinées' : '';
  const reseau = estReseau(saisie);

  const choisirPublic = (p: PublicVise) => {
    if (p === saisie.public) return;
    const garde = p === 'segment' && saisie.cible?.type !== 'tous' ? saisie.cible : null;
    modifier({ public: p, criteres: {}, periode: { du: '', au: '' }, cible: p === 'contacts' ? CIBLE_TOUS : garde });
  };

  return (
    <Bloc titre="Qui reçoit ?" mot="Étape 1 sur 5" etiquette="Étape 1">
      <div className="mb-4">
        <label htmlFor="nom-campagne" className="mb-1 block text-xs font-medium text-slate-600">Nom de la campagne</label>
        <input
          id="nom-campagne"
          type="text"
          className={CHAMP}
          value={saisie.nom}
          maxLength={120}
          onChange={(ev) => { modifier({ nom: ev.target.value, nomModifie: true }); }}
        />
      </div>

      <div className="mb-4">
        <p className="mb-1 text-xs font-medium text-slate-600">Public</p>
        <Puces<PublicVise> libelle="Public" options={PUBLICS} valeur={saisie.public} onChange={choisirPublic} />
      </div>

      {saisie.public === 'segment' && !reseau ? (
        <>
          <Puces<TypeAffiche>
            libelle="Type de cible"
            options={types.map((t) => ({ id: t, libelle: LIBELLE_TYPE[t] }))}
            valeur={typeChoisi}
            onChange={setTypeChoisi}
          />

          <div role="radiogroup" aria-label="Cible" className="mt-4 grid gap-3 sm:grid-cols-2">
            {visibles.map((c) => {
              const choisie = saisie.cible?.type === c.type && saisie.cible.reference === c.reference;
              return (
                <label
                  key={`${c.type}:${c.reference}`}
                  className={cn(
                    'block min-h-11 cursor-pointer rounded-xl p-3 ring-1 transition',
                    choisie ? 'bg-produit-pale ring-2 ring-produit' : 'bg-white ring-slate-200 hover:bg-slate-50',
                  )}
                >
                  <span className="flex items-center gap-2">
                    <input
                      type="radio"
                      name="cible"
                      className="h-4 w-4 accent-[var(--color-produit)]"
                      checked={choisie}
                      onChange={() => {
                        modifier({
                          cible: { type: c.type, reference: c.reference, libelle: c.libelle },
                          ...(saisie.nomModifie ? {} : { nom: `Campagne ${c.libelle}` }),
                        });
                      }}
                    />
                    <strong className="min-w-0 break-words text-sm text-slate-900">{c.libelle}</strong>
                  </span>
                  {c.total === null ? (
                    <span className="mt-1 block text-sm text-slate-600">Nombre de membres non calculé</span>
                  ) : (
                    <span className="mt-1 block text-2xl font-semibold tracking-tight text-slate-900">{c.total.toLocaleString('fr-FR')} <span className="text-sm font-normal text-slate-600">{c.total > 1 ? 'membres' : 'membre'}</span></span>
                  )}
                  {c.provisoire === true ? <span className="mt-1 block text-sm font-medium text-amber-900">Nombre provisoire : ce segment n’est pas complet.</span> : null}
                </label>
              );
            })}
          </div>
        </>
      ) : null}
      {saisie.public === 'segment' || saisie.public === 'apporteurs' ? (
        <div className="mt-3">
          {/* « + critère » : un segment d'apporteurs remplace la cible du CRM. Un seul emplacement, pour garder le focus au clavier. */}
          <CriteresApporteurs segment={{ criteres: saisie.criteres, periode: saisie.periode }} changer={(x) => { modifier({ criteres: x.criteres, periode: x.periode, cible: null }); }} />
        </div>
      ) : null}

      {reseau ? (
        <PublicReseau saisie={saisie} modifier={modifier} brouillonId={brouillonId} />
      ) : (
        <>
          <FiltreReseau
            reseaux={saisie.reseaux}
            modifier={(reseaux) => { modifier({ reseaux, reseauxModifies: true }); }}
            mots={saisie.mots}
            guides={saisie.guides}
            modifierContenu={(patch) => { modifier({ ...patch, reseauxModifies: true }); }}
          />

          <div className="mt-4 rounded-xl bg-slate-50 p-3 ring-1 ring-slate-200" role="status" aria-live="polite">
            {saisie.cible === null ? (
              <p className="text-sm text-slate-600">
                {rechoisir ? <strong className="block text-slate-900">Choisissez de nouveau les destinataires.</strong> : null}
                Choisissez une cible pour voir combien d’adresses sont joignables.
              </p>
            ) : brouillonId === null ? (
              <p className="text-sm text-slate-600">Le nombre de personnes joignables s’affichera à votre premier changement, ou en revenant ici après « Continuer ».</p>
            ) : estimation.isError ? (
              <p className="text-sm text-rose-800">{messageErreur(estimation.error, 'Le nombre de personnes joignables n’a pas pu être calculé.')}</p>
            ) : e === undefined ? (
              <Skeleton className="h-10 w-full" />
            ) : (
              <>
                <p className="text-sm text-slate-900" data-testid="joignables-estimes">
                  {!evaluees ? (
                    <>Joignables non évalués : les exclusions ne sont pas encore calculées.</>
                  ) : e.complet === false ? (
                    <>Joignables : <strong>au moins {e.restant.toLocaleString('fr-FR')} sur {e.total.toLocaleString('fr-FR')} examinés</strong></>
                  ) : (
                    <>Joignables : <strong>{e.restant.toLocaleString('fr-FR')}</strong></>
                  )}
                </p>
                {!evaluees ? null : <p className="mt-1 text-sm text-slate-900"><strong>{dOffice.toLocaleString('fr-FR')} adresses retirées d’office</strong></p>}
                {!evaluees ? null : (
                  <p className="mt-0.5 text-sm text-slate-600">
                    Oppositions ({e.exclusions['opposition'] ?? 0}), clients et affaires en cours ({clients}), adresses partagées ({e.exclusions['adresses_partagees'] ?? 0}){autres.map(([nom, v]) => `, ${nom} (${v.toLocaleString('fr-FR')})`).join('')}.
                  </p>
                )}
                {saisie.reseaux.length > 0 ? <p className="mt-1 text-sm text-slate-600">{MENTION_ESTIMATION}</p> : null}
                {saisies > 0 ? <p className="mt-1 text-sm text-slate-600">{saisies.toLocaleString('fr-FR')} de plus selon vos exclusions.</p> : null}
                {evaluees && parElement.length > 0 ? (
                  <ul aria-label="Effet de vos exclusions" className="mt-1 space-y-0.5 text-sm text-slate-600">
                    {parElement.map((x, i) => (
                      <li key={i} className={cn('break-words', aSignaler(x) && 'font-medium text-amber-900')}>
                        {aSignaler(x) ? <AlertTriangle className="mr-1 inline h-3.5 w-3.5 text-amber-600" aria-hidden /> : null}
                        {x.ecartees === 0
                          ? `« ${x.element} » n’écarte personne${examinees} : vérifiez son écriture.`
                          : `« ${x.element} » écarte ${x.ecartees.toLocaleString('fr-FR')} ${x.ecartees > 1 ? 'personnes' : 'personne'}${examinees}${resteContactee(x.restent_contactees ?? 0)}.`}
                      </li>
                    ))}
                  </ul>
                ) : null}
                {evaluees && parElement.length === 0 && saisies === 0 && saisie.exclusionsLibres.trim() !== '' ? <p className="mt-1 text-sm text-slate-600">Vos exclusions ne retirent personne de plus : vérifiez leur orthographe.</p> : null}
              </>
            )}
          </div>

          <NePasEcrireA saisie={saisie} modifier={modifier} brouillonId={brouillonId}>
            <div className="mt-4">
              <label htmlFor="exclusions-libres" className="mb-1 block text-xs font-medium text-slate-600">Exclure aussi (facultatif)</label>
              <input
                id="exclusions-libres"
                type="text"
                className={CHAMP}
                value={saisie.exclusionsLibres}
                aria-describedby="exclusions-libres-aide"
                onChange={(ev) => { modifier({ exclusionsLibres: ev.target.value }); }}
              />
              <span id="exclusions-libres-aide" className="mt-1 block text-sm text-slate-600">Organisations (mots entiers du nom ou de l’enseigne) ou domaines comme exemple.fr (adresse e-mail ou site), séparés par une virgule. Un domaine s’écrit seul, sans autre mot. Jamais une adresse e-mail.</span>
            </div>

            <CaseDejaRecus
              libelle="Exclure ceux qui ont déjà reçu le premier message"
              valeur={saisie.exclureDejaRecus}
              onChange={(v) => { modifier({ exclureDejaRecus: v, exclureModifie: true }); }}
            />
          </NePasEcrireA>

          <div className="mt-6 flex flex-wrap gap-2">
            <BoutonRaisonne variant="primary" raison={saisie.cible === null ? 'Choisissez d’abord qui reçoit : une étiquette, un segment ou une liste.' : null} onClick={suite}>
              Continuer : message
            </BoutonRaisonne>
          </div>
        </>
      )}
    </Bloc>
  );
}

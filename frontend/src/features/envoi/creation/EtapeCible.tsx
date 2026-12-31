/** Étape 1 — Qui reçoit ? Public (V2-36e), puis cible du CRM avec ses exclusions, ou campagne au réseau. */
import { useMemo, useState } from 'react';
import { AlertTriangle } from 'lucide-react';
import { Skeleton } from '@/components/ui';
import { Bloc, BoutonRaisonne, CHAMP, Puces } from './composants';
import { NePasEcrireA } from './NePasEcrireA';
import { CaseDejaRecus } from '../campagnes/composants/CaseDejaRecus';
import { useEstimation, type CibleProposee } from './api';
import { lignesDeRetrait } from './motifs';
import { Retraits, VoirExemples } from './Retraits';
import { AdresseGenerale } from './AdresseGenerale';
import { messageErreur } from '../infrastructure/composants/format';
import { CIBLE_TOUS, cibleDeContrat, estReseau, type PublicVise, type Saisie } from './saisie';
import { PublicReseau } from './PublicReseau';
import { CriteresApporteurs } from '@/features/audiences/apporteurs/CriteresApporteurs';
import { FiltreReseau, MENTION_ESTIMATION } from './FiltreReseau';
import { cn } from '@/components/ui';
import { estDeCollecte, nomEtiquette } from '@/lib/etiquettes';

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
  const duType = cibles.filter((c) => c.type === typeChoisi);
  // Une collecte sans personne encombre le choix : elle est repliée, sauf si c'est celle qui est choisie.
  const estRepliee = (c: CibleProposee) =>
    c.type === 'etiquette' && c.total === 0 && c.provisoire !== true && estDeCollecte(c.reference) && !(saisie.cible?.type === c.type && saisie.cible.reference === c.reference);
  const visibles = duType.filter((c) => !estRepliee(c));
  const repliees = duType.filter(estRepliee);
  const cible = cibleDeContrat(saisie);
  const estimation = useEstimation(brouillonId, cible);
  const e = estimation.data;
  const dOffice = lignesDeRetrait(e?.exclusions ?? {}).reduce((n, l) => n + l.total, 0);
  const saisies = e?.exclusions['saisies'] ?? 0;
  const evaluees = e?.exclusions_evaluees !== false;
  const parElement = e?.exclusions_par_element ?? [];
  const examinees = e?.complet === false ? ' parmi les personnes examinées' : '';
  const reseau = estReseau(saisie);
  const versionApercu = JSON.stringify([cible, estimation.dataUpdatedAt]);

  const choisirPublic = (p: PublicVise) => {
    if (p === saisie.public) return;
    const garde = p === 'segment' && saisie.cible?.type !== 'tous' ? saisie.cible : null;
    modifier({ public: p, criteres: {}, periode: { du: '', au: '' }, cible: p === 'contacts' ? CIBLE_TOUS : garde });
  };

  const carte = (c: CibleProposee) => {
    const choisie = saisie.cible?.type === c.type && saisie.cible.reference === c.reference;
    const libelle = c.type === 'etiquette' ? nomEtiquette(c.reference, c.libelle) : c.libelle;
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
                cible: { type: c.type, reference: c.reference, libelle },
                ...(saisie.nomModifie ? {} : { nom: `Campagne ${libelle}` }),
              });
            }}
          />
          <strong className="min-w-0 break-words text-sm text-slate-900">{libelle}</strong>
        </span>
        {c.total === null ? (
          <span className="mt-1 block text-sm text-slate-600">{c.type === 'etiquette' ? 'Calcul en cours : le nombre va s’afficher.' : 'Nombre de membres non calculé'}</span>
        ) : (
          <span className="mt-1 block text-2xl font-semibold tracking-tight text-slate-900">{c.total.toLocaleString('fr-FR')} <span className="text-sm font-normal text-slate-600">{c.total > 1 ? 'membres' : 'membre'}</span></span>
        )}
        {c.provisoire !== true ? null : c.type === 'etiquette' ? (
          <span className="mt-1 block text-sm text-slate-600">Mise à jour du nombre en cours.</span>
        ) : (
          <span className="mt-1 block text-sm font-medium text-amber-900">Nombre provisoire : ce segment n’est pas complet.</span>
        )}
      </label>
    );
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
            {visibles.map(carte)}
            {repliees.length === 0 ? null : (
              <details className="sm:col-span-2">
                <summary className="min-h-11 cursor-pointer content-center text-sm font-medium text-slate-700">Voir aussi les étiquettes vides ({repliees.length})</summary>
                <div className="mt-2 grid gap-3 sm:grid-cols-2">{repliees.map(carte)}</div>
              </details>
            )}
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
                {evaluees && e.complet === false ? (
                  <p className="mt-1 text-sm text-slate-600">Ce n’est pas le total : seules les {e.total.toLocaleString('fr-FR')} premières fiches ont été lues. Le nombre exact sera connu à la préparation de la campagne.</p>
                ) : null}
                {!evaluees ? null : <p className="mt-1 text-sm text-slate-900"><strong>{dOffice.toLocaleString('fr-FR')} adresses retirées d’office</strong>{examinees}</p>}
                {!evaluees || brouillonId === null || cible === null ? null : (
                  <>
                    <Retraits exclusions={e.exclusions} brouillonId={brouillonId} cible={cible} version={versionApercu} />
                    <VoirExemples key={versionApercu} brouillonId={brouillonId} cible={cible} motif="retenus" nom="personnes retenues" />
                  </>
                )}
                {e.adresse_generale === undefined ? null : <AdresseGenerale apercu={e.adresse_generale} />}
                {evaluees && saisie.exclureDejaRecus && saisie.sequence[0]?.message_id === '' ? <p className="mt-1 text-sm text-slate-600">Les personnes qui ont déjà reçu le même message seront comptées une fois le message choisi.</p> : null}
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

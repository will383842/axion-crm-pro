/**
 * Règles et horaires (DM2-CNF) : des règles en phrases, DURCIR SEULEMENT.
 * Pression commerciale, frein « réponses en attente » (15 par jour), fenêtre
 * d'envoi, jours ouvrés. Maquette : `maquettes/regles-prudence.html`.
 */
import { useEffect, useId, useState } from 'react';
import { PageHeader, StatusPill } from '@/components/ui';
import { Button } from '@/components/ui';
import { useEnregistrerRegles, useRegles } from '@/features/envoi/conformite/composants/api';
import { Annonce, Bloc, CLASSE_BOUTON_MOBILE, CLASSE_CHAMP, Etat, Etiquette, messageDErreur } from '@/features/envoi/conformite/composants/commun';
import { CHAMPS_NOMBRE, exigence, saisiePermise, valeurPermise, verifierDurcissement, type ChampNombre, type ReglesPrudence } from '@/features/envoi/conformite/composants/regles';
import { NoteProprietaire } from '../composants/NoteProprietaire';
import { OngletsReglages } from './OngletsReglages';

type Nombre = ChampNombre;

const DELAI_MIN = 30;
const DELAI_MAX = 365;

const NOMBRES = CHAMPS_NOMBRE;

const LIBELLES: Record<Nombre, string> = {
  pause_si_refus_pct: 'Seuil d’adresses refusées',
  pause_si_plaintes_pour_mille: 'Seuil de plaintes',
  frein_reponses_par_jour: 'Frein « réponses en attente »',
  pression_max_par_organisation_30j: 'Messages par organisation',
};

function Formulaire({ actuel }: { actuel: ReglesPrudence }) {
  const id = useId();
  const [brouillon, setBrouillon] = useState<ReglesPrudence>(actuel);
  const [message, setMessage] = useState<{ texte: string; ton: 'ok' | 'erreur' } | null>(null);
  const enregistrer = useEnregistrerRegles();
  // Texte saisi tel quel : un champ vidé n'est JAMAIS converti en 0 (durcissement irréversible).
  const [texte, setTexte] = useState<Partial<Record<Nombre, string>>>({});
  const [texteDelai, setTexteDelai] = useState<string | undefined>(undefined);
  useEffect(() => {
    setBrouillon(actuel);
    setTexte({});
    setTexteDelai(undefined);
  }, [actuel]);
  const invalides = NOMBRES.filter((c) => texte[c] !== undefined && !saisiePermise(c, texte[c]));

  // Délai de recontact : celui que le serveur applique, montré tel quel (absent : rien n'est affiché, aucun nombre n'est supposé).
  // On ne juge que ce qui est saisi : de 30 à 365 jours, et il ne peut que monter.
  const delaiActuel = actuel.delai_recontact_jours;
  const delaiSaisi = texteDelai ?? String(delaiActuel ?? '');
  const delaiNombre = Number(delaiSaisi);
  const refusDelai: string[] = [];
  if (delaiActuel === undefined || delaiSaisi === String(delaiActuel)) {
    // Rien de changé : rien à juger, et rien à enregistrer.
  } else if (delaiSaisi.trim() === '' || !Number.isInteger(delaiNombre) || delaiNombre < DELAI_MIN || delaiNombre > DELAI_MAX) {
    refusDelai.push(`Délai avant de recontacter une personne : indiquez un nombre entier de ${DELAI_MIN} à ${DELAI_MAX} jours.`);
  } else if (delaiNombre < delaiActuel) {
    refusDelai.push(`Le délai avant de recontacter une personne ne peut que monter (actuellement ${delaiActuel} jours).`);
  }

  const refus = [...verifierDurcissement(actuel, brouillon), ...invalides.map((c) => `${LIBELLES[c]} : indiquez ${exigence(c)}.`), ...refusDelai];
  // Règles réellement actives : seuils renseignés (valeur permise, 0,5 compte) + test du matin toujours actif.
  const actives = NOMBRES.filter((c) => valeurPermise(c, actuel[c])).length + (actuel.test_du_matin_bloquant ? 1 : 0);
  const modifie = JSON.stringify(actuel) !== JSON.stringify(brouillon);

  const nombre = (cle: Nombre, etiquette: string, unite: string, pas = 1) => (
    <div>
      <Etiquette htmlFor={`${id}-${cle}`}>{etiquette}</Etiquette>
      <div className="flex items-center gap-2">
        <input
          id={`${id}-${cle}`}
          type="number"
          inputMode="decimal"
          min={cle === 'frein_reponses_par_jour' ? 0 : cle === 'pression_max_par_organisation_30j' ? 1 : 0}
          step={pas}
          value={texte[cle] ?? String(brouillon[cle])}
          onChange={(e) => {
            const v = e.target.value;
            setTexte((t) => ({ ...t, [cle]: v }));
            if (saisiePermise(cle, v)) setBrouillon((b) => ({ ...b, [cle]: Number(v) }));
          }}
          className={`${CLASSE_CHAMP} max-w-28`}
        />
        <span className="text-sm text-slate-600">{unite}</span>
      </div>
      <p className="mt-1 text-sm text-slate-500">Valeur actuelle : {actuel[cle]} (durcissable, jamais assouplie).</p>
    </div>
  );

  async function valider() {
    setMessage(null);
    try {
      const { delai_recontact_jours: delai, ...autres } = brouillon;
      await enregistrer.mutateAsync(delai === delaiActuel ? autres : brouillon);
      setMessage({ texte: 'Règles enregistrées.', ton: 'ok' });
    } catch (e) {
      setMessage({ texte: messageDErreur(e, 'L’enregistrement a échoué. Réessayez.'), ton: 'erreur' });
    }
  }

  return (
    <div className="space-y-4">
      <Bloc titre="Règles de prudence" droite={<StatusPill tone="success">{`${actives} active${actives > 1 ? 's' : ''}`}</StatusPill>}>
        <div className="grid gap-4 sm:grid-cols-2">
          {nombre('pause_si_refus_pct', 'Pause de la boîte si plus de … % d’adresses refusées', '%', 0.5)}
          {nombre('pause_si_plaintes_pour_mille', 'Pause de la campagne si plus de … plaintes pour 1 000 messages', 'pour 1 000', 0.5)}
          {nombre('frein_reponses_par_jour', 'Frein « réponses en attente » : au plus … réponses à traiter par jour avant de ralentir', 'par jour')}
          {nombre('pression_max_par_organisation_30j', 'Pression commerciale : au plus … messages par organisation sur 30 jours', 'messages')}
          {delaiActuel === undefined ? null : (<div>
            <Etiquette htmlFor={`${id}-delai`}>Délai : au moins … jours avant de recontacter une même personne</Etiquette>
            <div className="flex items-center gap-2">
              <input
                id={`${id}-delai`}
                type="number"
                inputMode="numeric"
                min={DELAI_MIN}
                max={DELAI_MAX}
                step={1}
                value={delaiSaisi}
                onChange={(e) => {
                  const v = e.target.value;
                  setTexteDelai(v);
                  const n = Number(v);
                  const permis = v.trim() !== '' && Number.isInteger(n) && n >= DELAI_MIN && n <= DELAI_MAX;
                  setBrouillon((b) => ({ ...b, delai_recontact_jours: permis ? n : delaiActuel }));
                }}
                className={`${CLASSE_CHAMP} max-w-28`}
              />
              <span className="text-sm text-slate-600">jours</span>
            </div>
            <p className="mt-1 text-sm text-slate-500">Valeur appliquée : {delaiActuel} jours (365 au plus, durcissable, jamais assouplie).</p>
            {actuel.delai_entreprise_jours === undefined ? null : (
              <p className="mt-1 text-sm text-slate-500">
                {actuel.delai_entreprise_jours === 0
                  ? 'Même entreprise : aucun délai entre deux campagnes différentes.'
                  : `Même entreprise : ${actuel.delai_entreprise_jours} jours entre deux campagnes différentes.`}
              </p>
            )}
          </div>)}
        </div>
        <p className="mt-3 text-sm text-slate-700">Si le test du matin échoue : rien ne part. Cette règle est toujours active.</p>
      </Bloc>

      <Bloc titre="Fenêtre d’envoi">
        <div className="grid gap-4 sm:grid-cols-2">
          <div>
            <Etiquette htmlFor={`${id}-de`}>De</Etiquette>
            <input id={`${id}-de`} type="time" value={brouillon.heure_de} onChange={(e) => setBrouillon((b) => ({ ...b, heure_de: e.target.value }))} className={`${CLASSE_CHAMP} max-w-40`} />
          </div>
          <div>
            <Etiquette htmlFor={`${id}-a`}>À</Etiquette>
            <input id={`${id}-a`} type="time" value={brouillon.heure_a} onChange={(e) => setBrouillon((b) => ({ ...b, heure_a: e.target.value }))} className={`${CLASSE_CHAMP} max-w-40`} />
          </div>
        </div>
        <label className="mt-3 flex min-h-9 items-start gap-2 text-sm text-slate-800 max-md:min-h-11">
          <input
            type="checkbox"
            checked={brouillon.jours_ouvres_seulement}
            disabled={actuel.jours_ouvres_seulement}
            onChange={(e) => setBrouillon((b) => ({ ...b, jours_ouvres_seulement: e.target.checked }))}
            className="mt-0.5 h-4 w-4"
          />
          <span>
            Jours ouvrés seulement
            <span className="block text-sm text-slate-500">Pas de week-end ni de jour férié français. Une fois activé, cela ne peut plus être rouvert.</span>
          </span>
        </label>
      </Bloc>

      {refus.length > 0 ? (
        <div role="alert" className="rounded-xl bg-amber-50 p-4 text-sm text-amber-900">
          <p className="font-semibold">Vous ne pouvez que durcir les règles.</p>
          <ul className="mt-1 list-disc pl-5">
            {refus.map((r) => (
              <li key={r}>{r}</li>
            ))}
          </ul>
        </div>
      ) : null}

      <div>
        <Button droit="gererEspace" disabled={refus.length > 0 || !modifie} loading={enregistrer.isPending} className={CLASSE_BOUTON_MOBILE} onClick={() => void valider()}>
          Enregistrer
        </Button>
        <Annonce message={message?.texte ?? null} ton={message?.ton ?? 'ok'} />
      </div>
    </div>
  );
}

export function ReglesPrudencePage() {
  const requete = useRegles();
  return (
    <div>
      <PageHeader title="Règles et horaires" surTitre="Envoi" subtitle="Des règles en phrases. Durcir seulement." />
      <OngletsReglages />
      <NoteProprietaire />
      <Etat requete={requete} contexte="les règles de prudence">
        {(d) => <Formulaire actuel={d} />}
      </Etat>
    </div>
  );
}

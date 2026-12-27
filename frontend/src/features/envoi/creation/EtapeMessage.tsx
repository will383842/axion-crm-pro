/** Étape 2 — Quel message ? Séquence de 1 à 3 messages, objets A/B, champs et valeurs de repli. */
import { useEffect, useState } from 'react';
import { Plus, Send, X } from 'lucide-react';
import { Button, Modal, useFermetureRetenue } from '@/components/ui';
import { Bloc, CHAMP, Interrupteur } from './composants';
import { aCorriger, useChamps, useContexte, useMessagesTypes, envoyerTestCampagne, type MessageTypeEtat } from './api';
import { ListeACorriger } from '../messages/composants/ListeACorriger';
import { messageErreur } from '../infrastructure/composants/format';
import { MESSAGE_A_CHOISIR, capacitesDe, cibleDeContrat, sequenceDeContrat, type Saisie } from './saisie';

function versionUtilisee(m: MessageTypeEtat | undefined) {
  if (!m) return undefined;
  const numero = m.version_validee ?? m.version_courante;
  return m.versions.find((v) => v.numero === numero);
}

/** Le texte tel qu'il partirait : une personne ne reçoit jamais deux fois le même, le second serait annulé au jour prévu. */
function texteDe(m: MessageTypeEtat | undefined): string | null {
  const v = versionUtilisee(m);
  return v ? JSON.stringify([v.objet, v.corps]) : null;
}

const RELANCE_TROP_TOT = 'Une relance part au moins 1 jour ouvré après le message précédent.';

const RELANCE_IDENTIQUE = 'Une personne ne reçoit jamais deux fois le même message : la relance serait annulée au jour prévu. Choisissez un message au texte différent.';

export function EtapeMessage({
  saisie,
  brouillonId,
  modifier,
  suite,
  retour,
  assurerBrouillon,
}: {
  saisie: Saisie;
  /** Brouillon déjà enregistré : les champs sont alors comptés sur les vrais destinataires de la cible. */
  brouillonId: string | null;
  /** `proposee` : valeur mise par l'écran, pas saisie par la personne. */
  modifier: (patch: Partial<Saisie>, proposee?: boolean) => void;
  /** Enregistre puis passe à la suite ; un refus est dit par l'assistant. */
  suite: () => void;
  retour: () => void;
  /** Enregistre le brouillon (au besoin) et rend son identifiant. */
  assurerBrouillon: () => Promise<string>;
}) {
  const messages = useMessagesTypes(false);
  const capacites = capacitesDe(useContexte().data);
  // Les capacités rejoignent la saisie : le contenu enregistré en dépend (jamais d'`objet_b` refusé).
  useEffect(() => {
    if (capacites.ab !== saisie.capacites.ab || capacites.boites !== saisie.capacites.boites || capacites.plafond !== saisie.capacites.plafond) modifier({ capacites }, true);
  }, [capacites.ab, capacites.boites, capacites.plafond]); // eslint-disable-line react-hooks/exhaustive-deps
  const liste = messages.data?.data ?? [];
  const connu = (id: string) => liste.some((m) => m.id === id);
  const connus = saisie.sequence.every((l) => connu(l.message_id));
  // Message déjà choisi mais absent de la liste (archivé, ou au-delà des plus récents) : la personne choisit, jamais l'écran.
  const absent = (id: string) => messages.data !== undefined && id !== MESSAGE_A_CHOISIR && !connu(id);
  const champs = useChamps(connus ? cibleDeContrat(saisie) : null, sequenceDeContrat(saisie), saisie.repli, brouillonId);
  const corrections = champs.data?.a_corriger ?? [];
  const [erreur, setErreur] = useState<string | null>(null);
  // « Continuer » refusé pour un délai à 0 : dit sous le champ, tant qu'il n'est pas corrigé.
  const [delaiRefuse, setDelaiRefuse] = useState(false);
  const [testOuvert, setTestOuvert] = useState(false);
  const [retourTest, setRetourTest] = useState<string | null>(null);
  const [envoiTest, setEnvoiTest] = useState(false);
  const retenue = useFermetureRetenue(envoiTest, () => { setTestOuvert(false); });

  const messageRelance = liste.find((m) => m.statut === 'valide' && !aCorriger(m));
  /** Rang (0…) de la première AUTRE étape qui porte déjà ce texte ; -1 : aucune. */
  const dejaPris = (m: MessageTypeEtat | undefined, ici: number) =>
    texteDe(m) === null ? -1 : saisie.sequence.findIndex((l, k) => k !== ici && texteDe(liste.find((x) => x.id === l.message_id)) === texteDe(m));
  const identique = (i: number) => dejaPris(liste.find((m) => m.id === saisie.sequence[i]?.message_id), i);
  const relanceNeuve = liste.find((m) => m.statut === 'valide' && !aCorriger(m) && dejaPris(m, -1) === -1);
  // Étape neuve seulement : le premier message validé est proposé.
  const neuve = saisie.sequence.some((l) => l.message_id === MESSAGE_A_CHOISIR);
  useEffect(() => {
    if (!neuve || messageRelance === undefined) return;
    modifier({ sequence: saisie.sequence.map((l) => (l.message_id === MESSAGE_A_CHOISIR ? { ...l, message_id: messageRelance.id } : l)) }, true);
  }, [neuve, messageRelance?.id]); // eslint-disable-line react-hooks/exhaustive-deps
  const premier = liste.find((m) => m.id === saisie.sequence[0]?.message_id);
  const objetA = versionUtilisee(premier)?.objet ?? '';

  const majLigne = (i: number, patch: Partial<Saisie['sequence'][number]>) => {
    modifier({ sequence: saisie.sequence.map((l, k) => (k === i ? { ...l, ...patch } : l)) });
  };

  const basculerAB = (actif: boolean) => {
    const propose = versionUtilisee(premier)?.objet_b ?? '';
    modifier({ ab: actif, ...(actif && saisie.objetB.trim() === '' ? { objetB: propose } : {}) });
  };

  const continuer = () => {
    setErreur(null);
    setDelaiRefuse(false);
    if (corrections.length > 0) {
      setErreur('Un champ de vos messages est mal écrit : corrigez le message type, ou choisissez-en un autre.');
      return;
    }
    if (saisie.sequence.some((l) => !liste.find((m) => m.id === l.message_id && m.statut === 'valide'))) {
      setErreur('Chaque message de la séquence doit être un message validé.');
      return;
    }
    if (saisie.sequence.some((_l, i) => identique(i) !== -1)) {
      setErreur(RELANCE_IDENTIQUE);
      return;
    }
    if (saisie.sequence.some((l, i) => i > 0 && l.delai_jours < 1)) {
      setDelaiRefuse(true);
      return;
    }
    if (capacites.ab && saisie.ab && saisie.objetB.trim() === '') {
      setErreur('Écrivez la version B de l’objet, ou désactivez le test A/B.');
      return;
    }
    suite();
  };

  const envoyerTest = async () => {
    setEnvoiTest(true);
    try {
      const id = await assurerBrouillon();
      setRetourTest(await envoyerTestCampagne(id, 1));
    } catch (e) {
      setRetourTest(messageErreur(e, 'Le test n’a pas pu partir. Réessayez dans un instant.'));
    } finally {
      setEnvoiTest(false);
      setTestOuvert(false);
    }
  };

  return (
    <Bloc titre="Quel message ?" mot="Étape 2 sur 5" etiquette="Étape 2">
      <h3 className="mb-2 text-sm font-semibold text-slate-900">
        {saisie.sequence.length === 1 ? '1 message' : `${saisie.sequence.length} messages, même fil`}
      </h3>
      <ol className="space-y-3">
        {saisie.sequence.map((ligne, i) => (
          <li key={i} className="rounded-xl bg-slate-50 p-3 ring-1 ring-slate-200">
            <div className="grid gap-3 sm:grid-cols-[1fr_auto_auto] sm:items-end">
              <div>
                <label htmlFor={`message-${i + 1}`} className="mb-1 block text-xs font-medium text-slate-600">{`Message ${i + 1}`}</label>
                <select
                  id={`message-${i + 1}`}
                  className={CHAMP}
                  value={ligne.message_id}
                  aria-invalid={absent(ligne.message_id) || undefined}
                  aria-describedby={absent(ligne.message_id) ? `message-${i + 1}-absent` : undefined}
                  onChange={(ev) => { majLigne(i, { message_id: ev.target.value }); }}
                >
                  {messages.data !== undefined && !connu(ligne.message_id) ? <option value={ligne.message_id} disabled>Message à choisir</option> : null}
                  {liste.map((m) => (
                    <option key={m.id} value={m.id} disabled={m.statut !== 'valide' || aCorriger(m) || (m.id !== ligne.message_id && dejaPris(m, i) !== -1)}>
                      {m.id !== ligne.message_id && dejaPris(m, i) !== -1 ? `${m.nom} (même texte que le message ${dejaPris(m, i) + 1})` : aCorriger(m) ? `${m.nom} (champ à corriger)` : m.statut === 'valide' ? `${m.nom} · v${m.version_validee ?? m.version_courante}` : `${m.nom} (pas encore validé)`}
                    </option>
                  ))}
                </select>
              </div>
              {i === 0 ? (
                <p className="pb-2 text-sm font-medium text-slate-700">Jour 0</p>
              ) : (
                <div>
                  <label htmlFor={`delai-${i + 1}`} className="mb-1 block text-xs font-medium text-slate-600">Délai en jours ouvrés</label>
                  <input
                    id={`delai-${i + 1}`}
                    type="number"
                    min={1}
                    max={60}
                    aria-invalid={(delaiRefuse && ligne.delai_jours < 1) || undefined}
                    aria-describedby={delaiRefuse && ligne.delai_jours < 1 ? `delai-${i + 1}-refus` : undefined}
                    className={`${CHAMP} sm:w-28`}
                    value={ligne.delai_jours}
                    onChange={(ev) => { majLigne(i, { delai_jours: Math.min(60, Math.max(0, Math.trunc(Number(ev.target.value)) || 0)) }); }}
                  />
                </div>
              )}
              {i > 0 ? (
                <Button variant="ghost" aria-label={`Retirer la relance ${i}`} onClick={() => { modifier({ sequence: saisie.sequence.filter((_l, k) => k !== i) }); }}>
                  <X className="h-4 w-4" aria-hidden /> Retirer
                </Button>
              ) : null}
            </div>
            {absent(ligne.message_id) ? (
              <p id={`message-${i + 1}-absent`} role="status" className="mt-2 rounded-lg bg-amber-50 p-2 text-sm text-amber-900 ring-1 ring-amber-200">
                Le message choisi pour ce brouillon n’est plus proposé (archivé ou trop ancien). Rien n’a été remplacé : choisissez un message.
              </p>
            ) : null}
            {i > 0 && delaiRefuse && ligne.delai_jours < 1 ? <p id={`delai-${i + 1}-refus`} role="alert" className="mt-2 rounded-lg bg-rose-50 p-2 text-sm text-rose-800 ring-1 ring-rose-200">{RELANCE_TROP_TOT}</p> : null}
            {i > 0 && identique(i) !== -1 ? <p role="status" className="mt-2 rounded-lg bg-amber-50 p-2 text-sm text-amber-900 ring-1 ring-amber-200">{RELANCE_IDENTIQUE}</p> : null}
            {i > 0 ? <p className="mt-2 text-xs text-slate-600">Part dans le même fil que le premier message (objet précédé de « Re : »).</p> : null}
          </li>
        ))}
      </ol>
      {saisie.sequence.length < 3 ? (
        <>
          <Button
            className="mt-3"
            variant="secondary"
            iconLeft={<Plus className="h-4 w-4" aria-hidden />}
            disabled={relanceNeuve === undefined}
            aria-describedby={relanceNeuve === undefined ? 'aide-relance' : undefined}
            onClick={() => { if (relanceNeuve !== undefined) modifier({ sequence: [...saisie.sequence, { message_id: relanceNeuve.id, delai_jours: 4 }] }); }}
          >
            Ajouter une relance
          </Button>
          {relanceNeuve === undefined ? <p id="aide-relance" className="mt-1 text-xs text-slate-600">{messageRelance === undefined ? 'Aucun message validé pour l’instant : validez un message type pour pouvoir l’utiliser en relance.' : 'Aucun autre message validé : une relance a toujours un texte différent. Validez un second message type pour l’ajouter.'}</p> : null}
        </>
      ) : null}

      <div className="mt-5 space-y-3">
        {capacites.ab ? (
          <Interrupteur
            id="ab"
            libelle="Tester deux objets (A/B)"
            aide="Sur 20 % de la cible ; la meilleure version part ensuite."
            coche={saisie.ab}
            onChange={basculerAB}
          />
        ) : (
          <div className="flex items-start gap-3 rounded-xl bg-slate-50 p-3 ring-1 ring-slate-200">
            <input id="ab" type="checkbox" className="mt-1 h-4 w-4" checked={false} disabled aria-describedby="ab-aide" readOnly />
            <div className="min-w-0">
              <label htmlFor="ab" className="block text-sm font-semibold text-slate-600">Tester deux objets (A/B)</label>
              <span id="ab-aide" className="mt-0.5 block text-xs text-slate-600">Bientôt : le test A/B n’est pas encore pris en charge par l’envoi.</span>
              {saisie.ab || saisie.objetB !== '' ? <span role="status" className="mt-0.5 block text-xs text-slate-600">Réglages retirés : non pris en charge (version B de l’objet).</span> : null}
            </div>
          </div>
        )}
        {capacites.ab && saisie.ab ? (
          <div className="grid gap-3 sm:grid-cols-2">
            <div className="rounded-xl bg-sky-50 p-3 ring-1 ring-sky-200">
              <p className="text-xs font-semibold text-slate-700">Objet · version A</p>
              <p className="mt-1 text-sm text-slate-900">{objetA}</p>
            </div>
            <div className="rounded-xl bg-violet-50 p-3 ring-1 ring-violet-200">
              <label htmlFor="objet-b" className="text-xs font-semibold text-slate-700">Objet · version B</label>
              <input id="objet-b" type="text" className={`${CHAMP} mt-1`} value={saisie.objetB} onChange={(ev) => { modifier({ objetB: ev.target.value }); }} />
            </div>
          </div>
        ) : null}
      </div>

      {/* Refus du serveur (segment en cours de calcul…) : sa phrase, jamais un tableau absent sans explication. */}
      {champs.isError ? (
        <p role="status" className="mt-4 rounded-lg bg-amber-50 p-3 text-sm text-amber-900 ring-1 ring-amber-200">
          {messageErreur(champs.error, 'Les champs utilisés n’ont pas pu être lus. Réessayez dans un instant.')}
        </p>
      ) : null}
      <div className="mt-4">
        <ListeACorriger motifs={corrections} titre="Ces messages ne peuvent pas partir :" />
      </div>
      {champs.data && champs.data.champs.length > 0 ? (
        <div className="mt-5">
          <h3 className="mb-2 text-sm font-semibold text-slate-900">Champs utilisés dans vos messages</h3>
          <ul className="space-y-3">
            {champs.data.champs.map((c) => (
              <li key={c.nom} className="rounded-xl bg-slate-50 p-3 ring-1 ring-slate-200">
                <p className="text-sm text-slate-900"><code className="font-mono text-xs">{c.nom}</code></p>
                <p className="mt-1 text-xs text-slate-600">
                  {c.manquants_connus === false
                    ? 'Le nombre de personnes sans cette valeur sera connu une fois la cible enregistrée.'
                    : c.manquants === 0
                      ? 'Renseigné pour toutes les personnes.'
                      : `Vide pour ${c.partiel === true ? 'au moins ' : ''}${c.manquants.toLocaleString('fr-FR')} ${c.manquants > 1 ? 'personnes' : 'personne'}${c.partiel === true ? ' sur les 5 000 premières' : ''}.`}
                </p>
                {c.repli !== null ? <p className="mt-1 break-words text-xs text-slate-600">Valeur de repli, écrite dans le message : « {c.repli} ».</p> : null}
              </li>
            ))}
          </ul>
        </div>
      ) : null}

      {erreur ? (
        <p role="alert" className="mt-4 rounded-lg bg-rose-50 p-3 text-sm text-rose-800 ring-1 ring-rose-200">{erreur}</p>
      ) : null}
      {retourTest ? <p role="status" className="mt-4 text-sm text-slate-700">{retourTest}</p> : null}

      <div className="mt-6 flex flex-wrap gap-2">
        <Button variant="primary" onClick={continuer}>Continuer : quand</Button>
        <Button variant="secondary" iconLeft={<Send className="h-4 w-4" aria-hidden />} onClick={() => { setTestOuvert(true); }}>M’envoyer un test</Button>
        <Button variant="ghost" onClick={retour}>Retour</Button>
      </div>

      <Modal
        open={testOuvert}
        onClose={retenue.fermer}
        title="M’envoyer un test"
        description="Le test part vers vos adresses de test seulement : aucune personne de la cible n’est contactée."
        footer={
          <>
            <Button variant="ghost" onClick={retenue.fermer}>Annuler</Button>
            <Button variant="primary" loading={envoiTest} onClick={() => { void envoyerTest(); }}>Envoyer le test</Button>
          </>
        }
      >
        {retenue.avis}
      </Modal>
    </Bloc>
  );
}

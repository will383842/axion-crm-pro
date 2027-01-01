/** Étape 5 — Valider et programmer : code reçu par e-mail, puis 5 minutes pour annuler. */
import { useEffect, useState } from 'react';
import { dureeLisible, useResteAnnulation } from './annulation';
import { Link } from '@tanstack/react-router';
import { isAxiosError } from 'axios';
import { CheckCircle2, Undo2 } from 'lucide-react';
import { Button } from '@/components/ui';
import { Bloc, BoutonRaisonne, CHAMP } from './composants';
import { annulerValidation, validerCampagne } from './api';
import { dateLongue, pluriel } from './outils';
import type { Saisie } from './saisie';

type Phase =
  | { nom: 'code' }
  | { nom: 'valide'; campagneId: string; reste: number | null }
  | { nom: 'annule' };

const DUREE_ANNULATION = 300;

function messageDErreur(e: unknown, parDefaut: string): string {
  if (isAxiosError(e)) {
    const corps = e.response?.data as { message?: string } | undefined;
    if (corps?.message) return corps.message;
  }
  return parDefaut;
}

export function EtapeValidation({
  brouillonId,
  saisie,
  restant,
  campagneDejaValidee,
  annulableJusqua,
  maintenant,
  recuLe,
  aValider,
  retour,
  onChangement,
  demander,
}: {
  brouillonId: string;
  saisie: Saisie;
  restant: number;
  /** Brouillon rouvert alors qu'il a déjà été validé. */
  campagneDejaValidee: string | null;
  /** Échéance d'annulation d'un brouillon rouvert, et l'heure du serveur à laquelle la comparer. */
  annulableJusqua: string | null | undefined;
  maintenant: string | undefined;
  recuLe: number;
  /** Un code a été demandé, la campagne est figée : on propose de la rendre au brouillon pour la modifier. */
  aValider: boolean;
  retour: () => void;
  onChangement: () => void;
  /** Demande le code pour la version affichée du brouillon. */
  demander: () => Promise<{ envoye_a: string }>;
}) {
  const [phase, setPhase] = useState<Phase>(campagneDejaValidee ? { nom: 'valide', campagneId: campagneDejaValidee, reste: null } : { nom: 'code' });
  const [codeEnvoye, setCodeEnvoye] = useState<string | null>(null);
  const [code, setCode] = useState('');
  const [erreur, setErreur] = useState<string | null>(null);
  const [enCours, setEnCours] = useState(false);

  const compte = phase.nom === 'valide' ? phase.reste : null;
  const relu = useResteAnnulation(annulableJusqua, maintenant, recuLe);
  // Validée à l'instant : décompte local. Rouverte : échéance du serveur ; inconnue = rien n'est proposé.
  const reste = compte ?? relu;
  useEffect(() => {
    if (compte === null || compte <= 0) return;
    const minuterie = window.setTimeout(() => {
      setPhase((p) => (p.nom === 'valide' && p.reste !== null ? { ...p, reste: Math.max(0, p.reste - 1) } : p));
    }, 1000);
    return () => { window.clearTimeout(minuterie); };
  }, [compte]);

  const envoyerCode = async () => {
    setErreur(null);
    setEnCours(true);
    try {
      const r = await demander();
      setCodeEnvoye(r.envoye_a);
    } catch (e) {
      setErreur(messageDErreur(e, 'Le code n’a pas pu être envoyé. Réessayez dans un instant.'));
    } finally {
      setEnCours(false);
    }
  };

  const valider = async () => {
    setErreur(null);
    setEnCours(true);
    try {
      const r = await validerCampagne(brouillonId, code.trim());
      setPhase({ nom: 'valide', campagneId: r.campagne.id, reste: DUREE_ANNULATION });
      setCode('');
      onChangement();
    } catch (e) {
      setErreur(messageDErreur(e, 'Le code n’a pas pu être vérifié. Réessayez dans un instant.'));
      if (isAxiosError(e) && (e.response?.data as { error?: string } | undefined)?.error === 'depart_passe') {
        setCodeEnvoye(null); // rendue au brouillon : ce code ne sert plus, il en faudra un nouveau
        setCode('');
      }
      onChangement(); // date passée : le serveur a rendu la campagne au brouillon, sa version a changé
    } finally {
      setEnCours(false);
    }
  };

  const annuler = async (id: string) => {
    setErreur(null);
    setEnCours(true);
    try {
      await annulerValidation(id);
      setPhase({ nom: 'annule' });
      setCodeEnvoye(null);
      setCode('');
      onChangement();
    } catch (e) {
      setErreur(messageDErreur(e, 'La validation n’a pas pu être annulée.'));
    } finally {
      setEnCours(false);
    }
  };

  const depart = saisie.depart === 'immediat' ? 'Au clic sur « Lancer »' : saisie.jour !== '' ? `${dateLongue(saisie.jour)} · ${saisie.heure}` : '—';

  return (
    <Bloc titre="Valider et programmer" mot="Étape 5 sur 5" etiquette="Étape 5">
      <dl className="grid grid-cols-2 gap-3 text-center xl:grid-cols-4">
        {[
          [restant.toLocaleString('fr-FR'), 'personnes'],
          [depart, 'départ'],
          [String(saisie.sequence.length), saisie.sequence.length > 1 ? 'messages' : 'message'],
          [saisie.ab ? 'A/B' : 'Un objet', saisie.ab ? '20 % de la cible' : 'sans test'],
        ].map(([valeur, nom]) => (
          <div key={nom} className="rounded-xl bg-slate-50 p-3 ring-1 ring-slate-200">
            <dd className="break-words text-sm font-semibold text-slate-900">{valeur}</dd>
            <dt className="text-xs text-slate-600">{nom}</dt>
          </div>
        ))}
      </dl>

      {phase.nom === 'valide' ? (
        <div role="status" className="mt-5 rounded-xl bg-emerald-50 p-4 ring-1 ring-emerald-200">
          <p className="flex items-center gap-2 text-sm font-semibold text-slate-900">
            <CheckCircle2 className="h-5 w-5 text-emerald-600" aria-hidden /> Campagne programmée, à lancer
          </p>
          <p className="mt-1 text-sm text-slate-700">
            Rien ne part tant que vous ne l’avez pas lancée : ouvrez la campagne et cliquez « Lancer » (un code de double authentification est demandé).{' '}
            {reste === null
              ? 'Pour l’abandonner, arrêtez-la depuis son suivi.'
              : reste > 0
                ? 'Pendant 5 minutes, vous pouvez encore annuler la validation ; « Lancer » s’ouvre ensuite.'
                : 'La fenêtre d’annulation est passée. Pour l’abandonner, arrêtez-la depuis son suivi.'}
          </p>
          <div className="mt-3 flex flex-wrap gap-2">
            {reste !== null && reste > 0 ? (
              <Button variant="secondary" loading={enCours} iconLeft={<Undo2 className="h-4 w-4" aria-hidden />} onClick={() => { void annuler(phase.campagneId); }}>
                {`Annuler la validation (${dureeLisible(reste)})`}
              </Button>
            ) : null}
            <Link
              to="/envoi/campagnes/$campagneId"
              params={{ campagneId: phase.campagneId }}
              className="inline-flex h-11 items-center rounded-lg px-4 text-sm font-medium text-produit ring-1 ring-produit hover:bg-produit-pale md:h-9"
            >
              Ouvrir la campagne pour la lancer
            </Link>
          </div>
        </div>
      ) : (
        <>
          {phase.nom === 'annule' ? (
            <p role="status" className="mt-5 rounded-xl bg-amber-50 p-3 text-sm text-slate-900 ring-1 ring-amber-200">
              Validation annulée : la campagne est remise en brouillon. Rien n’est parti.
            </p>
          ) : null}
          <fieldset className="mt-5">
            <legend className="mb-2 text-sm font-semibold text-slate-900">Code reçu par e-mail</legend>
            {codeEnvoye === null ? (
              <Button variant="secondary" loading={enCours} onClick={() => { void envoyerCode(); }}>Envoyer le code par e-mail</Button>
            ) : (
              <>
                <p role="status" className="mb-2 text-sm text-slate-600">
                  Code envoyé à {codeEnvoye}.{import.meta.env.VITE_DEMO === '1' ? ' En démonstration, il est affiché dans le bandeau en haut de la page.' : ''}
                </p>
                <label htmlFor="code-validation" className="sr-only">Code reçu par e-mail</label>
                <input
                  id="code-validation"
                  type="text"
                  inputMode="numeric"
                  autoComplete="one-time-code"
                  maxLength={6}
                  className={`${CHAMP} max-w-48 text-center font-mono text-lg tracking-[0.4em]`}
                  value={code}
                  onChange={(ev) => { setCode(ev.target.value.replace(/\D/g, '')); }}
                />
              </>
            )}
          </fieldset>
          {erreur ? <p role="alert" className="mt-3 rounded-lg bg-rose-50 p-3 text-sm text-rose-800 ring-1 ring-rose-200">{erreur}</p> : null}
          <p className="mt-3 text-sm text-slate-600">{pluriel(5, 'minute', 'minutes')} pour annuler ensuite.</p>
          <div className="mt-4 flex flex-wrap gap-2">
            <BoutonRaisonne
              variant="primary"
              loading={enCours}
              raison={codeEnvoye === null ? 'Demandez d’abord le code : il arrive par e-mail.' : code.length !== 6 ? 'Saisissez les 6 chiffres du code reçu.' : null}
              onClick={() => { void valider(); }}
            >
              Valider et programmer
            </BoutonRaisonne>
            <Button variant="ghost" onClick={retour}>Retour</Button>
            {aValider ? <Button variant="secondary" disabled={enCours} onClick={() => { void annuler(brouillonId); }}>Modifier la campagne (annule le code)</Button> : null}
          </div>
        </>
      )}
      {phase.nom === 'valide' && erreur ? <p role="alert" className="mt-3 rounded-lg bg-rose-50 p-3 text-sm text-rose-800 ring-1 ring-rose-200">{erreur}</p> : null}
    </Bloc>
  );
}

import { derniereConnue, nuitManquee, type SuiviMiseAJour } from './listeAudiences';

/** Un calcul plus long que cela n'est peut-être plus vivant : on ne promet plus qu'il avance. */
const HEURES_CALCUL_NORMAL = 3;

/** Juste après la création, un premier calcul peut tourner sans que le serveur le sache (petit segment, longue clôture). */
const MINUTES_PREMIER_CALCUL = 15;

const dateLisible = (iso: string) => new Date(iso).toLocaleString('fr-FR', { dateStyle: 'long', timeStyle: 'short' });

/** Une mise à jour en cours, coupée, ou manquée cette nuit ; rien à l'écran sinon. */
export function AlerteMiseAJour({ segment }: { segment: SuiviMiseAJour }) {
  const message = messageMiseAJour(segment);
  if (message === null) return null;
  return (
    <p role="status" className="rounded-lg bg-amber-50 p-3 text-sm text-amber-900 ring-1 ring-amber-200">
      <strong className="font-semibold">{message.titre}</strong> {message.detail}
    </p>
  );
}

function messageMiseAJour(s: SuiviMiseAJour): { titre: string; detail: string } | null {
  const debut = s.calcul_en_cours_depuis;
  if (debut) {
    const long = Date.now() - new Date(debut).getTime() > HEURES_CALCUL_NORMAL * 3_600_000;
    return {
      titre: long ? 'Mise à jour pas encore terminée.' : 'Mise à jour en cours.',
      detail: `Commencée le ${dateLisible(debut)}. Le nombre de membres n’est pas définitif.`,
    };
  }
  const derniere = derniereConnue(s);
  // Date vidée au départ d'un calcul qui n'a pas fini : le journal garde celle d'avant.
  if (s.refreshed_at === null && derniere !== null) {
    return { titre: 'La dernière mise à jour n’est pas allée au bout.', detail: `Le nombre de membres n’est pas définitif. Dernière mise à jour complète : ${dateLisible(derniere)}.` };
  }
  // Ni date, ni trace, ni calcul en cours : dit tout de suite, sans attendre une nuit manquée. Même sens que `SuiviCalcul::COUPE`.
  if (derniere === null) {
    if (Date.now() - new Date(s.created_at).getTime() < MINUTES_PREMIER_CALCUL * 60_000) {
      return { titre: 'Le segment n’est pas encore complet.', detail: 'Son calcul est peut-être encore en cours. S’il n’avance pas d’ici quelques minutes, relancez la mise à jour.' };
    }
    return {
      titre: nuitManquee(s) ? 'La date de la dernière mise à jour n’est pas connue.' : 'Le segment n’est pas complet.',
      detail: 'Son calcul n’a pas encore eu lieu, ou n’est pas allé au bout. Relancez la mise à jour.',
    };
  }
  if (!nuitManquee(s)) return null;
  return { titre: 'La mise à jour de cette nuit n’a pas eu lieu.', detail: `Dernière mise à jour : ${dateLisible(derniere)}.` };
}

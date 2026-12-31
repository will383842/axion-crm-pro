/** Les messages à l'adresse générale, avant l'envoi : combien, à quel rythme, et le pied d'information tel qu'il partira. */
import type { Estimation } from './api';

/** La préparation planifie au plus ce nombre de jours ouvrés (`EtalementEcheances`, côté serveur). */
const JOURS_PLANIFIES = 20;

export function AdresseGenerale({ apercu }: { apercu: NonNullable<Estimation['adresse_generale']> }) {
  const { retenues, par_jour: parJour, pieds, pied_manquant: manquant } = apercu;
  return (
    <section aria-label="Messages à l’adresse générale" className="mt-3 space-y-2 rounded-xl p-3 text-sm text-slate-900 ring-1 ring-slate-200">
      <p>
        <strong>{retenues.toLocaleString('fr-FR')} {retenues > 1 ? 'entreprises recevraient un seul message à leur adresse générale.' : 'entreprise recevrait un seul message à son adresse générale.'}</strong>
      </p>
      <p>
        {parJour === 0
          ? 'Le plafond est à 0 par jour : aucun de ces messages ne partira.'
          : `${parJour} par jour : les suivants partiront les jours d’après.`}
        {parJour > 0 && retenues > parJour * JOURS_PLANIFIES ? ` Seuls les ${JOURS_PLANIFIES} prochains jours ouvrés sont planifiés : les entreprises au-delà sont mises de côté.` : ''}
      </p>
      {manquant ? (
        <p role="alert" className="font-medium text-amber-900">
          Le pied d’information n’est pas prêt : ces messages attendront que l’identité de l’expéditeur et la notice soient complètes et validées.
        </p>
      ) : null}
      {pieds.length === 0 ? null : (
        <>
          <p>Pied d’information, tel qu’il partira. Le lien « Se désinscrire » s’ajoute à la fin.</p>
          {pieds.map((pied) => (
            <p key={pied} className="whitespace-pre-line break-words rounded-lg bg-slate-50 p-3">{pied}</p>
          ))}
        </>
      )}
    </section>
  );
}

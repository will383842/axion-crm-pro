/**
 * Fiche entreprise : résumé de ce qu'Envoi a envoyé à cette entreprise et des
 * réponses reçues. N'existe que si Envoi est actif pour l'espace. Les
 * ouvertures ne sont pas mesurées : on ne les affiche pas.
 */
import { Link } from '@tanstack/react-router';
import { Card, CardEyebrow, CardHeader, CardTitle, SiDroit } from '@/components/ui';

export interface EnvoiFiche {
  campagne: string;
  message: string;
  statut: string;
  le: string;
  reponse: string | null;
  /** Absent ou null : personne inconnue, ou nom masqué selon vos droits. */
  personne?: string | null;
}

/** `envois` null : le serveur n'a pas pu lire. Ce n'est pas « aucun envoi ». */
export function EnvoisRecusCard({ companyId, envois }: { companyId: number; envois: EnvoiFiche[] | null }) {
  return (
    <Card padding="md">
      <CardHeader>
        <div>
          <CardEyebrow>Produit Envoi</CardEyebrow>
          <CardTitle>Envois reçus</CardTitle>
        </div>
      </CardHeader>
      {envois === null ? (
        <p role="alert" className="text-sm font-medium text-amber-900">
          Les envois n’ont pas pu être lus. Rechargez la page avant d’écrire à cette entreprise.
        </p>
      ) : envois.length === 0 ? (
        <p className="text-sm text-slate-500">Aucun envoi pour cette entreprise.</p>
      ) : (
        <ul className="divide-y divide-slate-100 text-sm">
          {envois.map((e, rang) => (
            <li key={`${e.campagne}-${e.le}-${rang}`} className="py-2">
              <p className="font-medium text-slate-900">
                {e.campagne} · {e.message}
              </p>
              <p className="text-sm text-slate-500">
                {[e.statut, new Date(e.le).toLocaleDateString('fr-FR', { day: 'numeric', month: 'short', year: 'numeric' }), e.personne].filter(Boolean).join(' · ')}
              </p>
              {e.reponse ? <p className="mt-1 text-sm text-slate-700">Réponse : {e.reponse}</p> : null}
            </li>
          ))}
        </ul>
      )}
      <div className="mt-3 flex flex-wrap gap-2">
        <SiDroit droit="gererEspace">
          <Link
            to={'/envoi/campagnes/nouvelle'}
            search={{ entreprise: String(companyId) } as never}
            className="inline-flex h-9 items-center justify-center rounded-lg bg-white px-4 text-sm font-medium text-slate-900 shadow-sm ring-1 ring-slate-200 hover:bg-slate-50 max-sm:h-11"
          >
            Ajouter à une campagne
          </Link>
        </SiDroit>
        <Link
          to={'/envoi/sante/chercher'}
          className="inline-flex h-9 items-center justify-center rounded-lg px-4 text-sm font-medium text-slate-700 hover:bg-slate-100 max-sm:h-11"
        >
          Chercher un envoi
        </Link>
      </div>
    </Card>
  );
}

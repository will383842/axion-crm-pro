import { useRef, useState } from 'react';
import { UserPlus } from 'lucide-react';
import { Button, QueryErrorState, Skeleton } from '@/components/ui';
import { GESTE_PERDU, reponsePerdue } from '@/lib/api';
import { useMesPermissions } from '@/lib/permissions';
import { GESTE_HORS_LIGNE, SANS_DROIT, STOP_SANS_DROIT, formaterDate, initiales } from './libelles';
import { Initiales, PastilleClassement } from './PastilleClassement';
import { ModaleNouvelleFiche } from './ModaleNouvelleFiche';
import { HorsLigne, useDetailReponse, useRattacher, type ReponseApresGeste, type ReponseResume, type SuggestionRattachement } from './requetes';

interface Props {
  reponse: ReponseResume;
  onTerminee: (message: string, r: ReponseApresGeste) => void;
  /** Réponse du serveur perdue : la page dira, liste relue, si cette réponse n'est plus à rattacher. */
  onPerdue: () => void;
  /** Fenêtre « nouvelle fiche » ouverte ou fermée : si la réponse quitte la page, elle disparaît avec sa carte, et la page le dit. */
  onFenetre: (ouverte: boolean) => void;
}

/** Une réponse venue d'une adresse inconnue : fiches proposées, rattachement, nouvelle personne. */
export function CarteARattacher({ reponse, onTerminee, onPerdue, onFenetre }: Props) {
  const id = String(reponse.id);
  const detail = useDetailReponse(id);
  const rattacher = useRattacher(reponse.de);
  const [ouverte, poserOuverte] = useState(false);
  const setOuverte = (o: boolean) => { poserOuverte(o); onFenetre(o); };
  /** Un seul rattachement à la fois, même pour deux clics avant l'affichage suivant ; une fois fait, plus aucun, le temps que la carte parte. */
  const enCours = useRef(false);
  const [faite, setFaite] = useState(false);
  const occupee = rattacher.isPending || faite;
  const sansDroit = useMesPermissions().refuse('gererEspace');
  function rattacherA(p: SuggestionRattachement) {
    if (enCours.current) return;
    enCours.current = true;
    rattacher.mutate(
      { id, type: p.type, reference: p.reference },
      {
        onSuccess: (r) => { setFaite(true); onTerminee(`Rattachée à ${p.libelle} : la réponse est maintenant dans « À traiter ».`, r); },
        onError: (e) => { enCours.current = false; if (reponsePerdue(e)) onPerdue(); },
      },
    );
  }
  const propositions = detail.data?.suggestions_rattachement ?? [];

  return (
    <article aria-label={`Réponse de ${reponse.de}`} className="space-y-4 rounded-xl border border-slate-200 bg-white p-4 md:p-5">
      <header className="flex flex-wrap items-start gap-3">
        <Initiales texte={initiales(reponse)} />
        <div className="min-w-0 flex-1">
          <h2 className="break-words text-lg font-bold text-slate-900">{reponse.de}</h2>
          <p className="text-xs text-slate-500">Adresse inconnue · {formaterDate(reponse.recue_le)}</p>
        </div>
        <PastilleClassement classement="a_rattacher" />
      </header>
      <blockquote className="rounded-lg bg-slate-50 p-3 text-sm text-slate-800">{reponse.extrait}</blockquote>

      <section aria-label="Choisir une fiche">
        <h3 className="mb-2 text-sm font-semibold text-slate-900">
          {!detail.isSuccess ? 'Fiches proposées' : propositions.length === 0 ? 'Aucune fiche proposée' : `${propositions.length} ${propositions.length > 1 ? 'fiches proposées' : 'fiche proposée'}`}
        </h3>
        {detail.isPending ? (
          <Skeleton className="h-16 w-full" />
        ) : detail.data === undefined ? (
          <QueryErrorState error={detail.error} contexte="les fiches proposées" onRetry={() => void detail.refetch()} />
        ) : (
          <ul aria-label="Fiches proposées" className="space-y-2">
            {propositions.map((p) => (
              <li key={`${p.type}-${p.reference}`} aria-label={`${p.libelle}, ${p.raison}`} className="flex flex-wrap items-center gap-3 rounded-lg border border-slate-200 p-3">
                <div className="min-w-0 flex-1">
                  <p className="text-sm font-semibold text-slate-900">{p.libelle}</p>
                  <p className="text-xs text-slate-500">{p.raison}</p>
                </div>
                <Button
                  variant="secondary"
                  className="max-md:h-11"
                  loading={rattacher.isPending && rattacher.variables?.reference === p.reference}
                  disabled={occupee || sansDroit}
                  onClick={() => { rattacherA(p); }}
                >
                  Rattacher
                </Button>
              </li>
            ))}
          </ul>
        )}
        {rattacher.isError ? <p role="alert" className="mt-2 text-sm text-rose-700">{rattacher.error instanceof HorsLigne ? GESTE_HORS_LIGNE : reponsePerdue(rattacher.error) ? `${GESTE_PERDU} Si cette réponse est encore ici, recommencez.` : 'Le rattachement n’a pas pu être enregistré. Réessayez dans un instant.'}</p> : null}
      </section>

      <div className="border-t border-slate-100 pt-4">
        <Button variant="secondary" disabled={sansDroit} className="max-md:h-11" iconLeft={<UserPlus className="h-4 w-4" aria-hidden />} onClick={() => setOuverte(true)}>
          Créer une nouvelle fiche dans le CRM
        </Button>
        {sansDroit ? <p className="mt-2 text-sm text-slate-700">{SANS_DROIT} {STOP_SANS_DROIT}</p> : null}
      </div>
      {ouverte ? (
        <ModaleNouvelleFiche
          reponse={reponse}
          ouverte={ouverte}
          bloquee={occupee}
          onFermer={() => setOuverte(false)}
          onPerdue={onPerdue}
          onCreee={(r) => {
            setOuverte(false);
            setFaite(true);
            onTerminee('Nouvelle fiche créée dans le CRM : la réponse est maintenant dans « À traiter ».', r);
          }}
        />
      ) : null}
    </article>
  );
}

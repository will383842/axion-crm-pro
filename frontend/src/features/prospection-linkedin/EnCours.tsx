/** Les prospects après l'invitation : la suite se note ici, à la main. Rien ne part tout seul. */
import { useQuery } from '@tanstack/react-query';
import { Chargement, Erreur, Vide } from '@/features/origines/Etats';
import { CarteProspect } from './CarteProspect';
import { ETATS_EN_COURS, lireEnCours, type Geste } from './api';

export const CLE_EN_COURS = ['prospection-linkedin', 'en-cours'] as const;

const enFrancais = (jour: string): string => new Date(`${jour.slice(0, 10)}T12:00:00`).toLocaleDateString('fr-FR');

export function EnCours({ occupe, onGeste }: { occupe: boolean; onGeste: (id: string, geste: Geste, cle: string) => void }) {
  const suite = useQuery({ queryKey: CLE_EN_COURS, queryFn: lireEnCours, retry: false });
  if (suite.isPending) return <Chargement texte="Chargement…" />;
  if (suite.isError) return <Erreur onRetry={() => void suite.refetch()} />;
  if (suite.data.raison === 'controle_illisible') {
    return (
      <div role="alert" className="rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900 dark:border-amber-900 dark:bg-amber-950 dark:text-amber-100">
        Le contrôle des oppositions n’a pas pu être lu : personne n’est affiché. Réessayez plus tard.
      </div>
    );
  }
  if (suite.data.prospects.length === 0) {
    return <Vide titre="Personne en cours" description="Vos invitations faites apparaîtront ici." />;
  }
  return (
    <>
      {suite.data.tronque ? <p className="text-sm text-slate-600 dark:text-slate-300">Seuls les 200 plus récents sont affichés.</p> : null}
      {suite.data.prospects.map((p) => (
        <CarteProspect
          key={`${p.id}:${p.etat}`}
          prospect={p}
          occupe={occupe}
          onGeste={(g, cle) => onGeste(p.id, g, cle)}
          suivi={{
            gestes: p.gestes,
            etat: (
              <>
                <p>{ETATS_EN_COURS[p.etat]}{p.relance_le ? ` · à relancer à partir du ${enFrancais(p.relance_le)}` : ''}</p>
                {p.ne_pas_demarcher ? <p className="text-amber-700 dark:text-amber-300">Cette entreprise est à ne pas démarcher : ne lui écrivez pas.</p> : null}
              </>
            ),
          }}
        />
      ))}
    </>
  );
}

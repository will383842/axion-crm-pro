import { cn } from '@/components/ui';

/** Réponse de `GET /audit-logs/verify-chain`. Seul `rompue` constate une modification. */
export interface Controle {
  etat: 'intacte' | 'partielle' | 'impossible' | 'vide' | 'rompue';
  raison: string | null;
  premier_maillon: { id: number; date: string; nature: 'lien' | 'contenu' } | null;
  verifie_le: string;
}

const TITRES: Record<Controle['etat'], string> = {
  intacte: 'Rien n’a été modifié : tout le journal a été relu.',
  partielle: 'Contrôle partiel : une partie du journal n’est pas prouvée.',
  impossible: 'Contrôle impossible : cela ne veut pas dire que le journal a été modifié.',
  vide: 'Rien à contrôler : le journal est vide.',
  rompue: 'Rupture constatée dans le journal.',
};

const TONS: Record<Controle['etat'], string> = {
  intacte: 'border-emerald-200 bg-emerald-50 text-emerald-900',
  partielle: 'border-amber-200 bg-amber-50 text-amber-900',
  impossible: 'border-amber-200 bg-amber-50 text-amber-900',
  vide: 'border-amber-200 bg-amber-50 text-amber-900',
  rompue: 'border-rose-200 bg-rose-50 text-rose-900',
};

const dateHeure = (iso: string): string =>
  new Date(iso).toLocaleString('fr-FR', { dateStyle: 'long', timeStyle: 'short', timeZone: 'Europe/Paris' });

/**
 * Le résultat du contrôle, affiché tant qu'un autre contrôle ne le remplace pas (plus de message fugace). La zone
 * d'annonce est toujours là, vide au départ : un lecteur d'écran n'annonce que ce qui change dedans.
 */
export function ResultatControle(props: { controle: Controle | undefined; echec: boolean; enCours: boolean }) {
  const rien = props.enCours || (!props.echec && props.controle === undefined);
  return <div role="status">{rien ? null : <Resultat controle={props.echec ? undefined : props.controle} />}</div>;
}

function Resultat({ controle }: { controle: Controle | undefined }) {
  const etat = controle?.etat ?? 'impossible';

  return (
    <div data-testid="resultat-controle" className={cn('mb-4 rounded-lg border p-4 text-sm', TONS[etat])}>
      <p className="font-semibold">{TITRES[etat]}</p>
      {controle === undefined ? (
        <p className="mt-1">La vérification n’a pas pu aboutir. Réessayez dans un instant.</p>
      ) : (
        <>
          {controle.raison ? <p className="mt-1">{controle.raison}</p> : null}
          {controle.premier_maillon ? (
            <p className="mt-1">
              Première ligne en cause : n° {controle.premier_maillon.id}, du {dateHeure(controle.premier_maillon.date)} (
              {controle.premier_maillon.nature === 'lien' ? 'elle ne suit pas la ligne précédente' : 'son contenu a changé'}).
            </p>
          ) : null}
          {etat === 'rompue' ? (
            <p className="mt-1">
              {controle.premier_maillon ? null : 'La première ligne en cause n’appartient pas à votre espace. '}
              N’effacez rien et prévenez le responsable technique.
            </p>
          ) : null}
          <p className="mt-1 text-xs">Contrôle du {dateHeure(controle.verifie_le)}.</p>
        </>
      )}
    </div>
  );
}

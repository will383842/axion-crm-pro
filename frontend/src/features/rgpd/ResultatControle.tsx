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
  partielle: 'Contrôle partiel : aucune modification constatée, mais tout n’a pas pu être vérifié.',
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

/** Le résultat du contrôle, affiché tant qu'un autre contrôle ne le remplace pas (plus de message fugace). */
export function ResultatControle({ controle, echec }: { controle: Controle | undefined; echec: boolean }) {
  if (!echec && controle === undefined) return null;
  const etat = echec || controle === undefined ? 'impossible' : controle.etat;

  return (
    <div role="status" data-testid="resultat-controle" className={cn('mb-4 rounded-lg border p-4 text-sm', TONS[etat])}>
      <p className="font-semibold">{TITRES[etat]}</p>
      {echec || controle === undefined ? (
        <p className="mt-1">La vérification n’a pas pu aboutir. Réessayez dans un instant.</p>
      ) : (
        <>
          {controle.raison ? <p className="mt-1">{controle.raison}</p> : null}
          {controle.premier_maillon ? (
            <p className="mt-1">
              Première ligne en cause : n° {controle.premier_maillon.id}, du {dateHeure(controle.premier_maillon.date)} (
              {controle.premier_maillon.nature === 'lien' ? 'elle ne suit pas la ligne précédente' : 'son contenu a changé'}).
              N’effacez rien et prévenez le responsable technique.
            </p>
          ) : null}
          <p className="mt-1 text-xs">Contrôle du {dateHeure(controle.verifie_le)}.</p>
        </>
      )}
    </div>
  );
}

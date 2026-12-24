import { Button } from '@/components/ui';
import { nomComplet, type Reponse } from './libelles';
import { useEnvois, useVerification } from './requetes';

interface Props {
  reponse: Reponse;
  /** Quand la liste, où la réponse n'est plus, a été lue. */
  listeLueLe: number;
  onRouvrir: () => void;
  onEffacer: () => void;
}

/**
 * Un texte écrit pour une réponse qui n'est plus dans la liste : sans ce rappel, il ne se retrouverait plus. Elle a pu passer en STOP ailleurs :
 * sa fiche est relue d'abord, et un STOP oublie le texte (voir `useVerification`) : ce rappel n'a alors plus lieu d'être.
 */
export function TexteGarde({ reponse, listeLueLe, onRouvrir, onEffacer }: Props) {
  const nom = nomComplet(reponse);
  const verification = useVerification(String(reponse.id), listeLueLe);
  // En cours d'envoi : rien à rappeler, son échec se dira.
  if (useEnvois(String(reponse.id)).at(-1)?.statut === 'pending' || verification.isPending) return null;
  return (
    <div className="mt-3 flex flex-wrap items-center gap-2 rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900">
      <p role="status" className="min-w-0 flex-1 basis-60 break-words">
        {verification.isError
          ? `Un texte écrit pour ${nom} est gardé, mais cette réponse n’est pas dans la liste affichée, et nous n’avons pas pu vérifier où elle en est.`
          : `Un texte écrit pour ${nom} est gardé, mais cette réponse n’est pas dans la liste affichée. Rouvrez-la pour relire ou envoyer votre texte.`}
      </p>
      {verification.isError
        ? <Button variant="secondary" className="max-md:h-11" aria-label={`Vérifier de nouveau la réponse de ${nom}`} aria-busy={verification.isFetching} onClick={() => void verification.refetch()}>Vérifier de nouveau</Button>
        : <Button variant="secondary" className="max-md:h-11" aria-label={`Rouvrir la réponse de ${nom}`} onClick={onRouvrir}>Rouvrir la réponse</Button>}
      <Button variant="secondary" className="max-md:h-11" aria-label={`Effacer le texte pour ${nom}`} onClick={onEffacer}>Effacer le texte</Button>
    </div>
  );
}

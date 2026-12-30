/** Colonne « Dernier message » des listes : quand, avec quel résultat, pour quelle campagne. */

export interface DernierMessage {
  date: string;
  campagne: string | null;
  resultat: 'parti' | 'repondu' | 'refuse' | 'oppose';
}

const RESULTATS: Record<DernierMessage['resultat'], string> = {
  parti: 'Parti',
  repondu: 'A répondu',
  refuse: 'Adresse rejetée',
  oppose: 'Opposition',
};

export const PANNE_DERNIER_MESSAGE = 'Les envois n’ont pas pu être lus : la colonne « Dernier message » n’est pas remplie.';

/** `illisible` : le serveur n'a pas pu lire. Ce n'est pas « aucun envoi ». */
export function CelluleDernierMessage({ message, illisible = false }: { message?: DernierMessage | null | undefined; illisible?: boolean | undefined }) {
  if (illisible) return <span className="text-slate-500">Non lu</span>;
  if (!message) return <span className="text-slate-500">Aucun envoi</span>;
  const quand = new Date(message.date).toLocaleDateString('fr-FR', { day: 'numeric', month: 'short', year: 'numeric' });
  return (
    <span className="block min-w-0">
      <span className="block truncate text-slate-900 dark:text-white">{`${quand} · ${RESULTATS[message.resultat]}`}</span>
      {message.campagne ? (
        <span className="block truncate text-slate-500 dark:text-slate-400" title={message.campagne}>
          {message.campagne}
        </span>
      ) : null}
    </span>
  );
}

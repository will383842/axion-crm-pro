import { useId } from 'react';
import { Button } from '@/components/ui';

export interface MessageEchec { cle: string; texte: string; masquer: () => void }

/** Les échecs à dire, chacun avec son bouton « Masquer », relié à son message. */
export function MessagesEchec({ messages, apresMasquer }: { messages: readonly MessageEchec[]; /** Le bouton disparaît : rendre le clavier à la page. */ apresMasquer: () => void }) {
  const base = useId();
  return messages.map(({ cle, texte, masquer }, rang) => (
    <div key={cle} className="mt-3 flex flex-wrap items-center justify-between gap-2 rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-800">
      <p id={`${base}-${rang}`} role="alert" className="min-w-0 flex-1 basis-60 break-words">{texte}</p>
      <Button variant="secondary" className="max-md:h-11" aria-label={messages.length > 1 ? `Masquer ce message (${rang + 1} sur ${messages.length})` : undefined} aria-describedby={`${base}-${rang}`} onClick={() => { masquer(); apresMasquer(); }}>Masquer ce message</Button>
    </div>
  ));
}

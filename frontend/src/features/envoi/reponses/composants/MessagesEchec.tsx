import { useId } from 'react';
import { useQueryClient } from '@tanstack/react-query';
import { Button } from '@/components/ui';
import { oublierEfface, useTextesEffaces } from './ecart';
import { phraseEfface } from './libelles';

export interface MessageEchec { cle: string; texte: string; masquer: () => void; /** Rien à refaire : une information, pas un échec. */ info?: boolean }

/** Les textes effacés à cause d'un STOP, à dire dans les deux écrans. */
export function useMessagesEffaces(): MessageEchec[] {
  const client = useQueryClient();
  return useTextesEffaces().map(({ reponse, arrete }) => ({ cle: `efface ${String(reponse.id)} ${String(arrete)}`, texte: phraseEfface(reponse, arrete), info: true, masquer: () => { oublierEfface(client, String(reponse.id)); } }));
}

/** Les échecs à dire, chacun avec son bouton « Masquer », relié à son message. */
export function MessagesEchec({ messages, apresMasquer }: { messages: readonly MessageEchec[]; /** Le bouton disparaît : rendre le clavier à la page. */ apresMasquer: () => void }) {
  const base = useId();
  return messages.map(({ cle, texte, masquer, info = false }, rang) => (
    <div key={cle} className={`mt-3 flex flex-wrap items-center justify-between gap-2 rounded-lg border p-3 text-sm ${info ? 'border-amber-200 bg-amber-50 text-amber-900' : 'border-red-200 bg-red-50 text-red-800'}`}>
      <p id={`${base}-${rang}`} role="alert" className="min-w-0 flex-1 basis-60 break-words">{texte}</p>
      <Button variant="secondary" className="max-md:h-11" aria-label={messages.length > 1 ? `Masquer ce message (${rang + 1} sur ${messages.length})` : undefined} aria-describedby={`${base}-${rang}`} onClick={() => { masquer(); apresMasquer(); }}>Masquer ce message</Button>
    </div>
  ));
}

import { cn } from '@/components/ui';
import { ETATS_ENVOI, formaterDate } from './libelles';
import { TexteEnvoye } from './TexteEnvoye';
import type { MessageFil } from './requetes';

/** Le nom de la ligne dit vrai : « Envoyé » seulement pour ce qui est parti. */
function titre(m: MessageFil): string {
  if (m.sens === 'recu') return 'Reçu';
  const nom = m.etat === undefined || ETATS_ENVOI[m.etat].parti ? 'Envoyé' : 'Message';
  return typeof m.etape === 'number' ? `${nom} (n° ${m.etape} de la séquence)` : nom;
}

/** Le fil d'une réponse : message envoyé et son état réel, réponse reçue, réponses envoyées depuis l'outil. */
export function FilMessages({ fil, personne }: { fil: MessageFil[]; /** L'adresse de la personne : le registre l'exige pour rendre un texte. */ personne?: string }) {
  return (
    <ol aria-label="Fil de la conversation" className="space-y-3">
      {fil.map((m) => (
        <li
          key={m.id}
          className={cn(
            'rounded-xl border p-3 text-sm',
            m.sens === 'recu' ? 'border-slate-200 bg-white' : 'border-produit/20 bg-produit-pale',
          )}
        >
          <p className={cn('flex flex-wrap items-center justify-between gap-x-3 text-xs', m.sens === 'recu' ? 'text-slate-500' : 'text-slate-700')}>
            <span className="min-w-0 break-words">
              <span className="font-semibold text-slate-700">{titre(m)}</span> · {m.de}
            </span>
            <span>{formaterDate(m.le)}</span>
          </p>
          {m.etat ? <p className="mt-1 text-xs font-medium text-slate-700">{ETATS_ENVOI[m.etat].libelle}</p> : null}
          {m.corps !== null ? <p className="mt-1 whitespace-pre-line break-words text-slate-900">{m.corps}</p>
            : m.contenu_id && personne ? <TexteEnvoye contenuId={m.contenu_id} personne={personne} />
            : <p className="mt-1 text-xs text-slate-700">Texte non affichable d’ici.</p>}
        </li>
      ))}
    </ol>
  );
}

import { useId } from 'react';
import { useMutation } from '@tanstack/react-query';
import { Button } from '@/components/ui';
import { api } from '@/lib/api';
import type { components } from '@/features/envoi/api/registre';

type ContenuLu = components['schemas']['ContenuLu'];

/** Le texte d'un message envoyé, lu à la demande dans le registre : chaque lecture y est journalisée. Oublié dès qu'on quitte la fiche. */
export function TexteEnvoye({ contenuId, personne }: { contenuId: string; personne: string }) {
  const zone = useId();
  const lecture = useMutation({
    gcTime: 0,
    mutationFn: async () => (await api.post<ContenuLu>(`/envoi/registre/contenus/${contenuId}/lecture`, { personne, motif: 'Lecture depuis la réponse de la personne' })).data.data,
  });
  const lu = lecture.data;
  // Pendant la lecture, le bouton n'est pas désactivé : le clavier le perdrait.
  return (
    <div className="mt-2 space-y-2">
      <Button variant="secondary" size="sm" className="max-md:h-11" aria-expanded={lu !== undefined} aria-controls={zone} aria-busy={lecture.isPending} onClick={() => { if (lu) lecture.reset(); else if (!lecture.isPending) lecture.mutate(); }}>
        {lu ? 'Masquer le texte envoyé' : 'Lire le texte envoyé'}
      </Button>
      <div id={zone} role="status">
        {lecture.isPending ? <p className="text-xs text-slate-700">Lecture en cours…</p> : null}
        {lu ? <p className="whitespace-pre-line break-words text-slate-900">{lu.statut === 'ok' ? (lu.texte ?? lu.objet) : `Texte non affiché : ${lu.message ?? 'illisible'}.`}</p> : null}
      </div>
      {lecture.isError ? <p role="alert" className="text-rose-700">Le texte n’a pas pu être lu. Réessayez dans un instant ; si cela dure, vérifiez vos droits.</p> : null}
    </div>
  );
}

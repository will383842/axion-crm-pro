/**
 * Lot 3 F8 — lecture d'un texte (compte rendu, note, réponse) À LA DEMANDE.
 * Rien n'est demandé ni rendu avant le clic : chaque lecture est journalisée côté serveur.
 */
import { useState } from 'react';
import { useMutation } from '@tanstack/react-query';
import { Button } from '@/components/ui';
import { api } from '@/lib/api';
import type { GenreTexte } from '../types';

interface Texte {
  objet?: string;
  texte: string;
}

function messageDErreur(e: unknown): string {
  const r = (e as { response?: { status?: number; data?: { raison?: string } } }).response;
  if (r?.status === 410) return r.data?.raison === 'efface' ? 'Personne effacée.' : 'Texte non conservé.';
  if (r?.status === 429) return 'Trop de lectures, patientez une minute.';
  return 'Lecture impossible, réessayez.';
}

export function LireTexte({ personKey, genre, id }: { personKey: string; genre: GenreTexte; id: string }) {
  const [ouvert, setOuvert] = useState(false);
  const lecture = useMutation<Texte, unknown>({
    mutationFn: async () => (await api.get<Texte>(`/crm/persons/${personKey}/textes/${genre}/${id}`)).data,
  });
  if (ouvert && lecture.data !== undefined) {
    return (
      <div className="mt-1 rounded-lg bg-slate-50 p-2 text-xs text-slate-800 dark:bg-slate-800 dark:text-slate-100">
        {lecture.data.objet ? <div className="font-medium">{lecture.data.objet}</div> : null}
        <p className="whitespace-pre-wrap">{lecture.data.texte}</p>
        <Button variant="secondary" size="sm" onClick={() => setOuvert(false)}>Masquer</Button>
      </div>
    );
  }
  return (
    <div className="mt-1">
      <Button
        variant="secondary"
        size="sm"
        loading={lecture.isPending}
        onClick={() => { setOuvert(true); lecture.mutate(); }}
      >
        Lire
      </Button>
      {lecture.isError ? <p role="alert" className="mt-1 text-xs text-rose-700">{messageDErreur(lecture.error)}</p> : null}
    </div>
  );
}

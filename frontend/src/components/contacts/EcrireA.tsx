import { Mail } from 'lucide-react';
import { lienCourriel } from './liens';

/** Ouvre la messagerie de la personne : le CRM n'envoie rien et ne note rien. */
export function EcrireA({ adresse }: { adresse: string }) {
  return (
    <a href={lienCourriel(adresse)} className="flex min-h-14 w-full items-center justify-center gap-3 rounded-xl bg-produit px-4 py-2 text-white hover:bg-produit-fonce">
      <Mail className="h-5 w-5" aria-hidden />
      <span className="text-left"><span className="block font-extrabold">Écrire</span><span className="block text-sm">dans votre messagerie, rien n’est envoyé</span></span>
    </a>
  );
}

/** L'envoi réel est fermé sur ce serveur : même phrase dans la liste et dans la fiche. */
export function BandeauEnvoiFerme() {
  return (
    <p data-testid="bandeau-envoi-ferme" className="mb-4 rounded-lg bg-slate-100 px-4 py-2 text-sm font-medium text-slate-800">
      Envoi réel fermé : rien ne part.
    </p>
  );
}

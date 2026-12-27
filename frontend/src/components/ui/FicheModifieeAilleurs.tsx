import { Button } from './Button';

/** t3 — l'enregistrement est refusé parce que la fiche a changé. La saisie reste affichée tant qu'on ne recharge pas. */
export function FicheModifieeAilleurs({ onRecharger, enCours = false }: { onRecharger: () => void; enCours?: boolean }) {
  return (
    <div role="alert" className="space-y-2 rounded-lg bg-amber-50 p-3 text-sm text-amber-900 ring-1 ring-amber-200">
      <p>Cette fiche a été modifiée par quelqu’un d’autre. Rien n’a été enregistré et votre saisie est toujours là. Recharger affiche la fiche à jour, à la place de votre saisie.</p>
      <Button type="button" variant="secondary" size="sm" loading={enCours} onClick={onRecharger}>Recharger la fiche</Button>
    </div>
  );
}

/**
 * Que faire si le téléphone est perdu. L'atelier « Secours de connexion » n'est ouvert qu'au propriétaire : les autres
 * comptes s'adressent à leur responsable.
 */
export function ConsignePerte({ proprietaire }: { proprietaire: boolean }) {
  return (
    <p className="text-xs text-slate-500 dark:text-slate-400">
      <strong>Si vous perdez votre téléphone.</strong> Gardez vos 10 codes de secours sur papier, pas dans ce téléphone.{' '}
      {proprietaire
        ? 'Si vous les perdez aussi : sur GitHub, lancez l’atelier « Secours de connexion ». Un code arrive par e-mail, à utiliser avec votre mot de passe. Mot de passe à refaire ? Refaites-le D’ABORD, puis lancez l’atelier. Vérifiez que vous pouvez ouvrir GitHub et vos e-mails sans ce téléphone.'
        : 'Téléphone et codes perdus ? Prévenez votre responsable.'}
    </p>
  );
}

/** Après une demande de lien (connexion, mot de passe) : ce qui s'est vraiment passé, sans jamais dire si l'adresse a un compte. */
import { MailCheck, MailX } from 'lucide-react';

/** `courriels_actifs` : un réglage du serveur, le même pour toute adresse. */
export interface ReponseEnvoi {
  courriels_actifs?: boolean;
}

export function EtatEnvoi({ envoi, email, validite }: { envoi: ReponseEnvoi; email: string; validite: string }) {
  const eteint = envoi.courriels_actifs === false;
  const Icone = eteint ? MailX : MailCheck;
  return (
    <div role="status" className="space-y-3">
      <div className={`mx-auto flex h-12 w-12 items-center justify-center rounded-full ${eteint ? 'bg-amber-100 text-amber-800' : 'bg-emerald-100 text-emerald-700 dark:bg-emerald-950/40 dark:text-emerald-300'}`}>
        <Icone className="h-5 w-5" />
      </div>
      {eteint ? (
        <p className="text-sm text-slate-700 dark:text-slate-200">Ce serveur n’envoie aucun courriel pour l’instant : aucun lien n’est parti. Prévenez la personne qui gère le CRM.</p>
      ) : (
        <>
          <p className="text-sm text-slate-700 dark:text-slate-200">Si un compte existe pour <strong className="break-all">{email}</strong>, un lien lui est adressé.</p>
          <p className="text-xs text-slate-600 dark:text-slate-400">Consultez votre boîte de réception et les indésirables. Le lien est valable {validite}. Rien au bout de quelques minutes ? Vérifiez l’adresse.</p>
        </>
      )}
    </div>
  );
}

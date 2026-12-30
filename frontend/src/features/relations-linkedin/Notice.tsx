/**
 * La notice affichée AVANT le dépôt : ces personnes n'ont pas donné leurs données elles-mêmes, il faut les informer.
 * Tant qu'il manque une valeur, le serveur refuse l'ajout ; l'écran le dit ici en mots simples.
 */
import type { Notice } from './api';

export function AjoutFerme({ notice }: { notice: Notice | undefined }) {
  if (notice?.pret) return null;
  const manques = notice?.manques ?? [];

  return (
    <div role="note" className="rounded-lg bg-amber-50 p-3 text-sm text-amber-900 ring-1 ring-amber-200">
      <p className="font-semibold">L’ajout est fermé : la notice d’information n’est pas encore complète.</p>
      {manques.length > 0 ? <p>Il manque : {manques.join(', ')}.</p> : null}
      <p>Vous pouvez contrôler un fichier : rien n’est enregistré.</p>
    </div>
  );
}

export function NoticeInformation({ notice }: { notice: Notice | undefined }) {
  return (
    <section className="flex flex-col gap-2 rounded-lg bg-slate-100 p-4 text-sm text-slate-800">
      <h3 className="text-base font-semibold text-slate-900">Avant de déposer : informer ces personnes</h3>
      <ul className="flex list-disc flex-col gap-1 pl-5">
        <li>Sont gardés : le prénom, le nom, le lien du profil et la date de mise en relation. Ni l’e-mail, ni l’entreprise, ni le poste.</li>
        <li>Pourquoi : tenir à jour vos relations professionnelles (intérêt légitime). Vous seul les voyez, tant que la relation existe.</li>
        <li>{notice?.pret ? 'La notice publique le leur explique.' : 'Une fois validée, la notice publique le leur expliquera.'} Redites-le à chacune lors de votre premier échange.</li>
        <li>Si une personne s’y oppose, choisissez « Ne plus garder » : elle ne reviendra pas.</li>
      </ul>
      {notice?.paragraphe?.length ? (
        <details>
          <summary className="cursor-pointer font-medium text-slate-900">Lire le texte qui les informe</summary>
          <div className="mt-2 flex flex-col gap-2 rounded-lg bg-white p-3 ring-1 ring-slate-200">
            {notice.paragraphe.map((texte) => <p key={texte} className="break-words">{texte}</p>)}
          </div>
        </details>
      ) : null}
      {notice?.responsable && notice.contact ? (
        <p className="break-words">Responsable des données : {notice.responsable}, {notice.contact}.</p>
      ) : null}
      {notice?.page ? (
        <p>
          <a href={notice.page} target="_blank" rel="noopener noreferrer" className="font-medium text-produit underline">Lire la notice publique</a>
        </p>
      ) : null}
    </section>
  );
}

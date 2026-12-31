/** Quels domaines peuvent envoyer : un domaine arrêté n'arrête que lui, et la page le dit avec sa raison. */
export type DepartDomaine = { nom: string; situation: 'envoie' | 'en_defaut' | 'a_l_ecart'; raisons: string[] };

const TITRES = { en_defaut: 'Arrêté', a_l_ecart: 'À l’écart' } as const;

export function DepartsDomaines({ departs, eteint }: { departs: DepartDomaine[] | undefined; eteint: boolean }) {
  if (departs === undefined || departs.length === 0) return null;
  const arretes = departs.flatMap((d) => (d.situation === 'envoie' ? [] : [{ ...d, titre: TITRES[d.situation] }]));
  if (arretes.length === 0) return null;
  const bons = departs.length - arretes.length;
  const resume = bons === 0
    ? `Aucun domaine n’est prêt : ${eteint ? 'rien ne pourrait partir' : 'rien ne part'}.`
    : `${bons} domaine${bons > 1 ? 's' : ''} sur ${departs.length} prêt${bons > 1 ? 's' : ''}. ${arretes.length > 1 ? 'Les domaines ci-dessous sont arrêtés seuls' : 'Le domaine ci-dessous est arrêté seul'} : leurs messages attendent, les autres domaines continuent.`;

  return (
    <section aria-labelledby="h-departs" className="rounded-xl border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900">
      <h2 id="h-departs" className="titre-section">Domaines arrêtés</h2>
      <p className="mt-1">{resume}</p>
      <ul aria-label="Domaines arrêtés" className="mt-2 space-y-1">
        {arretes.map((d) => <li key={d.nom}><strong>{d.nom}</strong>{` · ${d.titre} : ${d.raisons.join(' ; ')}.`}</li>)}
      </ul>
    </section>
  );
}

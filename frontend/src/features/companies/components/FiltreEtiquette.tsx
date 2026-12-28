/**
 * Filtre « Étiquette » de la liste des entreprises : on choisit un NOM, le filtre et l'adresse gardent le CODE.
 *
 * Un filtre venu de l'adresse n'apporte que le code. Le nom choisi est gardé pour la session ; sinon il est cherché une fois par les
 * mots du code, et le code reste écrit si rien ne correspond : un filtre actif n'est jamais invisible.
 */
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { ChoixEtiquette, chercherEtiquettes, type EtiquetteProposee } from './ChoixEtiquette';

const cle = (slug: string) => ['etiquette-du-filtre', slug];

/** Le code n'a pas les accents du nom (« a-rappeler » : « À rappeler ») : à défaut de tous ses mots, on cherche le plus long. */
async function retrouver(slug: string, signal: AbortSignal): Promise<EtiquetteProposee | null> {
  const mots = slug.split('-');
  const essais = new Set([mots.join(' '), mots.reduce((a, b) => (b.length > a.length ? b : a))]);
  for (const essai of essais) {
    const trouvee = (await chercherEtiquettes(essai, false, signal)).data.find((t) => t.slug === slug);
    if (trouvee !== undefined) return trouvee;
  }
  return null;
}

export function FiltreEtiquette({ slug, onChange }: { slug: string; onChange: (slug: string) => void }) {
  const client = useQueryClient();
  const connue = useQuery<EtiquetteProposee | null>({
    queryKey: cle(slug),
    queryFn: ({ signal }) => retrouver(slug, signal),
    enabled: slug !== '',
    staleTime: Infinity,
    gcTime: Infinity,
    retry: false,
  });
  return (
    <ChoixEtiquette
      libelle="Étiquette"
      posables={false}
      valeur={slug === '' ? null : (connue.data ?? { id: 0, slug, name: slug })}
      onChange={(choix) => {
        if (choix !== null) client.setQueryData(cle(choix.slug), choix);
        onChange(choix?.slug ?? '');
      }}
    />
  );
}

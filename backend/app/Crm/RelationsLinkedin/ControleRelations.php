<?php

namespace App\Crm\RelationsLinkedin;

use App\Crm\Opposition\StatutOpposition;
use App\Support\WorkspaceContext;
use Illuminate\Support\Facades\DB;

/**
 * La règle de doublon des relations LinkedIn. LECTURE SEULE : rien n'est écrit ici.
 * Pour chaque ligne, le premier qui répond gagne : illisible, refusee, repetee, deja_la, deja_crm, deja_presse,
 * douteuse, sinon nouvelle. Jamais de fusion automatique. Registre des refus illisible : tout s'arrête (exception).
 *
 * @phpstan-type Ligne array{ligne: int, prenom: string, nom: string, url: string, date: string}
 * @phpstan-type Classe array{ligne: int, classe: string, cle: ?string, empreinte: string, prenom: string, nom: string, relation_le: ?string, contact_id: ?int}
 */
final class ControleRelations
{
    public const CLASSES = [
        'nouvelle' => 'nouvelles', 'douteuse' => 'a_verifier', 'deja_crm' => 'deja_crm', 'deja_presse' => 'deja_presse',
        'deja_la' => 'deja_la', 'repetee' => 'repetees', 'refusee' => 'refusees', 'illisible' => 'illisibles',
    ];

    /**
     * @param  list<Ligne>  $lignes
     * @return array{comptes: array<string, int>, refusees: list<int>, illisibles: list<int>, repetees: list<int>, a_verifier: list<int>, dates_illisibles: list<int>, classes: list<Classe>}
     */
    public function controler(string $workspaceId, string $utilisateurId, array $lignes): array
    {
        return WorkspaceContext::run($workspaceId, fn (): array => $this->evaluer($workspaceId, $utilisateurId, $lignes));
    }

    /**
     * @param  list<Ligne>  $lignes
     * @return array{comptes: array<string, int>, refusees: list<int>, illisibles: list<int>, repetees: list<int>, a_verifier: list<int>, dates_illisibles: list<int>, classes: list<Classe>}
     */
    private function evaluer(string $ws, string $utilisateurId, array $lignes): array
    {
        $lues = [];
        foreach ($lignes as $l) {
            $cle = ProfilRelation::cle($l['url']);
            $lues[] = $l + ['cle' => $cle, 'refus' => $cle ?? (stripos($l['url'], '/in/') === false ? null : ProfilRelation::identifiant($l['url'])), 'p' => ProfilRelation::nomPourComparer($l['prenom']), 'n' => ProfilRelation::nomPourComparer($l['nom'])];
        }
        $noms = $this->clesDeNom($lues);
        $cles = array_values(array_unique(array_filter(array_column($lues, 'refus'), is_string(...))));

        $refusees = $this->profilsRefuses($ws, $cles);
        [$parProfil, $ecartes] = $this->contactsParProfil($ws, $cles);
        $journalistes = $this->journalistes($ws);
        [$parNom, $sansLien] = $this->porteursDuNom($ws, $noms);
        $deja = DB::table('relations_linkedin')->where('workspace_id', $ws)->where('utilisateur_id', $utilisateurId)
            ->get(['profil_empreinte', 'prenom', 'nom', 'relation_le', 'etat']);
        $empreintesLa = array_fill_keys($deja->pluck('profil_empreinte')->all(), true);
        $enAttente = $this->enAttente($deja->all());
        $retirees = array_fill_keys($deja->where('etat', 'retiree')->pluck('profil_empreinte')->all(), true);

        $comptes = array_fill_keys(array_values(self::CLASSES), 0) + ['homonymes' => 0, 'plusieurs_fiches' => 0];
        $sortie = ['refusees' => [], 'illisibles' => [], 'repetees' => [], 'a_verifier' => [], 'dates_illisibles' => [], 'classes' => []];
        $vues = [];
        foreach ($lues as $i => $l) {
            [$cle, $refus] = [$l['cle'], $l['refus']];
            [$droit, $inverse] = $noms[$i];
            $le = ProfilRelation::date($l['date']);
            $empreinte = $cle !== null ? ProfilRelation::empreinte($cle) : ProfilRelation::empreinteSansLien($droit, $le ?? trim($l['date']));
            $contactId = null;
            $nomme = $l['p'] !== '' || $l['n'] !== '';

            if (! $nomme && $refus === null) {
                $classe = 'illisible';
            } elseif ($refus !== null && (isset($refusees[$refus]) || isset($ecartes[$refus]) || ($journalistes['profils'][$refus] ?? null) === false)) {
                $classe = 'refusee';
            } elseif (! $nomme && $cle === null) {
                $classe = 'illisible';
            } elseif (isset($vues[$empreinte])) {
                $classe = 'repetee';
            } elseif (isset($empreintesLa[$empreinte])) {
                $classe = 'deja_la';
            } elseif ($nomme && $le !== null && (isset($retirees[ProfilRelation::empreinteSansLien($droit, $le)])
                || isset($retirees[ProfilRelation::empreinteSansLien($inverse, $le)]))) {
                // Retirée par le propriétaire, et revenue avec un autre lien ou sans lien : jamais réimportée.
                $classe = 'refusee';
            } elseif ($cle !== null && isset($parProfil[$cle])) {
                $classe = 'deja_crm';
                $contactId = $parProfil[$cle][0];
                $comptes['plusieurs_fiches'] += count($parProfil[$cle]) > 1 ? 1 : 0;
            } elseif ($cle !== null && isset($journalistes['profils'][$cle])) {
                $classe = 'deja_presse';
            } elseif ($nomme && (isset($sansLien[$droit]) || isset($sansLien[$inverse])
                || isset($journalistes['sansLien'][$droit]) || isset($journalistes['sansLien'][$inverse])
                || ($cle === null && (isset($parNom[$droit]) || isset($parNom[$inverse])))
                || ($le !== null && (isset($enAttente[$droit . '|' . $le]) || isset($enAttente[$inverse . '|' . $le]))))) {
                $classe = 'douteuse';
            } else {
                $classe = 'nouvelle';
                $comptes['homonymes'] += $nomme && (isset($parNom[$droit]) || isset($parNom[$inverse])) ? 1 : 0;
            }
            $vues[$empreinte] = true;
            $comptes[self::CLASSES[$classe]]++;
            $rang = $l['ligne'];
            match ($classe) {
                'refusee' => $sortie['refusees'][] = $rang,
                'illisible' => $sortie['illisibles'][] = $rang,
                'repetee' => $sortie['repetees'][] = $rang,
                'douteuse' => $sortie['a_verifier'][] = $rang,
                default => null,
            };
            if ($le === null && in_array($classe, ['nouvelle', 'douteuse'], true)) {
                $sortie['dates_illisibles'][] = $rang;
            }
            $sortie['classes'][] = ['ligne' => $rang, 'classe' => $classe, 'cle' => $cle, 'empreinte' => $empreinte,
                'prenom' => $l['prenom'], 'nom' => $l['nom'], 'relation_le' => $le, 'contact_id' => $contactId];
        }

        return ['comptes' => ['total' => count($lues)] + $comptes] + $sortie;
    }

    /**
     * La clé SQL du dépôt (`cle_nom_personne`), dans les deux sens : prénom nom, et nom prénom.
     *
     * @param  list<array{p: string, n: string}>  $lues
     * @return list<array{0: string, 1: string}>
     */
    private function clesDeNom(array $lues): array
    {
        $rendu = [];
        foreach (array_chunk($lues, 2000) as $paquet) {
            $valeurs = [];
            foreach ($paquet as $i => $l) {
                array_push($valeurs, $i, $l['p'], $l['n']);
            }
            foreach (DB::select('SELECT public.cle_nom_personne(v.p, v.n) AS droit, public.cle_nom_personne(v.n, v.p) AS inverse FROM (VALUES '
                . implode(',', array_fill(0, count($paquet), '(?::int, ?::text, ?::text)')) . ') v(i, p, n) ORDER BY v.i', $valeurs) as $c) {
                $rendu[] = [(string) $c->droit, (string) $c->inverse];
            }
        }

        return $rendu;
    }

    /**
     * @param  list<string>  $cles
     * @return array<string, true> profils au registre des refus, sous l'une ou l'autre écriture
     */
    public function profilsRefuses(string $ws, array $cles): array
    {
        $formes = [];
        foreach ($cles as $cle) {
            foreach (ProfilRelation::formes($cle) as $forme) {
                $formes[ProfilRelation::lien($forme)] = $cle;
            }
        }
        $refuses = [];
        foreach (array_chunk(array_keys($formes), 2000) as $paquet) {
            foreach (array_filter((new StatutOpposition)->profilsOpposes($ws, $paquet)) as $lien => $oui) {
                $refuses[$formes[$lien]] = true;
            }
        }

        return $refuses;
    }

    /**
     * @param  list<string>  $cles
     * @return array{array<string, list<int>>, array<string, true>} contacts vivants par profil (le plus ancien d'abord) ;
     *                                                              profils portés par un contact retiré ou mis à l'écart
     */
    public function contactsParProfil(string $ws, array $cles): array
    {
        if ($cles === []) {
            return [[], []];
        }
        $voulues = array_fill_keys($cles, true);
        $formes = [];
        foreach ($cles as $cle) {
            array_push($formes, ...ProfilRelation::formes($cle));
        }
        // Tableau PostgreSQL : chaque élément entre guillemets, `\` et `"` échappés.
        $tableau = '{' . implode(',', array_map(static fn (string $f): string => '"' . addcslashes($f, '\\"') . '"', $formes)) . '}';
        $ids = array_column(DB::select('SELECT public.contacts_portant_identite(?::uuid, ?::text[], ?::text[]) AS id', [$ws, '{}', $tableau]), 'id');

        $vivants = $ecartes = [];
        foreach (array_chunk($ids, 5000) as $paquet) {
            $lignes = DB::table('contacts')->where('workspace_id', $ws)->whereIn('id', $paquet)->orderBy('created_at')->orderBy('id')
                ->selectRaw("id, linkedin_url, (deleted_at IS NOT NULL OR metadata ?? 'mis_a_l_ecart_le') AS ecarte")->get();
            foreach ($lignes as $c) {
                $cle = ProfilRelation::identifiant((string) $c->linkedin_url);
                if ($cle === null || ! isset($voulues[$cle])) {
                    continue;
                }
                if ((bool) $c->ecarte) {
                    $ecartes[$cle] = true;
                } else {
                    $vivants[$cle][] = (int) $c->id;
                }
            }
        }

        return [$vivants, $ecartes];
    }

    /**
     * @return array{profils: array<string, bool>, sansLien: array<string, true>} profil => fiche vivante (false : retirée) ;
     *                                                                            noms des journalistes sans profil
     */
    private function journalistes(string $ws): array
    {
        $profils = $sansLien = [];
        foreach (DB::table('journalists')->where('workspace_id', $ws)
            ->selectRaw('linkedin_slug, deleted_at IS NULL AS vivant, public.cle_nom_personne(first_name, last_name) AS cle')->cursor() as $j) {
            $slug = is_string($j->linkedin_slug) ? ProfilRelation::cleDeContact($j->linkedin_slug) : null;
            if ($slug !== null) {
                $profils[$slug] = ($profils[$slug] ?? false) || (bool) $j->vivant;
            } elseif ((bool) $j->vivant) {
                $sansLien[(string) $j->cle] = true;
            }
        }

        return ['profils' => $profils, 'sansLien' => $sansLien];
    }

    /**
     * Les noms du fichier portés par un contact de l'espace, même retiré : un humain tranchera.
     *
     * @param  list<array{0: string, 1: string}>  $noms
     * @return array{array<string, true>, array<string, true>} tous les noms trouvés ; ceux d'une fiche SANS lien
     *                                                         comparable (vide, page de société, identifiant interne)
     */
    private function porteursDuNom(string $ws, array $noms): array
    {
        $cherches = array_values(array_unique(array_merge(array_column($noms, 0), array_column($noms, 1))));
        $tous = $sansLien = [];
        if ($cherches !== []) {
            $tableau = '{' . implode(',', array_map(static fn (string $f): string => '"' . addcslashes($f, '\\"') . '"', $cherches)) . '}';
            foreach (DB::select('SELECT DISTINCT public.cle_nom_personne(first_name, last_name) AS cle, linkedin_url
                FROM contacts WHERE workspace_id = ? AND public.cle_nom_personne(first_name, last_name) = ANY(?::text[])', [$ws, $tableau]) as $c) {
                $tous[(string) $c->cle] = true;
                if (ProfilRelation::cleDeContact((string) $c->linkedin_url) === null) {
                    $sansLien[(string) $c->cle] = true;
                }
            }
        }

        return [$tous, $sansLien];
    }

    /**
     * @param  array<int, \stdClass>  $deja
     * @return array<string, true> « clé de nom|date » des relations en attente du même propriétaire
     */
    private function enAttente(array $deja): array
    {
        $nommees = array_values(array_filter($deja, static fn (\stdClass $r): bool => is_string($r->nom ?? null) && ($r->relation_le ?? null) !== null));
        $noms = $this->clesDeNom(array_map(static fn (\stdClass $r): array => [
            'p' => ProfilRelation::nomPourComparer((string) $r->prenom), 'n' => ProfilRelation::nomPourComparer((string) $r->nom),
        ], $nommees));
        $rendu = [];
        foreach ($nommees as $i => $r) {
            $rendu[$noms[$i][0] . '|' . substr((string) $r->relation_le, 0, 10)] = true;
        }

        return $rendu;
    }
}
